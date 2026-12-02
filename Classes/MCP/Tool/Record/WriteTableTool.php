<?php

declare(strict_types=1);

namespace Hn\McpServer\MCP\Tool\Record;

use Doctrine\DBAL\ParameterType;
use Hn\McpServer\Event\AfterRecordWriteEvent;
use Hn\McpServer\Event\BeforeRecordWriteEvent;
use Hn\McpServer\Exception\DatabaseException;
use Hn\McpServer\Exception\ValidationException;
use Hn\McpServer\Service\DateTimeFieldService;
use Hn\McpServer\Service\DisplayConditionService;
use Hn\McpServer\Service\InlineParentService;
use Hn\McpServer\Service\LanguageService;
use Hn\McpServer\Service\NewRecordInitializer;
use Hn\McpServer\Service\PageAccessService;
use Hn\McpServer\Service\RecordUrlService;
use Hn\McpServer\Service\SelectItemResolver;
use Hn\McpServer\Service\TableAccessService;
use Mcp\Types\CallToolResult;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Backend\View\BackendLayoutView;
use TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\ReferenceIndex;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;

/**
 * Tool for writing records to TYPO3 tables
 */
class WriteTableTool extends AbstractRecordTool
{
    protected LanguageService $languageService;
    protected InlineParentService $inlineParentService;

    /**
     * Foreign fields of nested embedded children that still need to be pointed at their
     * parent once DataHandler has turned the NEW keys into real uids.
     *
     * @var array<int, array{table: string, key: int|string, foreignField: string, parentTable: string, parentKey: int|string}>
     */
    protected array $pendingNestedForeignFields = [];

    public function __construct()
    {
        parent::__construct();
        $this->languageService = GeneralUtility::makeInstance(LanguageService::class);
        $this->inlineParentService = GeneralUtility::makeInstance(InlineParentService::class);
    }

    /**
     * Get the tool schema
     */
    public function getSchema(): array
    {
        // Get all accessible tables for enum (exclude read-only tables for write operations)
        $accessibleTables = $this->tableAccessService->getAccessibleTables(false);
        $tableNames = array_keys($accessibleTables);
        sort($tableNames); // Sort alphabetically for better readability

        $hasMultipleLanguages = count($this->languageService->getAvailableIsoCodes()) > 1;
        $languageHint = $hasMultipleLanguages
            ? ' Language fields (sys_language_uid) can be provided as ISO codes (e.g., "de", "fr") instead of numeric IDs.'
            : '';
        $previewHint = GeneralUtility::makeInstance(RecordUrlService::class)->isPreviewLinkEnabled()
            ? ' For records shown on the website, the result contains a preview_url: a temporary link that shows the unpublished change without login, offer it to the user to review the change.'
            : '';

        return [
            'description' => 'Create, update, translate, or delete records in a TYPO3 workspace. ' .
                'Changes are NOT published live — they land in a workspace and stay invisible to website visitors until a human editor publishes them in the TYPO3 backend. ' .
                'This tool cannot publish; if the user wants the change live, tell them to publish the workspace in the TYPO3 backend (or ask an editor to), never claim the change is already live.' . $previewHint . $languageHint . ' ' .
                'Before creating or updating content, always use GetPage to understand the page structure, existing content, and writing style. ' .
                'Check existing content elements with ReadTable to ensure new content fits the page\'s tone and doesn\'t duplicate existing elements. ' .
                'For content creation, verify the appropriate colPos by examining existing content layout. ' .
                'Note: If you encounter plugins (CType=list) that reference non-workspace capable tables, ' .
                'look for record storage folders (doktype=254) where the actual records are stored.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'Action to perform: "create", "update", "translate", or "delete"',
                        'enum' => ['create', 'update', 'translate', 'delete'],
                    ],
                    'table' => [
                        'type' => 'string',
                        'description' => 'The table name to write records to',
                        'enum' => $tableNames,
                    ],
                    'uid' => [
                        'type' => 'integer',
                        'description' => 'Record UID (required for "update" and "delete" actions)',
                    ],
                    'data' => [
                        'type' => 'object',
                        'description' => 'Record data with field names as keys and their values (required for "create", "update", and "translate" actions). ' .
                            'Uses the same field syntax as ReadTable output. ' .
                            'The target page is also specified here as "pid" — required on "create" (the page the record is created on); ' .
                            'on "update" setting "pid" moves the record to that page (combine with "position" to control where on the new page it lands; e.g. data: {"pid": 1} moves the record to page 1). ' .
                            ($hasMultipleLanguages ? 'Language fields (sys_language_uid) accept ISO codes like "de", "fr" instead of numeric IDs. ' .
                                '"update" never changes the language of a record; to translate a record use "translate", which creates a linked translation. ' : '') .
                            'Date and time fields take ISO 8601 values like ReadTable returns them, e.g. "2026-11-27T14:30:00+01:00", "2026-11-27 14:30" (without an offset the time is local time in the server timezone ' . date_default_timezone_get() . ', as entered in the backend form), "2026-11-27" for date fields and "14:30" for time fields. ' .
                            'Inline relations can be specified as arrays - UIDs for independent tables, record data for embedded tables. ' .
                            'For embedded tables (e.g. file references), the array fully replaces the existing list: ' .
                            'children present in the previous record but missing from the new array are deleted. ' .
                            'To keep an existing child include it as {"uid": <existing>, ...}; only the fields you set are patched. ' .
                            'Array order drives display order. ' .
                            'Fields that GetTableSchema marks [Required] for the record type must be filled on "create" (unless the backend form has a default for them, which is then used) and cannot be emptied on "update"; [minitems: N] means the relation needs at least N items. ' .
                            'For text fields in update actions, instead of providing the full text, you can provide an array of search-and-replace operations: ' .
                            '[{"search": "old text", "replace": "new text"}]. Each operation can optionally include "replaceAll": true. ' .
                            'Operations are applied sequentially. Each search string must match exactly once unless replaceAll is true.',
                        'additionalProperties' => true,
                        'examples' => [
                            ['pid' => 42, 'title' => 'News Title', 'bodytext' => 'News <b>content</b>', 'datetime' => '2024-01-01 10:00:00'],
                            ['pid' => 1, 'header' => 'Content Element Header', 'bodytext' => 'Content <b>text</b>', 'CType' => 'text'],
                            ['pid' => 5],
                            ['sys_language_uid' => 'de', 'title' => 'German translation'],
                            ['header' => [['search' => 'Welcom', 'replace' => 'Welcome'], ['search' => 'Compnay', 'replace' => 'Company']]],
                        ]
                    ],
                    'position' => [
                        'type' => 'string',
                        'description' => 'Sorting position within a page: "top", "bottom", "after:UID", or "before:UID". For create: defaults to "bottom" if omitted. For update: omit to keep the current sort order, or specify to reorder. To move a record to a DIFFERENT page, set "pid" in the data parameter instead (or together with "position" for fine-grained placement on the new page).',
                    ],
                ],
                'required' => ['action', 'table'],
            ],
            'annotations' => [
                'readOnlyHint' => false,
                'idempotentHint' => false
            ]
        ];
    }

    /**
     * Execute the tool logic
     */
    protected function doExecute(array $params): CallToolResult
    {
        
        // Some models (e.g. OpenAI GPT) place record fields at the top level
        // instead of nesting them inside the 'data' parameter.
        // Collect any unknown top-level keys into 'data' so the tool works regardless.
        $knownKeys = ['action', 'table', 'uid', 'data', 'position'];
        $extraData = array_diff_key($params, array_flip($knownKeys));
        if (!empty($extraData) && empty($params['data'])) {
            $params['data'] = $extraData;
        }

        // Get parameters
        $action = $params['action'] ?? '';
        $table = $params['table'] ?? '';
        $uid = isset($params['uid']) ? (int)$params['uid'] : null;
        $data = $params['data'] ?? [];
        $position = $params['position'] ?? null;

        // Validate parameters
        if (empty($action)) {
            throw new ValidationException(['Action is required (create, update, translate, or delete)']);
        }

        if (empty($table)) {
            throw new ValidationException(['Table name is required']);
        }

        // Validate data parameter for create/update/translate
        if (in_array($action, ['create', 'update', 'translate'], true)) {
            if (isset($params['data']) && !is_array($params['data'])) {
                $dataType = gettype($params['data']);
                throw new ValidationException([
                    "Invalid data parameter: Expected an object/array with field names as keys, but received {$dataType}. " .
                    "The data parameter must be an object like {\"title\": \"My Title\", \"bodytext\": \"Content\"}, " .
                    "not a plain string. Each field name should be a key with its corresponding value."
                ]);
            }
        }

        // Older callers (and the previous schema) put `pid` at the top level.
        // The schema now scopes it to `data`, but if a caller still sends it
        // at the top level, fold it in transparently rather than silently
        // losing it. `data.pid` always wins if both are set.
        if (isset($params['pid']) && is_array($data) && !array_key_exists('pid', $data)) {
            $data['pid'] = $params['pid'];
        }

        // pid lives inside `data` (it's a record column). On create it picks
        // the target page; on update it triggers a move to that page.
        $pid = is_array($data) && isset($data['pid']) ? (int)$data['pid'] : null;

        if (in_array($action, ['create', 'update', 'translate'], true)) {
            $positionProvided = $position !== null;
            // pid alone doesn't count as "real" record content — it's a placement
            // hint, not a field write. Strip it for the empty check so a payload
            // of {pid: 1} still fails with "data must contain record fields" on
            // create/translate.
            $dataWithoutPid = is_array($data) ? array_diff_key($data, ['pid' => null]) : $data;
            // On update, an empty data parameter is allowed when the caller is
            // only changing position or moving the record to a new pid.
            $isUpdateMoveOnly = $action === 'update' && ($positionProvided || $pid !== null);
            if (empty($dataWithoutPid) && !$isUpdateMoveOnly) {
                throw new ValidationException([
                    "The data parameter must contain record fields for {$action} actions. " .
                    "Provide field names as keys, e.g. {\"title\": \"Page Title\", \"bodytext\": \"Content\"}."
                ]);
            }
        }

        // Extract search/replace operations from data (arrays of {search, replace} objects
        // on non-inline fields are treated as search-and-replace operations)
        $searchReplace = $this->extractSearchReplaceFromData($table, $data, $action);

        /**
         * IMPORTANT FEATURE: ISO Code Support for sys_language_uid
         *
         * The WriteTableTool accepts ISO language codes (e.g., 'de', 'fr', 'en') for the
         * sys_language_uid field instead of numeric IDs. This makes it much easier for LLMs
         * to work with multilingual content without needing to know the numeric language IDs.
         *
         * Example:
         *   'sys_language_uid' => 'de'  // Will be converted to numeric ID (e.g., 1)
         *
         * This conversion happens automatically for any table that has a sys_language_uid field.
         * The available ISO codes depend on the site configuration.
         */
        // Convert sys_language_uid from ISO code to UID if present
        if (!empty($data) && isset($data['sys_language_uid']) && is_string($data['sys_language_uid'])) {
            $languageUid = $this->languageService->getUidFromIsoCode($data['sys_language_uid']);
            if ($languageUid === null) {
                throw new ValidationException(['Unknown language code: ' . $data['sys_language_uid']]);
            }
            $data['sys_language_uid'] = $languageUid;
        }

        // Validate table access using TableAccessService
        $this->ensureTableAccess($table, $action === 'delete' ? 'delete' : 'write');
        
        // Validate action-specific parameters
        switch ($action) {
            case 'create':
                if ($pid === null) {
                    throw new ValidationException(['Page ID (pid) is required for create action — include it in the data parameter, e.g. data: {pid: 1, title: "..."}']);
                }

                if (empty($data)) {
                    throw new ValidationException(['Data is required for create action']);
                }
                break;

            case 'update':
                if ($uid === null) {
                    throw new ValidationException(['Record UID is required for update action']);
                }

                $hasPosition = $position !== null;
                if (empty($data) && empty($searchReplace) && !$hasPosition) {
                    throw new ValidationException(['Data is required for update action']);
                }
                break;
                
            case 'delete':
                if ($uid === null) {
                    throw new ValidationException(['Record UID is required for delete action']);
                }
                break;
                
            case 'translate':
                if ($uid === null) {
                    throw new ValidationException(['Record UID is required for translate action']);
                }

                if (empty($data)) {
                    throw new ValidationException(['Data is required for translate action']);
                }

                if (!isset($data['sys_language_uid'])) {
                    throw new ValidationException(['sys_language_uid is required in data for translate action']);
                }
                break;

            default:
                throw new ValidationException(['Invalid action: ' . $action . '. Valid actions are: create, update, translate, delete']);
        }

        // Allow listeners to modify data or veto the operation
        $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
        $beforeEvent = new BeforeRecordWriteEvent($table, $action, $data, $uid, $pid);
        $eventDispatcher->dispatch($beforeEvent);
        if ($beforeEvent->isVetoed()) {
            return $this->createErrorResult('Operation vetoed: ' . ($beforeEvent->getVetoReason() ?? 'No reason given'));
        }
        $data = $beforeEvent->getData();
        // Listeners may have rerouted the target page by editing data.pid —
        // re-extract so the create path honours their change. (For update,
        // updateRecord pulls pid from data itself, so it's already covered.)
        if (is_array($data) && array_key_exists('pid', $data)) {
            $pid = (int)$data['pid'];
        }

        // Execute the action
        switch ($action) {
            case 'create':
                // pid is consumed as a separate argument; remove it from data so
                // it doesn't reach DataHandler as a field write.
                unset($data['pid']);
                return $this->createRecord($table, $pid, $data, $position);

            case 'update':
                // Resolve search_replace into concrete field values and merge into data
                if (!empty($searchReplace)) {
                    $resolvedFields = $this->resolveSearchReplace($table, $uid, $searchReplace);
                    $data = array_merge($data, $resolvedFields);
                }
                // pid stays inside `data` here — updateRecord extracts it and
                // turns it into a DataHandler `move` cmdmap.
                return $this->updateRecord($table, $uid, $data, $position);
                
            case 'delete':
                return $this->deleteRecord($table, $uid);

            case 'translate':
                // The language UID has already been converted from ISO code if needed
                $targetLanguageUid = (int)$data['sys_language_uid'];
                return $this->translateRecord($table, $uid, $targetLanguageUid, $data);
                
            default:
                // This should never happen due to earlier validation
                throw new \LogicException('Invalid action: ' . $action);
        }
    }
    
    /**
     * Create a new record
     */
    protected function createRecord(string $table, int $pid, array $data, ?string $position): CallToolResult
    {
        // "after:N" / "before:N" put the record on N's page, whatever pid says
        // (#50). Run every check below for that page.
        $pid = $this->getPositionReferencePage($table, $position) ?? $pid;

        // Pre-validate page access for non-admin users
        $pageAccessError = $this->validatePageAccess($pid);
        if ($pageAccessError !== null) {
            return $this->createErrorResult($pageAccessError);
        }

        // Ensure language field is set for language-aware tables (needed for non-admin permission checks)
        $data = $this->ensureLanguageField($table, $data);

        // Pre-validate authMode permissions (e.g., CType values) for non-admin users
        $authModeError = $this->validateAuthModePermissions($table, $data);
        if ($authModeError !== null) {
            return $this->createErrorResult($authModeError);
        }

        // Validate the data
        $validationResult = $this->validateRecordData($table, $data, 'create', null, $pid);
        if ($validationResult !== true) {
            return $this->createErrorResult('Validation error: ' . $validationResult);
        }

        $workspaceError = $this->getMissingWorkspaceError($table);
        if ($workspaceError !== null) {
            return $this->createErrorResult($workspaceError);
        }
        
        // Extract inline relations before converting data
        $inlineRelations = $this->extractInlineRelations($table, $data);

        // Taken before the write, which takes listed children away from their current parent.
        $previousInlineParents = $this->findParentsOfClaimedChildren($inlineRelations);
        
        // Convert data for storage
        $data = $this->convertDataForStorage($table, $data);
        
        // Prepare the data array
        $newRecordData = $data;

        // Use DataHandler's native pid-based positioning:
        // - Positive pid → record is placed at the TOP of that page (DataHandler default)
        // - Negative pid (-uid) → record is placed AFTER the record with that uid
        if ($position === 'bottom' || $position === null) {
            $sortingField = $this->tableAccessService->getSortingFieldName($table);
            if ($sortingField !== null && !isset($data[$sortingField])) {
                // Find the last record on this page to insert after it
                $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
                    ->getQueryBuilderForTable($table);
                $queryBuilder->getRestrictions()->removeAll()
                    ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

                $lastRecord = $queryBuilder
                    ->select('uid')
                    ->from($table)
                    ->where(
                        $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER))
                    )
                    ->orderBy($sortingField, 'DESC')
                    ->addOrderBy('uid', 'DESC')
                    ->setMaxResults(1)
                    ->executeQuery()
                    ->fetchAssociative();

                if ($lastRecord) {
                    // Negative pid tells DataHandler to insert after this record
                    $newRecordData['pid'] = -(int)$lastRecord['uid'];
                } else {
                    // No records exist yet — positive pid inserts as first record
                    $newRecordData['pid'] = $pid;
                }
            } else {
                $newRecordData['pid'] = $pid;
            }
        } elseif (strpos($position, 'after:') === 0) {
            $referenceUid = (int)substr($position, strlen('after:'));
            // Resolve live UID to workspace UID if needed, since DataHandler works with real UIDs
            $wsUid = $this->resolveToWorkspaceUid($table, $referenceUid);
            $newRecordData['pid'] = -$wsUid;
        } elseif (strpos($position, 'before:') === 0) {
            $referenceUid = (int)substr($position, strlen('before:'));
            $sortingField = $this->tableAccessService->getSortingFieldName($table);

            if ($sortingField !== null) {
                // Workspace-aware lookup: resolve to workspace version for correct pid/sorting
                $refRecord = BackendUtility::getRecord($table, $referenceUid);
                if ($refRecord) {
                    BackendUtility::workspaceOL($table, $refRecord);
                }

                if ($refRecord) {
                    $refPid = (int)$refRecord['pid'];
                    $refSorting = (int)$refRecord[$sortingField];
                    $refUid = (int)$refRecord['uid'];

                    // Find the predecessor: workspace-aware, with UID tiebreak for equal sorting
                    $qb2 = GeneralUtility::makeInstance(ConnectionPool::class)
                        ->getQueryBuilderForTable($table);
                    $qb2->getRestrictions()->removeAll()
                        ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                        ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $GLOBALS['BE_USER']->workspace ?? 0));

                    $predecessorRecord = $qb2
                        ->select('uid')
                        ->from($table)
                        ->where(
                            $qb2->expr()->eq('pid', $qb2->createNamedParameter($refPid, ParameterType::INTEGER)),
                            $qb2->expr()->or(
                                $qb2->expr()->lt($sortingField, $qb2->createNamedParameter($refSorting, ParameterType::INTEGER)),
                                $qb2->expr()->and(
                                    $qb2->expr()->eq($sortingField, $qb2->createNamedParameter($refSorting, ParameterType::INTEGER)),
                                    $qb2->expr()->lt('uid', $qb2->createNamedParameter($refUid, ParameterType::INTEGER))
                                )
                            )
                        )
                        ->orderBy($sortingField, 'DESC')
                        ->addOrderBy('uid', 'DESC')
                        ->setMaxResults(1)
                        ->executeQuery()
                        ->fetchAssociative();

                    if ($predecessorRecord) {
                        // WorkspaceRestriction already returns the correct UID for the context
                        $newRecordData['pid'] = -(int)$predecessorRecord['uid'];
                    } else {
                        // Reference is the first record on its page — insert at top
                        $newRecordData['pid'] = $refPid;
                    }
                } else {
                    // Reference record not found — fall back to user-provided pid
                    $newRecordData['pid'] = $pid;
                }
            } else {
                // Table has no sorting field — fall back to user-provided pid
                $newRecordData['pid'] = $pid;
            }
        } else {
            // 'top' or default — use positive pid (DataHandler inserts at top)
            $newRecordData['pid'] = $pid;
        }

        // Create a unique ID for this new record
        $newId = 'NEW' . uniqid();
        
        // Initialize DataHandler
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->BE_USER = $GLOBALS['BE_USER'];
        
        // First, create the parent record without inline relations
        $dataMap = [];
        $dataMap[$table][$newId] = $newRecordData;
        
        // Process the parent record first
        $dataHandler->start($dataMap, []);
        $dataHandler->process_datamap();
        
        // Check for errors in parent creation
        if (!empty($dataHandler->errorLog)) {
            return $this->createErrorResult('Error creating record: ' . $this->formatDataHandlerErrors($dataHandler->errorLog));
        }
        
        // Get the UID of the newly created parent record
        $parentUid = $dataHandler->substNEWwithIDs[$newId] ?? null;
        
        if (!$parentUid) {
            return $this->createErrorResult('Error creating record: No UID returned');
        }
        
        // Get the live UID for inline relations if we're in a workspace
        $liveParentUid = $this->getLiveUid($table, $parentUid);
        
        // Now process inline relations with the resolved parent UID
        $embeddedRelations = [];
        if (!empty($inlineRelations)) {
            $childDataMap = [];
            $childPid = $this->resolveInlineChildPid($table, $parentUid);
            $embeddedRelations = $this->processInlineRelations($childDataMap, $table, $parentUid, $childPid, $inlineRelations);

            if (!empty($childDataMap)) {
                // Create a new DataHandler instance for child records
                $childDataHandler = GeneralUtility::makeInstance(DataHandler::class);
                $childDataHandler->BE_USER = $GLOBALS['BE_USER'];
                $childDataHandler->start($childDataMap, []);
                $childDataHandler->process_datamap();

                // Check for errors in child creation
                if (!empty($childDataHandler->errorLog)) {
                    // Parent was created but children failed
                    return $this->createErrorResult(
                        'Parent record created but error creating child records: ' .
                        implode(', ', $childDataHandler->errorLog)
                    );
                }

                // Children of children are linked here, once their NEW keys are resolved.
                $this->writePendingNestedForeignFields($childDataHandler);

                $finalizeResult = $this->finalizeEmbeddedInlineRelations($embeddedRelations, $childDataHandler, $liveParentUid);
                if ($finalizeResult !== null) {
                    return $finalizeResult;
                }
            }
        }


        // Get the live UID for workspace transparency
        $liveUid = $this->getLiveUid($table, $parentUid);

        // A new inline child (e.g. tt_content pointing at a news record) changes its parent.
        $this->inlineParentService->markModified($table, $liveUid, $previousInlineParents);

        if ($embeddedRelations !== []) {
            $this->syncInlineParentBookkeeping($table, $liveUid, array_map(
                static fn(array $relation): int => count(array_unique($relation['order'])),
                $embeddedRelations
            ));
        }

        $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(new AfterRecordWriteEvent($table, 'create', $liveUid, $data, $pid));

        // Return the result with live UID
        return $this->createJsonResult([
            'action' => 'create',
            'table' => $table,
            'uid' => $liveUid,
        ] + $this->getRecordUrls($table, $liveUid));
    }
    
    /**
     * Update an existing record
     */
    protected function updateRecord(string $table, int $uid, array $data, ?string $position = null, bool $dispatchEvent = true): CallToolResult
    {
        // "after:N" / "before:N" move the record to N's page, like a pid would.
        // Treat it as one, so the validation checks the page the record ends up on.
        $referencePage = $this->getPositionReferencePage($table, $position);
        if ($referencePage !== null
            && $referencePage !== (array_key_exists('pid', $data) ? (int)$data['pid'] : $this->getWorkspacePid($table, $uid))
        ) {
            $data['pid'] = $referencePage;
        }

        // Validate the data
        $validationResult = $this->validateRecordData($table, $data, 'update', $uid);
        if ($validationResult !== true) {
            return $this->createErrorResult('Validation error: ' . $validationResult);
        }

        $workspaceError = $this->getMissingWorkspaceError($table);
        if ($workspaceError !== null) {
            return $this->createErrorResult($workspaceError);
        }

        // Extract pid as a special field — it's not a TCA column, but setting it
        // on update should move the record to the new page via DataHandler's cmdmap.
        $targetPid = null;
        if (array_key_exists('pid', $data)) {
            $targetPid = (int)$data['pid'];
            unset($data['pid']);
        }

        // Extract inline relations before converting data
        $inlineRelations = $this->extractInlineRelations($table, $data);

        // Convert data for storage. $uid lets FlexForm handling resolve the
        // record's existing type when the type field itself isn't part of
        // this update, so it can pick the right DataStructure.
        $data = $this->convertDataForStorage($table, $data, $uid);

        // For translation records, add l10n_state overrides so DataHandler treats
        // explicitly updated fields as "custom" (not synced from parent)
        $data = $this->ensureL10nStateForTranslation($table, $uid, $data, array_keys($inlineRelations));

        // Resolve the live UID to workspace UID (once, used throughout)
        $workspaceUid = $this->resolveToWorkspaceUid($table, $uid);

        // Taken before the write, which may point the record at another inline parent, or
        // take listed children away from theirs.
        $previousInlineParents = [
            ...$this->inlineParentService->findParents($table, $uid),
            ...$this->findParentsOfClaimedChildren($inlineRelations),
        ];

        // Only run the field datamap if there are actual fields to write.
        // A pid-only move with no field changes leaves $data empty, and
        // calling DataHandler with an empty datamap is a no-op at best.
        if (!empty($data)) {
            $dataMap = [$table => [$workspaceUid => $data]];

            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->BE_USER = $GLOBALS['BE_USER'];
            $dataHandler->start($dataMap, []);
            $dataHandler->process_datamap();

            if (!empty($dataHandler->errorLog)) {
                return $this->createErrorResult('Error updating record: ' . implode(', ', $dataHandler->errorLog));
            }
        }
        
        // Now process inline relations with the resolved parent UID
        $embeddedRelations = [];
        if (!empty($inlineRelations)) {
            $childPid = $this->resolveInlineChildPid($table, $workspaceUid);

            $childDataMap = [];
            $embeddedRelations = $this->processInlineRelations($childDataMap, $table, $workspaceUid, $childPid, $inlineRelations, $uid);

            // A new DataHandler instance is needed even when $childDataMap ends up empty
            // (a pure reorder of already-existing children has nothing to patch), since
            // finalizeEmbeddedInlineRelations() still needs one to issue the reorder.
            $childDataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $childDataHandler->BE_USER = $GLOBALS['BE_USER'];

            if (!empty($childDataMap)) {
                $childDataHandler->start($childDataMap, []);
                $childDataHandler->process_datamap();

                // Check for errors in child processing
                if (!empty($childDataHandler->errorLog)) {
                    return $this->createErrorResult('Error processing inline relations: ' . implode(', ', $childDataHandler->errorLog));
                }

                // Children of children are linked here, once their NEW keys are resolved.
                $this->writePendingNestedForeignFields($childDataHandler);
            }

            if (!empty($embeddedRelations)) {
                // In update context, $uid is already the live UID
                $finalizeResult = $this->finalizeEmbeddedInlineRelations($embeddedRelations, $childDataHandler, $uid);
                if ($finalizeResult !== null) {
                    return $finalizeResult;
                }
            }
        }
        
        // Handle pid change (move to another page) and/or position reordering.
        // pid is a special TYPO3 control field; setting it on update means "move
        // this record to that page". The position parameter (if given) refines
        // where on the new page the record lands.
        if ($targetPid !== null || $position !== null) {
            $moveResult = $this->moveRecord($table, $workspaceUid, $position, $targetPid);
            if ($moveResult !== null) {
                return $moveResult;
            }
        }

        // Like a backend form save: the record counts as modified even if only its inline
        // children changed, and so do the inline parents it belongs to.
        $this->inlineParentService->markModified($table, $uid, $previousInlineParents);

        // After markModified(), so the parent has its workspace version.
        if ($embeddedRelations !== []) {
            $this->syncInlineParentBookkeeping($table, $uid, array_map(
                static fn(array $relation): int => count(array_unique($relation['order'])),
                $embeddedRelations
            ));
        }

        // Suppressed when called as the inner step of translateRecord(), which
        // dispatches a single 'translate' event for the whole operation instead.
        if ($dispatchEvent) {
            $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
            $eventDispatcher->dispatch(new AfterRecordWriteEvent($table, 'update', $uid, $data, null));
        }

        // Return the result with the original live UID. The URLs are left to the
        // caller when this is the inner step of translateRecord().
        return $this->createJsonResult([
            'action' => 'update',
            'table' => $table,
            'uid' => $uid, // Return the live UID that was passed in
        ] + ($dispatchEvent ? $this->getRecordUrls($table, $uid) : []));
    }
    
    /**
     * Delete a record
     */
    protected function deleteRecord(string $table, int $uid): CallToolResult
    {
        $workspaceError = $this->getMissingWorkspaceError($table);
        if ($workspaceError !== null) {
            return $this->createErrorResult($workspaceError);
        }

        // Resolve the live UID to workspace UID
        $workspaceUid = $this->resolveToWorkspaceUid($table, $uid);

        // Idempotency: if a delete placeholder already exists in the current workspace,
        // skip DataHandler. Re-entering process_cmdmap on an already-placeholdered record
        // can undo the placeholder (placeholder count goes 1 → 0) and, in cascade-aware
        // configurations like Gridelements, can wipe sibling drafts as a side effect.
        // Returning the same shape as a fresh delete keeps callers (e.g. an LLM retrying
        // after a transient error) safe.
        if ($this->hasWorkspaceDeletePlaceholder($table, $uid)) {
            return $this->createJsonResult([
                'action' => 'delete',
                'table' => $table,
                'uid' => $uid,
            ]);
        }

        // Once deleted, the record no longer leads to its inline parents.
        $previousInlineParents = $this->inlineParentService->findParents($table, $uid);

        // Delete the record using DataHandler
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->BE_USER = $GLOBALS['BE_USER'];
        $dataHandler->start([], [$table => [$workspaceUid => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();

        // Check for errors
        if ($dataHandler->errorLog) {
            return $this->createErrorResult('Error deleting record: ' . implode(', ', $dataHandler->errorLog));
        }

        $this->inlineParentService->markModified($table, $uid, $previousInlineParents);

        $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(new AfterRecordWriteEvent($table, 'delete', $uid, [], null));

        return $this->createJsonResult([
            'action' => 'delete',
            'table' => $table,
            'uid' => $uid, // Return the live UID that was passed in
        ]);
    }

    /**
     * Check whether a delete placeholder (t3ver_state=2) already exists for the live UID
     * in the BE user's current workspace. Used to make deleteRecord idempotent.
     */
    protected function hasWorkspaceDeletePlaceholder(string $table, int $liveUid): bool
    {
        $wsid = (int)($GLOBALS['BE_USER']->workspace ?? 0);
        if ($wsid === 0 || !$this->isTableWorkspaceCapable($table)) {
            return false;
        }

        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $count = (int)$qb->count('uid')
            ->from($table)
            ->where(
                $qb->expr()->eq('t3ver_oid', $qb->createNamedParameter($liveUid, ParameterType::INTEGER)),
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter($wsid, ParameterType::INTEGER)),
                $qb->expr()->eq('t3ver_state', $qb->createNamedParameter(2, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchOne();

        return $count > 0;
    }
    
    /**
     * Move a record to a new position using DataHandler's cmdmap.
     *
     * @param string|null $position Position vocabulary: "top", "bottom",
     *                              "before:UID", "after:UID". Null means
     *                              "default placement on $targetPid" (top).
     * @param int|null    $targetPid Destination page UID. Null means "stay on
     *                               current page and just reorder".
     * @return CallToolResult|null Error result on failure, null on success
     */
    protected function moveRecord(string $table, int $uid, ?string $position, ?int $targetPid = null): ?CallToolResult
    {
        $destination = $this->resolvePositionToDestination($table, $uid, $position, $targetPid);
        if ($destination === null) {
            return null;
        }

        // DataHandler refuses to move a page into its own rootline, but it compares
        // the uid it is handed. In a workspace that is the version's uid, not the
        // live one, so moving page N into page N reads to it as moving an unrelated
        // record and passes. The version then really does end up below its own live
        // page. Compare live uids before handing the command over.
        if ($table === 'pages') {
            $liveUid = $this->resolveLiveUid($table, $uid);
            $refusal = $liveUid > 0 ? $this->checkMoveDestination($liveUid, $destination) : null;
            if ($refusal !== null) {
                return $this->createErrorResult('Error moving record: ' . $refusal);
            }
        }

        $cmdMap = [$table => [$uid => ['move' => $destination]]];
        $moveDataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $moveDataHandler->BE_USER = $GLOBALS['BE_USER'];
        $moveDataHandler->start([], $cmdMap);
        try {
            $moveDataHandler->process_cmdmap();
        } catch (\Throwable $e) {
            // DataHandler can raise RuntimeException for impossible moves
            // (e.g. moving a page into itself). Surface the cause as a tool
            // error rather than letting the global handler swallow it into a
            // generic "Operation failed" message.
            return $this->createErrorResult('Error moving record: ' . $e->getMessage());
        }

        if (!empty($moveDataHandler->errorLog)) {
            return $this->createErrorResult('Error moving record: ' . implode(', ', $moveDataHandler->errorLog));
        }

        return null;
    }

    /**
     * The uid of the live record behind $uid, which is $uid itself outside a
     * workspace and the t3ver_oid of a versioned record inside one.
     */
    protected function resolveLiveUid(string $table, int $uid): int
    {
        $record = BackendUtility::getRecord($table, $uid, 'uid,t3ver_oid');
        if ($record === null) {
            return 0;
        }

        return (int)($record['t3ver_oid'] ?? 0) ?: (int)$record['uid'];
    }

    /**
     * Why the page $liveUid must not be moved to $destination, or null when it may.
     *
     * $destination follows DataHandler's cmdmap convention: positive is a target
     * page id, negative means "after the record with that uid".
     *
     * @return string|null Reason, phrased to be appended to "Error moving record: "
     */
    protected function checkMoveDestination(int $liveUid, int $destination): ?string
    {
        if ($destination < 0) {
            $pageId = $this->resolveParentPageId(abs($destination));
        } else {
            $pageId = $destination;
        }

        // Walking until the rootline runs out needs no depth limit, only a way to
        // stop on a tree that is already circular somewhere above the destination.
        // A counter does both at once but cannot tell the two apart, and on a deep
        // tree it quietly reports "safe" after giving up. Remembering what has been
        // seen terminates on the first repeat and leaves depth alone.
        $seen = [];
        while ($pageId > 0) {
            if ($pageId === $liveUid) {
                return sprintf(
                    'cannot move pages:%d into itself or one of its own subpages',
                    $liveUid
                );
            }
            if (isset($seen[$pageId])) {
                // The destination's own ancestry loops, independently of the page
                // being moved. Nothing can be moved into a page whose rootline does
                // not resolve, and reporting it here beats the exception DataHandler
                // raises further in, which names a page nobody asked about.
                return sprintf(
                    'the rootline of destination pages:%d is circular, so it cannot receive pages:%d',
                    $pageId,
                    $liveUid
                );
            }
            $seen[$pageId] = true;

            $parentPageId = $this->resolveParentPageId($pageId);
            if ($parentPageId === null) {
                return null;
            }
            $pageId = $parentPageId;
        }

        return null;
    }

    /**
     * The parent page of $pageId as the current workspace sees it.
     *
     * Walking live pids is not enough. A page moved inside a workspace keeps its
     * live pid until the workspace is published, so a chain that is circular in
     * the workspace still looks well-formed live, and the move is let through.
     * The overlay reports the staged location in `pid` (the live one moves to
     * `ORIG_pid`), which is what this check has to follow.
     *
     * @return int|null Null when the page does not exist
     */
    protected function resolveParentPageId(int $pageId): ?int
    {
        // workspaceOL() needs all four fields to recognise a versioned record;
        // handed a pid-only row it silently leaves it alone.
        $row = BackendUtility::getRecord('pages', $pageId, 'uid,pid,t3ver_oid,t3ver_state');
        if ($row === null) {
            return null;
        }

        BackendUtility::workspaceOL('pages', $row);
        if (!is_array($row)) {
            return null;
        }

        return (int)$row['pid'];
    }

    /**
     * Convert a position string ("top", "bottom", "after:UID", "before:UID")
     * into a DataHandler move destination integer.
     *
     * @param string|null $position Position vocabulary, or null for "default
     *                              placement on $targetPid".
     * @param int|null    $targetPid Override the page the move targets. When
     *                               null, the record's current pid is used.
     * @return int|null Destination pid (positive=page, negative=after record), null if no move needed
     */
    protected function resolvePositionToDestination(string $table, int $uid, ?string $position, ?int $targetPid = null): ?int
    {
        if ($targetPid !== null) {
            $pid = $targetPid;
        } else {
            $record = BackendUtility::getRecord($table, $uid, 'pid');
            if ($record === null) {
                return null;
            }
            $pid = (int)$record['pid'];
        }

        // No position vocabulary given: a positive destination pid tells
        // DataHandler "move to this page (at top)". This is the natural
        // default for a pid-only move.
        if ($position === null) {
            return $pid;
        }

        if ($position === 'bottom') {
            $sortingField = $this->tableAccessService->getSortingFieldName($table);
            if ($sortingField === null) {
                // Without a sortby field there's no meaningful "bottom" within
                // the same page; only return the target pid when we're actually
                // moving across pages, so the cross-page move still happens.
                return $targetPid !== null ? $pid : null;
            }
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)
                ->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $GLOBALS['BE_USER']->workspace ?? 0));

            $lastRecord = $qb
                ->select('uid')
                ->from($table)
                ->where(
                    $qb->expr()->eq('pid', $qb->createNamedParameter($pid, ParameterType::INTEGER)),
                    $qb->expr()->neq('uid', $qb->createNamedParameter($uid, ParameterType::INTEGER))
                )
                ->orderBy($sortingField, 'DESC')
                ->addOrderBy('uid', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if ($lastRecord) {
                return -(int)$lastRecord['uid'];
            }
            // Empty target page. For a same-page reorder there's nothing to do;
            // for a cross-page move we still need to issue the move, so return
            // the target pid (DataHandler treats positive = top of that page,
            // which is also the bottom on an empty page).
            return $targetPid !== null ? $pid : null;
        }

        if ($position === 'top') {
            return $pid;
        }

        if (strpos($position, 'after:') === 0) {
            $referenceUid = (int)substr($position, strlen('after:'));
            $wsUid = $this->resolveToWorkspaceUid($table, $referenceUid);
            return -$wsUid;
        }

        if (strpos($position, 'before:') === 0) {
            $referenceUid = (int)substr($position, strlen('before:'));
            $sortingField = $this->tableAccessService->getSortingFieldName($table);
            if ($sortingField === null) {
                return $pid;
            }

            // Workspace-aware lookup: resolve to workspace version for correct pid/sorting
            $refRecord = BackendUtility::getRecord($table, $referenceUid);
            if ($refRecord) {
                BackendUtility::workspaceOL($table, $refRecord);
            }
            if ($refRecord === null) {
                return $pid;
            }

            $refPid = (int)$refRecord['pid'];
            $refSorting = (int)$refRecord[$sortingField];
            $refUid = (int)$refRecord['uid'];

            // Find the predecessor: workspace-aware, with UID tiebreak for equal sorting
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)
                ->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $GLOBALS['BE_USER']->workspace ?? 0));

            $predecessorRecord = $qb
                ->select('uid')
                ->from($table)
                ->where(
                    $qb->expr()->eq('pid', $qb->createNamedParameter($refPid, ParameterType::INTEGER)),
                    $qb->expr()->or(
                        $qb->expr()->lt($sortingField, $qb->createNamedParameter($refSorting, ParameterType::INTEGER)),
                        $qb->expr()->and(
                            $qb->expr()->eq($sortingField, $qb->createNamedParameter($refSorting, ParameterType::INTEGER)),
                            $qb->expr()->lt('uid', $qb->createNamedParameter($refUid, ParameterType::INTEGER))
                        )
                    )
                )
                ->orderBy($sortingField, 'DESC')
                ->addOrderBy('uid', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if ($predecessorRecord) {
                return -(int)$predecessorRecord['uid'];
            }

            // No previous record — target is at the top of the page
            return $refPid;
        }

        return null;
    }

    /**
     * Translate a record to another language
     */
    protected function translateRecord(string $table, int $uid, int $targetLanguageUid, array $data = []): CallToolResult
    {
        $workspaceError = $this->getMissingWorkspaceError($table);
        if ($workspaceError !== null) {
            return $this->createErrorResult($workspaceError);
        }

        // Check if table supports translations
        $languageField = $this->tableAccessService->getLanguageFieldName($table);
        if (!$languageField) {
            return $this->createErrorResult('Table ' . $table . ' does not support translations');
        }

        // Check if translation parent field exists
        $translationParentField = $this->tableAccessService->getTranslationParentFieldName($table);
        if (!$translationParentField) {
            return $this->createErrorResult('Table ' . $table . ' does not have a translation parent field configured');
        }

        // Get the record to be translated. One the user may not read is refused
        // like a missing one, before anything about it is checked.
        $record = BackendUtility::getRecord($table, $uid);
        $readableRecord = $record;
        if (is_array($readableRecord)) {
            BackendUtility::workspaceOL($table, $readableRecord);
        }
        if (!$record || !is_array($readableRecord)
            || !GeneralUtility::makeInstance(PageAccessService::class)->isRecordReadable($table, $readableRecord)
        ) {
            return $this->createErrorResult('Record not found');
        }

        // Check if this is already a translation
        if (!empty($record[$translationParentField]) && $record[$translationParentField] > 0) {
            return $this->createErrorResult('Cannot translate a record that is already a translation. Translate the original record instead.');
        }

        // Check if translation already exists
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($table);

        $existingTranslation = $queryBuilder
            ->select('uid')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq($translationParentField, $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq($languageField, $queryBuilder->createNamedParameter($targetLanguageUid, ParameterType::INTEGER))
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        if ($existingTranslation) {
            $targetIsoCode = $this->languageService->getIsoCodeFromUid($targetLanguageUid) ?? $targetLanguageUid;
            return $this->createErrorResult('Translation already exists for language "' . $targetIsoCode . '" (UID: ' . $existingTranslation . ')');
        }

        // The field values that will be applied to the new translation
        // (everything except the language control fields).
        $fieldValues = $data;
        unset(
            $fieldValues['sys_language_uid'],
            $fieldValues[$languageField],
            $fieldValues[$translationParentField],
            $fieldValues['pid'],
            $fieldValues['uid']
        );

        // Validate them BEFORE creating the translation: a validation error
        // (unknown field, bad value) must not leave a half-done placeholder
        // translation behind that would make a corrected retry fail with
        // "Translation already exists".
        if (!empty($fieldValues)) {
            // Validate $fieldValues itself, not a throwaway copy: the method
            // normalizes by reference (ISO dates to timestamps, arrays to CSV),
            // and those normalized values are what gets persisted and reported
            // in the event below. The normalizations are guarded by type checks,
            // so updateRecord() re-validating them is a no-op.
            // Validate against the record as the translation will be (its language and
            // parent), so display conditions like FIELD:sys_language_uid:>:0 judge the
            // fields the way updateRecord() does once the translation exists.
            $validationResult = $this->validateRecordData($table, $fieldValues, 'update', $uid, 0, [
                $languageField => $targetLanguageUid,
                $translationParentField => $uid,
            ]);
            if ($validationResult !== true) {
                return $this->createErrorResult('Validation error: ' . $validationResult);
            }
        }

        // Use DataHandler to create the translation
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->BE_USER = $GLOBALS['BE_USER'];

        // Use the localize command to create a translation
        $cmdMap = [
            $table => [
                $uid => [
                    'localize' => $targetLanguageUid
                ]
            ]
        ];

        $dataHandler->start([], $cmdMap);
        $dataHandler->process_cmdmap();

        // Check for errors
        if (!empty($dataHandler->errorLog)) {
            return $this->createErrorResult('Error creating translation: ' . implode(', ', $dataHandler->errorLog));
        }

        // Get the UID of the newly created translation
        $newTranslationUid = null;
        if (isset($dataHandler->copyMappingArray[$table][$uid])) {
            $newTranslationUid = $dataHandler->copyMappingArray[$table][$uid];
        }

        if (!$newTranslationUid) {
            // Try to find the translation we just created
            $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
                ->getQueryBuilderForTable($table);

            $newTranslationUid = $queryBuilder
                ->select('uid')
                ->from($table)
                ->where(
                    $queryBuilder->expr()->eq($translationParentField, $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)),
                    $queryBuilder->expr()->eq($languageField, $queryBuilder->createNamedParameter($targetLanguageUid, ParameterType::INTEGER))
                )
                ->orderBy('uid', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
        }

        $targetIsoCode = $this->languageService->getIsoCodeFromUid($targetLanguageUid) ?? $targetLanguageUid;

        // Apply the translated field values that came with the call (the schema
        // documents `data` as required for translate). DataHandler's localize
        // only produces "[Translate to ...]" placeholder copies - without this
        // step the provided translations would be silently dropped and a second
        // update call would be needed. The values were validated above, before
        // the translation was created.
        if ($newTranslationUid && !empty($fieldValues)) {
            $updateResult = $this->updateRecord($table, (int)$newTranslationUid, $fieldValues, null, false);
            if ($updateResult->isError) {
                return $this->createErrorResult(
                    'Translation record was created (uid ' . $newTranslationUid . '), but applying the translated '
                    . 'field values failed: ' . ($updateResult->content[0]->text ?? 'unknown error')
                    . ' Use action "update" on the translation record to set the fields.'
                );
            }
        }

        if ($newTranslationUid) {
            $this->inlineParentService->markModified($table, (int)$newTranslationUid);

            // Dispatch the same normalized representation that updateRecord()
            // persists (dates as timestamps etc.), not the raw tool input.
            $eventFieldValues = !empty($fieldValues) ? $this->convertDataForStorage($table, $fieldValues, (int)$newTranslationUid) : [];
            $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
            $eventDispatcher->dispatch(new AfterRecordWriteEvent($table, 'translate', (int)$newTranslationUid, $eventFieldValues, null));
        }

        return $this->createJsonResult([
            'action' => 'translate',
            'table' => $table,
            'sourceUid' => $uid,
            'translationUid' => $newTranslationUid ?: 'Translation created but UID not found',
            'targetLanguage' => $targetIsoCode,
        ] + ($newTranslationUid ? $this->getRecordUrls($table, (int)$newTranslationUid) : []));
    }

    /**
     * frontend_url / preview_url of a record that was just written, so the result
     * of an edit can be shown right away. Empty for records without a frontend view.
     *
     * @return array{frontend_url?: string, preview_url?: string}
     */
    protected function getRecordUrls(string $table, int $uid): array
    {
        try {
            $record = BackendUtility::getRecordWSOL($table, $uid);
            if (!is_array($record)) {
                return [];
            }
            return GeneralUtility::makeInstance(RecordUrlService::class)->getUrls($table, [$record])[0] ?? [];
        } catch (\Throwable $e) {
            // The write itself succeeded, a missing link must not turn it into an error
            $this->logException($e, sprintf('resolving URLs of %s:%d', $table, $uid));
            return [];
        }
    }

    /**
     * Record type a record has after a write, as the backend form sees it.
     *
     * A type given in the data wins. Otherwise an existing record keeps its type,
     * taken from the workspace version the write goes to (it may differ from the
     * live row). A new record gets the type the backend form initializes it with
     * (TCAdefaults of page and user TSconfig, then the TCA default). Tables
     * without a local type field have no record type ('').
     *
     * @param array|null $existingRecord Existing record with workspace overlay applied, null for new records
     * @param array|null $newRecordRow Row of a new record as the backend form initializes it
     */
    protected function resolveRecordType(string $table, array $data, ?array $existingRecord, ?array $newRecordRow = null): string
    {
        $typeField = $this->tableAccessService->getTypeFieldName($table);
        if ($typeField === null || $typeField === '') {
            return '';
        }
        if (isset($data[$typeField]) && is_scalar($data[$typeField])) {
            return (string)$data[$typeField];
        }
        if ($existingRecord !== null) {
            return (string)($existingRecord[$typeField] ?? '');
        }
        if ($newRecordRow !== null && isset($newRecordRow[$typeField]) && is_scalar($newRecordRow[$typeField])) {
            return (string)$newRecordRow[$typeField];
        }
        return (string)($GLOBALS['TCA'][$table]['columns'][$typeField]['config']['default'] ?? '');
    }

    /**
     * Validate record data against TCA
     * 
     * @param int|null $uid Record UID (required for update actions)
     * @param array $recordOverrides Values the record will have that differ from the stored
     *        record $uid, e.g. the language fields of a translation that is not created yet
     * @return true|string True if valid, error message if invalid
     */
    protected function validateRecordData(string $table, array &$data, string $action, ?int $uid = null, int $pid = 0, array $recordOverrides = [])
    {
        // Table access has already been validated by ensureTableAccess() before this method is called
        // No need to re-check table existence here

        // Special handling for uid and pid
        if (isset($data['uid'])) {
            return "Field 'uid' cannot be modified directly";
        }
        // 'pid' is a special TYPO3 control field, not a TCA columns entry.
        // On create it's passed as a separate argument; on update it triggers
        // a move via DataHandler's cmdmap (handled by the caller). Either way
        // it must skip the TCA columns check below.

        // Reject fields without a TCA columns entry. DataHandler silently drops
        // such fields on update/create (control-only fields like 'sorting' live in
        // TCA ctrl.sortby, not columns; typos have no entry at all), so returning
        // success without writing them would be a lying response.
        foreach (array_keys($data) as $fieldName) {
            if ($fieldName === 'pid') {
                continue;
            }
            if (!$this->tableAccessService->getFieldConfig($table, $fieldName)) {
                return "Field '{$fieldName}' does not exist in table '{$table}' and cannot be written";
            }
        }

        // colPos holds one column. The select validation splits lists and
        // comma-separated strings, and DataHandler drops empty entries of a CSV
        // value, so [1] and "1," both end up as column 1. Reduce such a value to
        // that column first, so every check sees what storage receives, and refuse
        // more than one column.
        if ($table === 'tt_content' && array_key_exists('colPos', $data)) {
            $columns = $data['colPos'];
            if (is_string($columns) && str_contains($columns, ',')) {
                $columns = GeneralUtility::trimExplode(',', $columns, true);
            }
            if (is_array($columns)) {
                if (count($columns) !== 1 || !is_scalar(reset($columns))) {
                    return "Field 'colPos' takes a single column number, not a list";
                }
                $data['colPos'] = reset($columns);
            }
        }

        // Build merged record context for dynamic select item resolution (itemsProcFunc, TSconfig)
        $currentRecord = null;
        $recordShownBefore = null;
        if ($action === 'update' && $uid) {
            $existingRecord = BackendUtility::getRecord($table, $uid) ?? [];

            // An update must never move a record into another language. An LLM that
            // "translates" by updating the original would otherwise turn the
            // default-language record itself into the translation: once published, the
            // page vanishes from the default-language site, and the backend form can't
            // change it back. Repeating the current value is harmless and stays allowed.
            // Compare against the workspace version, which is what ReadTable shows and
            // what this update writes to; it may differ from the live row.
            $currentRecord = $existingRecord;
            if ($currentRecord !== []) {
                BackendUtility::workspaceOL($table, $currentRecord);
                if (!is_array($currentRecord)) {
                    $currentRecord = $existingRecord;
                }
            }
            // A record the user may not read is refused like a missing one, before its
            // stored values (record type, display conditions, ...) decide any check:
            // the outcome of those checks would reveal its content otherwise.
            if ($currentRecord === [] || !GeneralUtility::makeInstance(PageAccessService::class)->isRecordReadable($table, $currentRecord)) {
                return "Record {$uid} not found in table '{$table}'";
            }
            // The stored record decides which fields were shown before this write
            $recordShownBefore = $currentRecord;
            if ($recordOverrides !== []) {
                $existingRecord = array_replace($existingRecord, $recordOverrides);
                $currentRecord = array_replace($currentRecord, $recordOverrides);
            }
            $languageControlFields = array_filter([
                $this->tableAccessService->getLanguageFieldName($table),
                $this->tableAccessService->getTranslationParentFieldName($table),
            ]);
            foreach ($languageControlFields as $controlField) {
                if (!array_key_exists($controlField, $data) || !array_key_exists($controlField, $currentRecord)) {
                    continue;
                }
                $newValue = $data[$controlField];
                if (!is_numeric($newValue) || (int)$newValue !== (int)$currentRecord[$controlField]) {
                    return "Field '{$controlField}': the language of an existing record can't be changed. "
                        . "Use action 'translate' to create a translation.";
                }
            }

            // The workspace version is what this update writes to. Its page and
            // column may differ from the live row (e.g. moved in the workspace), and
            // select items and placement have to be checked where it really is.
            $mergedRecord = array_merge($currentRecord, $data);
        } else {
            $mergedRecord = array_merge($data, ['pid' => $pid]);
        }

        // Effective pid for TSconfig context (page where the record will live)
        $effectivePid = isset($mergedRecord['pid']) ? (int)$mergedRecord['pid'] : 0;
        if ($effectivePid < 0) {
            // Negative pid in DataHandler datamap means "after this record uid";
            // resolve to the referenced record's actual page id.
            $refRecord = BackendUtility::getRecord($table, abs($effectivePid), 'pid');
            $effectivePid = $refRecord['pid'] ?? 0;
        }

        // Page at which TCEFORM field visibility has to be resolved. For every table
        // except `pages` that is the page the record lives on, so $effectivePid is
        // right. For a page record it is that page itself: page TSconfig accumulates
        // down the rootline, so a field the page re-enables for its own subtree still
        // looks disabled when resolved at the parent. FormEngine makes the same
        // distinction; BackendUtility::getTSCpid() encodes it but is deprecated as of
        // TYPO3 14, so the one relevant line is inlined. (#120)
        $tsConfigPid = ($table === 'pages' && $action === 'update' && $uid !== null)
            ? $uid
            : $effectivePid;

        // tt_content additionally honours TCEMAIN.table.tt_content.disableCTypes.
        // FormDataCompiler doesn't apply this — it's used by the New Content
        // Element Wizard — so reject those values explicitly so the LLM gets a
        // clear error instead of a silent success.
        if ($table === 'tt_content' && isset($data['CType'])) {
            $TSconfig = BackendUtility::getPagesTSconfig($this->tableAccessService->resolveTSconfigPid($effectivePid));
            $disableCTypes = $TSconfig['TCEMAIN.']['table.']['tt_content.']['disableCTypes'] ?? '';
            if (!empty($disableCTypes)) {
                $disabled = GeneralUtility::trimExplode(',', $disableCTypes, true);
                if (in_array((string)$data['CType'], $disabled, true)) {
                    return "Field 'CType' value '{$data['CType']}' is disabled by TCEMAIN.table.tt_content.disableCTypes for this page";
                }
            }
        }

        // A new record starts with the values the backend form would give it. They
        // decide the record type when the data has none (TCAdefaults) and fill
        // required fields the data leaves empty (e.g. news "datetime").
        $newRecordRow = $action === 'create'
            ? GeneralUtility::makeInstance(NewRecordInitializer::class)->initialize($table, $effectivePid, $data)
            : null;

        // Record type the record has after this write. TCEFORM may disable a field
        // globally and re-enable it for single types (or the other way round), so
        // the access check below has to know it, just like the backend form does.
        $typeField = $this->tableAccessService->getTypeFieldName($table);
        $recordType = $this->resolveRecordType($table, $data, $currentRecord, $newRecordRow);

        // Validate and convert field values
        $dateTimeService = GeneralUtility::makeInstance(DateTimeFieldService::class);
        foreach ($data as $fieldName => $value) {
            $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
            if (!$fieldConfig) {
                continue;
            }

            // Check if field is accessible (exclude fields, inaccessible inline
            // relations, TCEFORM disabled for this page and record type). Positional
            // fields like colPos pass the TCEFORM part, see isPositionalField().
            $denialReason = $this->tableAccessService->getFieldAccessDenialReason($table, $fieldName, $recordType, $tsConfigPid);
            if ($denialReason !== null) {
                return $this->formatFieldNotAccessible($fieldName, $denialReason);
            }

            // Validate field value (with record context for dynamic select item resolution)
            $validationError = $this->tableAccessService->validateFieldValue($table, $fieldName, $value, $mergedRecord);
            if ($validationError !== null) {
                if ($table === 'tt_content' && $fieldName === 'colPos') {
                    $validationError .= $this->describeColumnItems($mergedRecord, (int)$effectivePid);
                }
                return $validationError;
            }
            
            // Date/time fields: hand DataHandler the value it stores as is (timestamp,
            // seconds since midnight or native local DB string). An ISO string would be
            // shifted by the server's UTC offset in TYPO3 13 (see DateTimeFieldService).
            if ($dateTimeService->getSettingsFromConfig($fieldConfig['config'] ?? []) !== null) {
                $dateTimeError = $this->convertDateTimeFields($table, $data, [$fieldName]);
                if ($dateTimeError !== null) {
                    return $dateTimeError;
                }
                continue;
            }
            
            // Validate inline/file field type
            if ($fieldConfig['config']['type'] === 'inline' || $fieldConfig['config']['type'] === 'file') {
                // Validate inline relation data
                $validationError = $this->validateInlineRelationData($fieldConfig, $value);
                if ($validationError !== null) {
                    return "Field '{$fieldName}': " . $validationError;
                }
                // Embedded children are written by DataHandler, which silently skips an
                // empty required field instead of reporting it. Check them like a record
                // of their own before anything is written.
                $foreignTable = (string)($fieldConfig['config']['foreign_table'] ?? '');
                if ($this->tableAccessService->isEmbeddedChildTable($foreignTable)) {
                    $validationError = $this->validateEmbeddedChildren(
                        $foreignTable,
                        $data[$fieldName],
                        $this->resolveInlineChildValidationPid($table, $action, $uid, $effectivePid),
                        $this->getInlineOwnershipFields($fieldConfig['config'], $table)
                    );
                    if ($validationError !== null) {
                        return "Field '{$fieldName}', " . $validationError;
                    }
                }
                continue;
            }
            // Convert arrays to comma-separated strings for multi-value fields
            elseif (is_array($value)) {
                $fieldType = $fieldConfig['config']['type'] ?? '';
                if (in_array($fieldType, ['select', 'category']) || 
                    ($fieldType === 'group' && !empty($fieldConfig['config']['multiple']))) {
                    $data[$fieldName] = implode(',', array_map('strval', $value));
                }
            }
        }

        if ($table === 'tt_content') {
            $columnError = $this->validateColumnPlacement($data, $action, $mergedRecord, $currentRecord, $newRecordRow, (int)$effectivePid);
            if ($columnError !== null) {
                return $columnError;
            }
        }

        // After validating all field values, check field availability based on record type
        // This ensures type field validation happens first

        // Get available fields for this record type. Handed no page, this resolves
        // TCEFORM at a fallback page, which drops fields that page TSconfig enables
        // only where the record actually lives. Use the same page as the per-field
        // check above so the two agree. (#120)
        $availableFields = $this->tableAccessService->getAvailableFields($table, $recordType, $tsConfigPid ?: null);
        
        // The type field itself should always be available if it exists
        if ($typeField) {
            $typeFieldConfig = $this->tableAccessService->getFieldConfig($table, $typeField);
            if ($typeFieldConfig) {
                $availableFields[$typeField] = $typeFieldConfig;
            }
        }

        // The language field (ctrl.languageField, e.g. sys_language_uid) is a control
        // field the MCP manages itself: it is converted from ISO codes, set by the
        // translate action, and defaulted for non-admin permission checks (see
        // ensureLanguageField()). TYPO3 does not list it in the showitem of every
        // language-aware table — most notably `pages`, where translations are handled by
        // the dedicated localize workflow instead of by editing the field. As of TYPO3
        // 13.3 the field is even auto-injected into content-type showitems but never into
        // pages (feature #104814). Without this, getAvailableFields() (derived from the
        // showitem) would omit it and validation would wrongly reject a value the MCP
        // itself added. Treat it as always available, mirroring the type field. (#94)
        $languageField = $this->tableAccessService->getLanguageFieldName($table);
        if ($languageField) {
            $languageFieldConfig = $this->tableAccessService->getFieldConfig($table, $languageField);
            if ($languageFieldConfig) {
                $availableFields[$languageField] = $languageFieldConfig;
            }
        }

        // If we have type-specific configuration, validate field availability
        if (!empty($availableFields) || !empty($typeField)) {
            // Check each field in data is available
            foreach ($data as $fieldName => $value) {
                // Skip fields that don't exist in TCA (already validated above)
                if (!$this->tableAccessService->getFieldConfig($table, $fieldName)) {
                    continue;
                }
                
                // Special handling for FlexForm fields which are dynamically added
                if ($this->isFlexFormField($table, $fieldName)) {
                    // FlexForm fields are valid if they exist in TCA, even if not in showitem
                    continue;
                }
                
                // Special handling for passthrough fields (often used for inline relations)
                $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
                if ($fieldConfig && isset($fieldConfig['config']['type']) && $fieldConfig['config']['type'] === 'passthrough') {
                    // Passthrough fields are valid if they exist in TCA, even if not in showitem
                    // Example: tx_news_related_news stores the foreign key for inline relations
                    continue;
                }
                
                
                // If we have available fields configured and this field is not in the list.
                // Name both reasons it can be missing: the field is genuinely not part of
                // the record type, or TCEFORM TSconfig disables it for this page. Naming
                // only the first sends readers hunting through the TCA, where nothing is
                // wrong. The original phrase is kept verbatim so existing assertions on
                // the message still hold.
                if (!empty($availableFields) && !isset($availableFields[$fieldName])) {
                    return sprintf(
                        "Field '%s' is not available for this record type ('%s' in table '%s'), "
                        . 'or it is disabled by TCEFORM TSconfig for page %d',
                        $fieldName,
                        $recordType,
                        $table,
                        $tsConfigPid
                    );
                }
            }
        }

        $requiredError = $this->validateRequiredFields(
            $table,
            $data,
            $action,
            $availableFields,
            $recordType,
            $currentRecord,
            $uid,
            $newRecordRow,
            $tsConfigPid,
            $recordShownBefore
        );
        if ($requiredError !== null) {
            return $requiredError;
        }

        return true;
    }

    /**
     * "Field 'x' is not accessible: <reason>." plus what to do about it.
     */
    protected function formatFieldNotAccessible(string $fieldName, string $reason): string
    {
        return sprintf(
            "Field '%s' is not accessible: %s. Leave the field out of the data.",
            $fieldName,
            $reason
        );
    }

    /**
     * Names the columns behind the colPos values, so a refused colPos tells the
     * reader which column to pick instead of a bare list of numbers. The items are
     * the ones the value was checked against: the columns of the page's backend
     * layout, or the grid columns of a b13/container parent.
     */
    protected function describeColumnItems(array $mergedRecord, int $pageId): string
    {
        $resolved = GeneralUtility::makeInstance(SelectItemResolver::class)
            ->resolveSelectItems('tt_content', 'colPos', $mergedRecord);
        if ($resolved === null || $resolved['values'] === []) {
            return '';
        }
        $columns = array_map(
            static function (string $value) use ($resolved): string {
                $label = TableAccessService::translateLabel((string)($resolved['labels'][$value] ?? ''));
                return $label !== '' ? sprintf('%s (%s)', $value, $label) : $value;
            },
            $resolved['values']
        );
        $containerUid = (int)($mergedRecord['tx_container_parent'] ?? 0);
        return sprintf(
            '. colPos is the column the element is placed in; %s has these columns: %s',
            $containerUid > 0 ? sprintf('its container (tx_container_parent %d)', $containerUid) : sprintf('the backend layout of page %d', $pageId),
            implode(', ', $columns)
        );
    }

    /**
     * Page that "after:N" / "before:N" places a record on: the page of record N
     * (its workspace version). DataHandler puts the record there whatever pid
     * the write names, and that reference wins on purpose (#50). The checks of
     * the write (page access, TCEFORM, columns) have to run for this page, not
     * for the named one. Null without such a reference, or when N does not
     * exist (left to the position handling).
     */
    protected function getPositionReferencePage(string $table, ?string $position): ?int
    {
        foreach (['after:', 'before:'] as $prefix) {
            if ($position !== null && str_starts_with($position, $prefix)) {
                return $this->getWorkspacePid($table, (int)substr($position, strlen($prefix)));
            }
        }
        return null;
    }

    /**
     * Page of a record as the current workspace sees it (a record moved in the
     * workspace is on its new page), or null when the record does not exist.
     */
    protected function getWorkspacePid(string $table, int $uid): ?int
    {
        $record = BackendUtility::getRecord($table, $uid);
        if (!is_array($record)) {
            return null;
        }
        $liveRecord = $record;
        BackendUtility::workspaceOL($table, $record);
        return (int)((is_array($record) ? $record : $liveRecord)['pid'] ?? 0);
    }

    /**
     * A container child's column comes from the colPos items as well:
     * b13/container's itemsProcFunc offers the grid column that matches the
     * child's colPos, and nothing when the grid has no such column. An empty
     * list would make the select validation fall back to the static TCA items
     * (0-3), so a child could land in a column its container never renders.
     */
    protected function validateContainerColumn(array $record, int $colPos, int $containerUid, int $pageId): ?string
    {
        $resolved = GeneralUtility::makeInstance(SelectItemResolver::class)->resolveSelectItems(
            'tt_content',
            'colPos',
            array_merge($record, ['pid' => $pageId, 'colPos' => $colPos, 'tx_container_parent' => $containerUid])
        );
        if ($resolved === null || $resolved['values'] !== []) {
            return null;
        }
        return sprintf(
            "Field 'colPos' value '%d' is not a column of the container it is placed in (tx_container_parent %d). "
            . 'Use a column of that container, or set tx_container_parent to 0 to place the element in a column of the page.',
            $colPos,
            $containerUid
        );
    }

    /**
     * Checks the column a content element ends up in whenever it is placed: on
     * create, and on update when colPos or the page changes. The column is the
     * one given in the data, else the one the element already has (its
     * workspace version), else the default of a new element. Elements that stay
     * where they are remain editable, even in a column checked out below.
     *
     * - A column the page does not have is refused. When colPos was given, the
     *   field validation already checked it against the colPos items (the
     *   columns of the page's backend layout); a move to another page without
     *   colPos is checked here, otherwise the element would vanish into a
     *   column the target page does not show.
     * - The page module only lets a user place content in the columns that
     *   mod.SHARED.colPos_list allows (page TSconfig, or user TSconfig via
     *   page.mod.SHARED.colPos_list); the other columns are shown as
     *   restricted. The colPos items do not know this limit.
     *
     * Children of b13/container elements sit in the grid columns of their
     * container instead, which the page layout and mod.SHARED.colPos_list do not
     * cover. Their column must be one the container grid offers. An element that
     * leaves its container counts as placed in a page column.
     *
     * Inline children are in no page column at all: the content elements of a news
     * record, a product or a reference (tx_news_related_news and the like) belong
     * to their parent's inline field. The page module does not show them, and
     * FormEngine does not check their column when they are added in the parent's
     * form. Record folders close every column with mod.SHARED.colPos_list = -1,
     * which must not block the content elements of their records. An element
     * that leaves its parent counts as placed in a page column.
     */
    protected function validateColumnPlacement(
        array $data,
        string $action,
        array $mergedRecord,
        ?array $currentRecord,
        ?array $newRecordRow,
        int $pageId
    ): ?string {
        if ($action === 'translate' || $pageId <= 0) {
            return null;
        }
        $colPosGiven = array_key_exists('colPos', $data);
        $record = array_merge($newRecordRow ?? [], $mergedRecord);
        $colPos = $record['colPos'] ?? $GLOBALS['TCA']['tt_content']['columns']['colPos']['config']['default'] ?? 0;
        if (!is_numeric($colPos)) {
            return null;
        }
        $colPos = (int)$colPos;
        $containerUid = (int)($record['tx_container_parent'] ?? 0);

        if ($this->inlineParentService->findParentsOfRow('tt_content', $record) !== []) {
            return null;
        }

        $pageChanged = $currentRecord !== null && (int)($currentRecord['pid'] ?? 0) !== $pageId;
        // An element that leaves its inline parent becomes page content, like one
        // that leaves its container.
        $columnChanged = $currentRecord === null
            || (int)($currentRecord['colPos'] ?? 0) !== $colPos
            || (int)($currentRecord['tx_container_parent'] ?? 0) !== $containerUid
            || $this->inlineParentService->findParentsOfRow('tt_content', $currentRecord) !== [];
        if ($action !== 'create' && !$pageChanged && !$columnChanged) {
            return null;
        }

        if ($containerUid > 0) {
            return $this->validateContainerColumn($record, $colPos, $containerUid, $pageId);
        }

        if (!$colPosGiven) {
            $context = array_merge($record, ['pid' => $pageId, 'colPos' => $colPos]);
            if ($this->tableAccessService->validateFieldValue('tt_content', 'colPos', $colPos, $context) !== null) {
                return sprintf(
                    "The element would be in colPos %d, which page %d does not have; set colPos as well",
                    $colPos,
                    $pageId
                ) . $this->describeColumnItems($context, $pageId);
            }
        }

        $colPosList = trim((string)(BackendUtility::getPagesTSconfig($pageId)['mod.']['SHARED.']['colPos_list'] ?? ''));
        if ($colPosList === '') {
            return null;
        }
        $allowedColumns = array_unique(GeneralUtility::intExplode(',', $colPosList, true));
        if (in_array($colPos, $allowedColumns, true)) {
            return null;
        }

        $columnNames = [];
        try {
            $columnNames = GeneralUtility::makeInstance(BackendLayoutView::class)
                ->getBackendLayoutForPage($pageId)
                ->getUsedColumns();
        } catch (\Throwable) {
            // Names are only decoration for the message.
        }
        $describe = static function (int $column) use ($columnNames): string {
            $name = (string)($columnNames[$column] ?? '');
            return $name !== '' ? sprintf('%d (%s)', $column, TableAccessService::translateLabel($name)) : (string)$column;
        };
        $placeable = array_values(array_filter(
            $allowedColumns,
            static fn(int $column): bool => $columnNames === [] || isset($columnNames[$column])
        ));

        return sprintf(
            "Field 'colPos' value '%d': this column of page %d is restricted for the backend user "
            . '(mod.SHARED.colPos_list), the page module does not let it place content there. %s',
            $colPos,
            $pageId,
            $placeable === []
                ? 'No column of this page is open for new content. If the element belongs to a record '
                    . '(e.g. the content elements of a news record), set the field that links it to that '
                    . 'record (e.g. tx_news_related_news) in the same write.'
                : 'Use one of these columns: ' . implode(', ', array_map($describe, $placeable)) . '.'
        );
    }

    /**
     * Check that the required fields of the record type are filled after the write.
     *
     * - create: a required field the data leaves empty is filled with the value the
     *   backend form initializes a new record with (see NewRecordInitializer), or else
     *   the TCA default of the type. The value is written into $data, so the stored
     *   record is the one that was checked. Fields that stay empty are refused.
     * - update/translate: given fields must not be empty. Other fields are only
     *   checked when the record type changes, against the stored values.
     * - A field with a displayCond is only required when the backend form shows it.
     *   Conditions DisplayConditionService can evaluate are evaluated on the record
     *   after the write; a field it shows only now (e.g. after switching a variant
     *   field) is checked against its stored value. A condition it cannot evaluate
     *   (USER, VERSION, relation fields) only checks values the caller sends.
     *
     * @param array $data Record data; on create, filled defaults are added
     * @param array|null $newRecordRow Row of a new record as the backend form initializes it
     * @return string|null Error message, null if all required fields are filled
     */
    protected function validateRequiredFields(
        string $table,
        array &$data,
        string $action,
        array $availableFields,
        string $recordType,
        ?array $currentRecord,
        ?int $uid,
        ?array $newRecordRow,
        int $tsConfigPid,
        ?array $recordShownBefore = null
    ): ?string {
        $typeField = $this->tableAccessService->getTypeFieldName($table);
        // On translate, $currentRecord already carries the translation's language;
        // the original still decides which fields were shown before
        $recordShownBefore ??= $currentRecord;
        $languageField = $this->tableAccessService->getLanguageFieldName($table);

        if ($typeField && !str_contains($typeField, ':')) {
            $schemaType = (string)BackendUtility::getTCAtypeValue($table, [$typeField => $recordType]);
            if ($schemaType !== $recordType) {
                $recordType = $schemaType;
                $availableFields = $this->tableAccessService->getAvailableFields($table, $recordType, $tsConfigPid ?: null);
            }
        }
        $typeChanged = $action === 'update'
            && $currentRecord !== null
            && $typeField
            && array_key_exists($typeField, $data)
            && (string)$data[$typeField] !== (string)($currentRecord[$typeField] ?? '');

        // Fields that have to be filled (when shown)
        $requiredFields = [];
        foreach ($availableFields as $fieldName => $fieldConfig) {
            if ($fieldName === $typeField || $fieldName === $languageField || !empty($fieldConfig['mcp']['computed'])) {
                continue;
            }
            $config = is_array($fieldConfig['config'] ?? null) ? $fieldConfig['config'] : $fieldConfig;
            $requiredItems = $this->getRequiredItemCount($config);
            if ($requiredItems === 0
                || !empty($config['readOnly'])
                || in_array($config['type'] ?? '', ['slug', 'uuid', 'passthrough', 'none', 'user', 'flex'], true)
            ) {
                continue;
            }
            $requiredFields[$fieldName] = [$fieldConfig, $config, $requiredItems];
        }

        $isNew = $action === 'create';
        if ($isNew) {
            // Fill the defaults of unconditionally required fields first: display
            // conditions of other fields have to see the values that get stored.
            // Conditional fields get their default in the loop below, so a condition
            // on another conditional field's default still depends on field order.
            foreach ($requiredFields as $fieldName => [$fieldConfig, $config, $requiredItems]) {
                if (empty($fieldConfig['displayCond'])) {
                    $this->fillDefaultOfEmptyRequiredField($data, $fieldName, $config, $requiredItems, $newRecordRow);
                }
            }
        }

        // The record as it is after this write, for display conditions
        $recordAfter = array_merge($isNew ? ($newRecordRow ?? []) : ($currentRecord ?? []), $data);
        $displayConditionService = GeneralUtility::makeInstance(DisplayConditionService::class);

        $violations = [];
        foreach ($requiredFields as $fieldName => [$fieldConfig, $config, $requiredItems]) {
            // A field with a displayCond is only required while the form shows it
            $shownOnlyNow = false;
            if (!empty($fieldConfig['displayCond'])) {
                $shown = $displayConditionService->evaluate($table, $fieldConfig['displayCond'], $recordAfter, $isNew);
                if ($shown === false) {
                    continue;
                }
                if ($shown === null && !array_key_exists($fieldName, $data)) {
                    // Cannot tell whether it is shown: only check values the caller sends
                    continue;
                }
                $shownOnlyNow = $shown === true && !$isNew && $recordShownBefore !== null
                    && $displayConditionService->evaluate($table, $fieldConfig['displayCond'], $recordShownBefore, false) === false;
            }

            if ($isNew) {
                if ($this->fillDefaultOfEmptyRequiredField($data, $fieldName, $config, $requiredItems, $newRecordRow)) {
                    continue;
                }
                $itemCount = array_key_exists($fieldName, $data) ? $this->countFieldItems($config, $data[$fieldName]) : 0;
            } elseif (array_key_exists($fieldName, $data)) {
                $itemCount = $this->countFieldItems($config, $data[$fieldName]);
            } elseif (($typeChanged || $shownOnlyNow) && $uid !== null) {
                $itemCount = $this->countStoredFieldItems($table, $fieldName, $config, $currentRecord, $uid);
            } else {
                continue;
            }

            if ($itemCount >= $requiredItems) {
                continue;
            }

            $label = isset($fieldConfig['label']) ? TableAccessService::translateLabel((string)$fieldConfig['label']) : '';
            $description = $fieldName . ($label !== '' && $label !== $fieldName ? ' (' . $label . ')' : '');
            if ($this->isRelationField($config)) {
                $description .= sprintf(
                    ': needs at least %d item%s, got %d',
                    $requiredItems,
                    $requiredItems === 1 ? '' : 's',
                    $itemCount
                );
            }
            $violations[] = $description;
        }

        if ($violations === []) {
            return null;
        }

        return sprintf(
            'Required fields are missing or empty for %s: %s. '
            . 'Provide them with real content (ask the user if it is not known)%s. '
            . 'GetTableSchema marks these fields as [Required] or [Required when <condition>].',
            $recordType !== '' ? "record type '{$recordType}' of table '{$table}'" : "table '{$table}'",
            implode('; ', $violations),
            $typeField ? ' or choose another record type' : ''
        );
    }

    /**
     * Check the required fields of embedded inline children (and their own embedded
     * children) the way validateRequiredFields() checks a top-level record: a new child
     * like a create, an existing child ({"uid": N, ...}) like an update of the fields it
     * sends. Defaults filled for a new child are written back into $children, and so are
     * date/time values converted to their stored form. Nothing is written before this
     * passes: the children are processed after the parent is saved, without a transaction.
     *
     * @param array $children The child records as sent for the inline field
     * @param int $pid Page the children live on
     * @param array<string, mixed> $relationValues Values the relation itself writes into a new
     *        child (foreign_match_fields, foreign_table_field); they count as filled
     * @return string|null Error message naming the item, null if all children are valid
     */
    protected function validateEmbeddedChildren(string $childTable, array &$children, int $pid, array $relationValues = []): ?string
    {
        foreach ($children as $index => &$childData) {
            if (!is_array($childData)) {
                continue;
            }

            $childUid = (isset($childData['uid']) && is_numeric($childData['uid']) && (int)$childData['uid'] > 0)
                ? (int)$childData['uid']
                : null;
            // Name the item the way the caller sent it: its array index and live uid.
            $item = sprintf('item at index %d (%s)', $index, $childUid !== null ? "uid {$childUid}" : 'new record');

            $dateTimeError = $this->convertDateTimeFields($childTable, $childData);
            if ($dateTimeError !== null) {
                return "{$item}: {$dateTimeError}";
            }

            $fields = $childData;
            unset($fields['uid']);
            // A new child gets the relation's own values on insert, overriding what was sent.
            if ($childUid === null) {
                $fields = array_replace($fields, $relationValues);
            }

            $currentRecord = null;
            $newRecordRow = null;
            if ($childUid !== null) {
                // The version the write goes to; ownership is checked when the children are processed.
                $currentRecord = BackendUtility::getRecord($childTable, $childUid);
                if ($currentRecord === null) {
                    continue;
                }
                BackendUtility::workspaceOL($childTable, $currentRecord);
                if (!is_array($currentRecord)) {
                    continue;
                }
            } else {
                $newRecordRow = GeneralUtility::makeInstance(NewRecordInitializer::class)->initialize($childTable, $pid, $fields);
            }

            $recordType = $this->resolveRecordType($childTable, $fields, $currentRecord, $newRecordRow);
            $availableFields = $this->tableAccessService->getAvailableFields($childTable, $recordType, $pid ?: null);
            $action = $childUid === null ? 'create' : 'update';

            $error = $this->validateRequiredFields(
                $childTable,
                $fields,
                $action,
                $availableFields,
                $recordType,
                $currentRecord,
                $childUid,
                $newRecordRow,
                $pid
            );
            if ($error !== null) {
                return "{$item}: {$error}";
            }

            // The writer adds the relation's values itself; hand back only what was sent.
            if ($childUid === null) {
                $fields = array_diff_key($fields, $relationValues);
            }

            // Children of the child, e.g. the items of a Collection inside a Collection.
            foreach ($fields as $nestedField => &$nestedValue) {
                $nestedConfig = $this->tableAccessService->getFieldConfig($childTable, (string)$nestedField)['config'] ?? [];
                $nestedTable = (string)($nestedConfig['foreign_table'] ?? '');
                if (!in_array($nestedConfig['type'] ?? '', ['inline', 'file'], true)
                    || !is_array($nestedValue)
                    || !$this->tableAccessService->isEmbeddedChildTable($nestedTable)
                ) {
                    continue;
                }
                // Nested children only get foreign_match_fields (see resolveNestedEmbeddedRelations()).
                $nestedMatchFields = is_array($nestedConfig['foreign_match_fields'] ?? null) ? $nestedConfig['foreign_match_fields'] : [];
                $nestedError = $this->validateEmbeddedChildren($nestedTable, $nestedValue, $pid, $nestedMatchFields);
                if ($nestedError !== null) {
                    return "{$item}, field '{$nestedField}', {$nestedError}";
                }
            }
            unset($nestedValue);

            if ($childUid === null) {
                // Keep the defaults filled for the new child, so the stored record is the one checked.
                $childData = $fields;
            } else {
                $childData = ['uid' => $childData['uid']] + $fields;
            }
        }
        unset($childData);

        return null;
    }

    /**
     * Convert the date/time values of a record to the value DataHandler stores as is
     * (timestamp, seconds since midnight or native local DB string). An ISO string
     * would be shifted by the server's UTC offset in TYPO3 13 (see DateTimeFieldService).
     *
     * @param array<string, mixed> $fields Record data, converted in place
     * @param list<string>|null $fieldNames Only these fields; null for all
     * @return string|null Error message for the first value that is no date, null if all are valid
     */
    protected function convertDateTimeFields(string $table, array &$fields, ?array $fieldNames = null): ?string
    {
        $dateTimeService = GeneralUtility::makeInstance(DateTimeFieldService::class);
        foreach ($fieldNames ?? array_keys($fields) as $fieldName) {
            $settings = $dateTimeService->getSettingsFromConfig(
                $this->tableAccessService->getFieldConfig($table, (string)$fieldName)['config'] ?? []
            );
            if ($settings === null || !array_key_exists($fieldName, $fields)) {
                continue;
            }
            try {
                $fields[$fieldName] = $dateTimeService->convertForStorage($fields[$fieldName], $settings);
            } catch (\InvalidArgumentException $e) {
                return "Field '{$fieldName}' expects " . $e->getMessage() . ', got ' . json_encode($fields[$fieldName]);
            }
        }

        return null;
    }

    /**
     * On create: give a required field the data leaves empty the value of the new
     * record row or the TCA default.
     *
     * @return bool Whether the field is filled now
     */
    protected function fillDefaultOfEmptyRequiredField(array &$data, string $fieldName, array $config, int $requiredItems, ?array $newRecordRow): bool
    {
        $itemCount = array_key_exists($fieldName, $data) ? $this->countFieldItems($config, $data[$fieldName]) : 0;
        if ($itemCount >= $requiredItems) {
            return true;
        }
        $default = $this->getDefaultValueForNewRecord($fieldName, $config, $newRecordRow);
        if ($default !== null && $this->countFieldItems($config, $default) >= $requiredItems) {
            $data[$fieldName] = $default;
            return true;
        }
        return false;
    }

    protected function getRequiredItemCount(array $config): int
    {
        $required = !empty($config['required'])
            || in_array('required', GeneralUtility::trimExplode(',', (string)($config['eval'] ?? ''), true), true);

        return max($required ? 1 : 0, (int)($config['minitems'] ?? 0));
    }

    protected function isRelationField(array $config): bool
    {
        return in_array($config['type'] ?? '', ['inline', 'file', 'group', 'select', 'category', 'folder'], true);
    }

    /**
     * Number of items a value holds: distinct non-empty items for relation fields,
     * 1 or 0 for everything else.
     */
    protected function countFieldItems(array $config, mixed $value): int
    {
        if ($value === null || $value === false || $value === [] || $value === '') {
            return 0;
        }

        // 0 is "no date" in a non-nullable date/time column, but a value (e.g. midnight
        // of a time field) in a nullable one, where NULL is "no date"
        $dateTimeService = GeneralUtility::makeInstance(DateTimeFieldService::class);
        $dateTimeSettings = $dateTimeService->getSettingsFromConfig($config);
        if ($dateTimeSettings !== null && is_scalar($value)) {
            return $dateTimeService->isEmptyValue($value, $dateTimeSettings) ? 0 : 1;
        }

        if ($this->isRelationField($config)) {
            $items = is_array($value) ? $value : GeneralUtility::trimExplode(',', (string)$value, true);
            $zeroIsEmpty = ($config['type'] ?? '') !== 'select' || !empty($config['foreign_table']);
            $items = array_filter(
                $items,
                static fn($item) => $item !== null && $item !== '' && $item !== [] && !($zeroIsEmpty && ($item === 0 || $item === '0'))
            );
            // The same record listed twice is one item, also as {"uid": N} object (the
            // write maps both to one child). New inline children (no uid) are all distinct.
            $seenChildUids = [];
            $items = array_filter($items, static function ($item) use (&$seenChildUids): bool {
                if (is_array($item) && is_numeric($item['uid'] ?? null) && (int)$item['uid'] > 0) {
                    if (isset($seenChildUids[(int)$item['uid']])) {
                        return false;
                    }
                    $seenChildUids[(int)$item['uid']] = true;
                }
                return true;
            });
            $references = array_filter($items, 'is_scalar');
            return count(array_unique(array_map('strval', $references))) + count($items) - count($references);
        }

        if (is_string($value)) {
            $text = $value;
            if (!empty($config['enableRichtext'])) {
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $text = trim(str_replace("\u{00A0}", ' ', $text));
            return $text !== '' ? 1 : 0;
        }

        // 0 is a valid number
        if (($config['type'] ?? '') === 'number' && is_numeric($value)) {
            return 1;
        }

        return empty($value) ? 0 : 1;
    }

    /**
     * Number of items the stored record has in a field, read from the version the
     * write goes to: a record with a workspace version keeps its own MM relations,
     * which point to the workspace version's uid, not to the live uid.
     *
     * @param array $currentRecord Stored record with workspace overlay applied
     */
    protected function countStoredFieldItems(string $table, string $fieldName, array $config, array $currentRecord, int $uid): int
    {
        $type = $config['type'] ?? '';
        $storedValue = $currentRecord[$fieldName] ?? null;

        $usesRelationHandler = in_array($type, ['inline', 'file'], true)
            || (in_array($type, ['group', 'select', 'category'], true) && !empty($config['MM']));
        if (!$usesRelationHandler) {
            return $this->countFieldItems($config, $storedValue);
        }

        // workspaceOL() keeps the live uid in "uid" and puts the version's uid into
        // "_ORIG_uid". RelationHandler::initializeForField() takes the version's uid
        // for MM relations and the live uid (t3ver_oid) for foreign_field relations.
        $versionUid = (int)($currentRecord['_ORIG_uid'] ?? 0);
        $baseRecord = $versionUid > 0
            ? ['uid' => $versionUid, 't3ver_oid' => $uid]
            : ['uid' => $uid, 't3ver_oid' => 0];

        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->setWorkspaceId((int)($GLOBALS['BE_USER']->workspace ?? 0));
        $relationHandler->initializeForField($table, $config, $baseRecord, is_scalar($storedValue) ? (string)$storedValue : null);
        $relationHandler->processDeletePlaceholder();

        $distinctItems = [];
        foreach ($relationHandler->itemArray as $item) {
            $distinctItems[$item['table'] . ':' . $item['id']] = true;
        }

        return count($distinctItems);
    }

    /**
     * Value a required field of a new record gets when the data leaves it empty: the
     * value the backend form initializes the record with, else the TCA default of
     * the record type. Relations (inline, file) are never filled.
     *
     * @param array|null $newRecordRow Row of a new record as the backend form initializes it
     */
    protected function getDefaultValueForNewRecord(string $fieldName, array $config, ?array $newRecordRow): mixed
    {
        if (in_array($config['type'] ?? '', ['inline', 'file'], true)) {
            return null;
        }
        $value = $this->normalizeDateTimeDefault($config, $newRecordRow[$fieldName] ?? null);
        if (is_scalar($value) && $this->countFieldItems($config, $value) > 0) {
            return $value;
        }
        $default = $this->normalizeDateTimeDefault($config, $config['default'] ?? null);

        return is_scalar($default) ? $default : null;
    }

    /**
     * The row of a new record carries the caller's own values as sent (e.g. "00:00"),
     * not converted like $data. Convert a date/time value to its stored form, so a
     * value that is empty when stored (midnight in a non-nullable time field) does not
     * count as filled, and DataHandler never gets an unconverted string.
     */
    protected function normalizeDateTimeDefault(array $config, mixed $value): mixed
    {
        $dateTimeService = GeneralUtility::makeInstance(DateTimeFieldService::class);
        $settings = $dateTimeService->getSettingsFromConfig($config);
        if ($settings === null || !is_scalar($value)) {
            return $value;
        }
        try {
            return $dateTimeService->convertForStorage($value, $settings);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
    
    
    /**
     * Extract inline relations from data array
     */
    protected function extractInlineRelations(string $table, array &$data): array
    {
        $inlineRelations = [];
        
        if (!isset($GLOBALS['TCA'][$table]['columns'])) {
            return $inlineRelations;
        }
        
        foreach ($data as $fieldName => $value) {
            $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
            $fieldType = $fieldConfig['config']['type'] ?? '';
            if ($fieldConfig && ($fieldType === 'inline' || $fieldType === 'file')) {
                $inlineRelations[$fieldName] = [
                    'config' => $fieldConfig['config'],
                    'value' => $value
                ];
                // Remove from data array as we'll process it separately
                unset($data[$fieldName]);
            }
        }

        return $inlineRelations;
    }

    /**
     * The current inline parents of the independent children a write lists in its inline
     * fields (e.g. content_elements: [300] on another news). The write points those children
     * at the written record, so their current parents lose them.
     *
     * @return list<array{table: string, uid: int}>
     */
    protected function findParentsOfClaimedChildren(array $inlineRelations): array
    {
        $parents = [];
        foreach ($inlineRelations as $relationData) {
            $foreignTable = (string)($relationData['config']['foreign_table'] ?? '');
            if ($foreignTable === ''
                || empty($relationData['config']['foreign_field'])
                || $this->tableAccessService->isEmbeddedChildTable($foreignTable)
                || !is_array($relationData['value'])
            ) {
                continue;
            }
            foreach ($relationData['value'] as $childUid) {
                if (is_numeric($childUid) && (int)$childUid > 0) {
                    array_push($parents, ...$this->inlineParentService->findParents($foreignTable, (int)$childUid));
                }
            }
        }
        return $parents;
    }

    /**
     * The page whose TSconfig the required-field check of embedded children has to
     * use: the one the children are stored on (resolveInlineChildPid()), because
     * TCAdefaults and TCEFORM of that page are what the backend form applies to them.
     *
     * Only an existing page stores its children somewhere else than its own pid. A
     * page being created has no uid and no stored TSconfig yet; the backend form
     * resolves the configuration of a new page at its parent page as well. Any other record shares its pid
     * with its children, and $effectivePid already is the pid after a move.
     */
    protected function resolveInlineChildValidationPid(string $table, string $action, ?int $uid, int $effectivePid): int
    {
        if ($table !== 'pages' || $action === 'create' || $uid === null) {
            return $effectivePid;
        }

        return $this->resolveInlineChildPid($table, $uid);
    }

    /**
     * The pid new inline children of a record are stored on, as the backend form
     * does it (TcaInline::addInlineFirstPid()): children of a page live on that
     * page itself, children of any other record share the record's pid. If that
     * page is a translation, the default-language page is used instead. Children
     * always reference the live page uid, never a workspace version.
     *
     * The record's pid is read with its workspace overlay: a record moved in the
     * workspace has its new page in the move pointer, while the live row still
     * names the page it was moved away from. Children stored there would vanish
     * with that page.
     */
    protected function resolveInlineChildPid(string $parentTable, int $parentUid): int
    {
        if ($parentTable === 'pages') {
            $childPid = (int)(BackendUtility::getLiveVersionIdOfRecord('pages', $parentUid) ?? $parentUid);
        } else {
            $parentRecord = BackendUtility::getRecordWSOL($parentTable, $parentUid, 'pid');
            if (!is_array($parentRecord)) {
                throw new \RuntimeException(sprintf('Inline parent %s:%d not found', $parentTable, $parentUid), 1795100001);
            }
            $childPid = (int)$parentRecord['pid'];
        }

        $transOrigPointerField = (string)($GLOBALS['TCA']['pages']['ctrl']['transOrigPointerField'] ?? '');
        if ($transOrigPointerField === '') {
            return $childPid;
        }
        $page = BackendUtility::getRecord('pages', $childPid, $transOrigPointerField);
        $defaultLanguagePageUid = (int)($page[$transOrigPointerField] ?? 0);

        return $defaultLanguagePageUid > 0 ? $defaultLanguagePageUid : $childPid;
    }

    /**
     * Process inline relations for DataHandler.
     *
     * @return array<string, array{foreignTable: string, foreignField: string, order: array<int, int|string>}>
     *         Per-field ordering info for embedded relations only, keyed by field name.
     *         Each `order` entry is an existing child's live uid (int) or a new child's
     *         "NEW..." datamap key (string). Passed to finalizeEmbeddedInlineRelations()
     *         once the child DataHandler run has resolved real uids for new children.
     */
    protected function processInlineRelations(
        array &$dataMap,
        string $parentTable,
        $parentUid,
        int $pid,
        array $inlineRelations,
        ?int $liveUid = null
    ): array {
        // One write, one collection: an earlier write that bailed out before its links were
        // flushed must not leak entries into this one.
        $this->pendingNestedForeignFields = [];
        $embeddedRelations = [];

        foreach ($inlineRelations as $fieldName => $relationData) {
            $config = $relationData['config'];
            $value = $relationData['value'];
            $foreignTable = $config['foreign_table'] ?? '';
            $foreignField = $config['foreign_field'] ?? '';

            if (empty($foreignTable) || empty($foreignField)) {
                continue;
            }

            // Check if foreign table is treated as embedded inline child
            $isHiddenTable = $this->tableAccessService->isEmbeddedChildTable($foreignTable);

            if ($isHiddenTable) {
                // Process embedded inline relations (e.g., tx_news_domain_model_link)
                $order = $this->processEmbeddedInlineRelations($dataMap, $foreignTable, $foreignField, $parentUid, $pid, $value, $config, $liveUid, $parentTable);
                $embeddedRelations[$fieldName] = [
                    'foreignTable' => $foreignTable,
                    'foreignField' => $foreignField,
                    'ownershipFields' => $this->getInlineOwnershipFields($config, $parentTable),
                    'order' => $order,
                ];
            } else {
                // Process independent inline relations (e.g., tt_content)
                $this->processIndependentInlineRelations($foreignTable, $foreignField, $parentUid, $value, $liveUid);
            }
        }

        return $embeddedRelations;
    }
    
    /**
     * Columns a child row needs besides the foreign field so TYPO3 resolves it back
     * to its parent: foreign_table_field (the parent table) and foreign_match_fields.
     *
     * @return array<string, mixed> column => value
     */
    protected function getInlineOwnershipFields(array $config, string $parentTable): array
    {
        $fields = [];

        if (is_array($config['foreign_match_fields'] ?? null)) {
            $fields = $config['foreign_match_fields'];
        }

        if (!empty($config['foreign_table_field']) && $parentTable !== '') {
            $fields[$config['foreign_table_field']] = $parentTable;
        }

        return $fields;
    }

    /**
     * Process embedded inline relations (hideTable=true)
     */
    protected function processEmbeddedInlineRelations(
        array &$dataMap,
        string $foreignTable,
        string $foreignField,
        $parentUid,
        int $pid,
        array $records,
        array $config,
        ?int $liveUid = null,
        string $parentTable = ''
    ): array {
        $foreignMatchFields = $config['foreign_match_fields'] ?? [];
        // Content Blocks "Collection" fields with shareAcrossTables use this TCA key
        // (not foreign_match_fields) to record which table a shared child table
        // row belongs to — e.g. sys_file_reference uses foreign_match_fields for
        // its tablenames column, this uses a dedicated key instead.
        $foreignTableField = $config['foreign_table_field'] ?? null;

        // Existing children of this parent (live uids). Empty for the create path.
        $existingChildUids = $liveUid !== null
            ? $this->fetchEmbeddedRelationChildUids($foreignTable, $foreignField, $liveUid, $foreignMatchFields, $foreignTableField, $parentTable)
            : [];

        // Reject any uid that does not currently belong to this parent. Otherwise a caller
        // could "steal" a child by sending another parent's child uid — combined with the
        // orphan-deletion below this would silently delete this parent's real children and
        // mutate an unrelated record.
        foreach ($records as $index => $recordData) {
            if (!is_array($recordData) || !isset($recordData['uid'])) {
                continue;
            }
            if (!is_numeric($recordData['uid']) || (int)$recordData['uid'] <= 0) {
                continue;
            }
            $childUid = (int)$recordData['uid'];
            if (!in_array($childUid, $existingChildUids, true)) {
                throw new ValidationException([
                    sprintf(
                        'Inline relation %s.%s at index %d references uid %d which does not belong to the current parent record. Embedded relations cannot be moved between parents.',
                        $foreignTable,
                        $foreignField,
                        $index,
                        $childUid
                    )
                ]);
            }
        }

        if ($liveUid !== null) {
            $this->deleteOrphanedEmbeddedRelations($foreignTable, $existingChildUids, $records);
        }

        // Array order drives display order (see the tool description). DataHandler manages
        // a child table's own sortby field automatically though: on create it overwrites
        // whatever value is written below with its own "insert at top" number, and on
        // update it silently drops a value for a field that (e.g. for Content Blocks
        // generated tables) isn't exposed as an editable TCA column at all. $order is
        // therefore handed back to the caller, which enforces array order afterwards via
        // finalizeEmbeddedInlineRelations() once real uids for new children are known.
        // Existing children are recorded by their (int) uid, new ones by their (string)
        // "NEW..." datamap key — the two are always distinguishable by type.
        $order = [];

        foreach ($records as $index => $recordData) {
            if (!is_array($recordData)) {
                continue;
            }

            // Existing record carries a numeric uid → update in place instead of inserting a new row.
            // Without this, payloads like image: [{uid: 42, alternative: "..."}] silently created a
            // broken sys_file_reference with uid_local=0 instead of patching the existing one.
            $existingUid = (isset($recordData['uid']) && is_numeric($recordData['uid']) && (int)$recordData['uid'] > 0)
                ? (int)$recordData['uid']
                : null;
            unset($recordData['uid']);

            // Don't set the foreign field here - it will be handled by RelationHandler
            // Remove it if it was accidentally included
            unset($recordData[$foreignField]);

            // Run the same field-level conversions we apply to top-level records
            // (notably JSON-encoding imageManipulation values) so embedded children
            // like sys_file_reference.crop survive the round trip.
            $recordData = $this->convertDataForStorage($foreignTable, $recordData, $existingUid);

            if ($existingUid === null) {
                // New record: pid + foreign_match_fields are required for proper insertion
                $recordData['pid'] = $pid;

                // Set foreign_match_fields (e.g., tablenames/fieldname for sys_file_reference)
                if (!empty($config['foreign_match_fields'])) {
                    foreach ($config['foreign_match_fields'] as $matchField => $matchValue) {
                        $recordData[$matchField] = $matchValue;
                    }
                }

                // Set foreign_table_field (e.g., "tablenames" for a Content Blocks
                // Collection with shareAcrossTables) to the parent's own table name.
                // Without this the row is written but TYPO3 can never find it again —
                // it renders as an empty relation in both the backend and frontend.
                if (!empty($foreignTableField) && $parentTable !== '') {
                    $recordData[$foreignTableField] = $parentTable;
                }

                $key = 'NEW' . uniqid() . '_' . $index;
                $order[] = $key;
            } else {
                // Update path: target the workspace version so DataHandler patches the existing
                // reference instead of touching the live record outside the workspace overlay.
                $key = $this->resolveToWorkspaceUid($foreignTable, $existingUid);
                $order[] = $existingUid;
            }

            // Best-effort sort hint: effective for tables like sys_file_reference, where
            // sorting_foreign is a plain TCA column DataHandler leaves alone, but a no-op
            // where the table auto-manages this field. finalizeEmbeddedInlineRelations()
            // is what actually guarantees array order in the general case.
            if (isset($config['foreign_sortby'])) {
                $recordData[$config['foreign_sortby']] = ($index + 1) * 256;
            }

            if ($existingUid !== null && empty($recordData)) {
                // Caller only sent a uid with no field changes and the table has no
                // foreign_sortby — nothing to patch.
                continue;
            }

            // Relations that sit on the child itself (e.g. a file inside a Collection item)
            // have to be resolved here - extractInlineRelations() only ever sees the top level.
            $this->resolveNestedEmbeddedRelations($dataMap, $foreignTable, $key, $recordData, $pid);

            // Add to data map
            if (!isset($dataMap[$foreignTable])) {
                $dataMap[$foreignTable] = [];
            }
            $dataMap[$foreignTable][$key] = $recordData;
        }

        return $order;
    }

    /**
     * Enforce the caller's array order among embedded children after the child
     * DataHandler run, and point newly created children back at their parent.
     *
     * DataHandler manages a child table's own sortby field automatically: on create it
     * overwrites any value passed in with its own "insert at top" number (producing
     * reverse order when several children are created in one call), and on update it
     * silently drops a value for a field that isn't an editable TCA column. Array order
     * is therefore enforced the same way the TYPO3 backend itself reorders records: a
     * chain of DataHandler "move after" commands.
     *
     * @param array $embeddedRelations fieldName => ['foreignTable', 'foreignField', 'ownershipFields', 'order'],
     *              as returned by processInlineRelations()
     * @return CallToolResult|null an error result if TYPO3 rejected a reorder, null on success
     */
    protected function finalizeEmbeddedInlineRelations(
        array $embeddedRelations,
        DataHandler $childDataHandler,
        int $parentLiveUid
    ): ?CallToolResult {
        foreach ($embeddedRelations as $relation) {
            $foreignTable = $relation['foreignTable'];
            $foreignField = $relation['foreignField'];

            // Resolve every item to its final, real uid, in the caller's array order.
            // An existing child is already its (int) live uid; a new one is its (string)
            // "NEW..." datamap key, resolved to a real uid via substNEWwithIDs.
            $orderedUids = [];
            $newUids = [];
            foreach ($relation['order'] as $item) {
                if (is_int($item)) {
                    $orderedUids[] = $item;
                    continue;
                }
                $realUid = $childDataHandler->substNEWwithIDs[$item] ?? null;
                if ($realUid === null) {
                    continue;
                }
                $realUid = (int)$realUid;
                $orderedUids[] = $realUid;
                $newUids[] = $realUid;
            }

            // Point newly created children back at their parent. RelationHandler's
            // writeForeignField is for MM relations, not direct foreign fields.
            // foreign_table_field and foreign_match_fields go along: DataHandler drops
            // them from the child datamap when the child table has no TCA column for
            // them, and TYPO3 can't find the child again without them.
            if (!empty($newUids)) {
                $connection = GeneralUtility::makeInstance(ConnectionPool::class)
                    ->getConnectionForTable($foreignTable);

                foreach ($newUids as $childUid) {
                    $connection->update(
                        $foreignTable,
                        [$foreignField => $parentLiveUid] + ($relation['ownershipFields'] ?? []),
                        ['uid' => $childUid]
                    );
                }
            }

            // A table without its own sortby field has no order for DataHandler to
            // move — issuing the command anyway would only produce the "table does
            // not support sorting" log entry DataHandler always emits for that case
            // (see DataHandler::moveRecord()), which is not a real failure.
            if ($this->tableAccessService->getSortingFieldName($foreignTable) === null) {
                continue;
            }

            // Chain each child after its predecessor so the final order matches the array.
            if (count($orderedUids) > 1) {
                $cmdMap = [];
                for ($i = 1, $total = count($orderedUids); $i < $total; $i++) {
                    $cmdMap[$foreignTable][$orderedUids[$i]]['move'] = -$orderedUids[$i - 1];
                }

                $reorderDataHandler = GeneralUtility::makeInstance(DataHandler::class);
                $reorderDataHandler->BE_USER = $GLOBALS['BE_USER'];
                $reorderDataHandler->start([], $cmdMap);
                $reorderDataHandler->process_cmdmap();

                if (!empty($reorderDataHandler->errorLog)) {
                    return $this->createErrorResult(
                        'Error reordering embedded relation ' . $foreignTable . ': ' .
                        implode(', ', $reorderDataHandler->errorLog)
                    );
                }
            }
        }

        return null;
    }

    /**
     * DataHandler counts the children of an inline or file field and indexes the relation while
     * it writes the parent. Children linked to their parent after that run bypass both, so the
     * counter column and sys_refindex are synced here. Without the sys_refindex rows the workspace
     * dependency resolver does not see the children, and publishing the parent leaves them behind.
     *
     * @param int $uid live uid, or the uid of a record created in the workspace
     * @param array<string, int> $childCounts fieldName => number of children
     */
    protected function syncInlineParentBookkeeping(string $table, int $uid, array $childCounts): void
    {
        $workspace = (int)($GLOBALS['BE_USER']->workspace ?? 0);
        if ($workspace > 0) {
            $version = BackendUtility::getWorkspaceVersionOfRecord($workspace, $table, $uid, 'uid');
            if (is_array($version)) {
                $uid = (int)$version['uid'];
            } elseif ((int)(BackendUtility::getRecord($table, $uid, 't3ver_wsid')['t3ver_wsid'] ?? 0) !== $workspace) {
                // A live row without a workspace version: never write live data.
                return;
            }
        }

        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable($table)
            ->update($table, $childCounts, ['uid' => $uid]);

        // No public per-record API exists; this is what the referenceindex:update command uses.
        GeneralUtility::makeInstance(ReferenceIndex::class)
            ->updateRefIndexTable($table, $uid, false, $workspace);
    }

    /**
     * Resolve inline and file relations that sit on an embedded child record.
     *
     * extractInlineRelations() only inspects the top level of the written record, so a file
     * field inside a Collection item was previously handed to DataHandler as an array and
     * ended up as the literal string "Array" - the reference was silently never created.
     *
     * The grandchildren go into the same datamap under NEW keys and the child field holds
     * those keys, so DataHandler creates them in the same run. It does not set the foreign
     * field of a child of a child though, so that pointer is written right afterwards -
     * writePendingNestedForeignFields() does for this level what the caller already does
     * for the top one.
     *
     * Nesting follows the payload, so a Collection inside a Collection resolves the same way.
     */
    protected function resolveNestedEmbeddedRelations(
        array &$dataMap,
        string $table,
        int|string $recordKey,
        array &$recordData,
        int $pid
    ): void {
        // Removes the relation fields from $recordData, so anything left untouched below
        // stays a plain scalar for DataHandler.
        $nestedRelations = $this->extractInlineRelations($table, $recordData);

        foreach ($nestedRelations as $fieldName => $relationData) {
            $config = $relationData['config'];
            $value = $relationData['value'];
            $foreignTable = $config['foreign_table'] ?? '';

            // Anything but a list of records is none of our business - hand it back
            // untouched so DataHandler sees exactly what the caller sent.
            if ($foreignTable === '' || !is_array($value)) {
                $recordData[$fieldName] = $value;
                continue;
            }

            if (!$this->tableAccessService->isEmbeddedChildTable($foreignTable)) {
                // Independent records cannot be created implicitly at this depth - they need
                // their own write so the caller gets their uids back.
                throw new ValidationException([
                    sprintf(
                        'Field "%s" of the embedded table "%s" relates to the independent table "%s". '
                        . 'Nested relations to independent tables are not supported: create those records '
                        . 'first and reference them by uid.',
                        $fieldName,
                        $table,
                        $foreignTable
                    )
                ]);
            }

            // Children of a record that does not exist yet cannot be claimed by uid.
            $existingChildUids = [];
            if (is_numeric($recordKey) && !empty($config['foreign_field'])) {
                $existingChildUids = $this->fetchEmbeddedRelationChildUids(
                    $foreignTable,
                    $config['foreign_field'],
                    $this->getLiveUid($table, (int)$recordKey),
                    $config['foreign_match_fields'] ?? []
                );
            }

            // Everything is checked before the first write below, so a bad entry late in the
            // list cannot leave the record with its previous entries already deleted.
            foreach (array_values($value) as $index => $childData) {
                if (!is_array($childData)) {
                    // Silently skipping would drop the entry and, on update, delete the
                    // reference that is already there.
                    throw new ValidationException([
                        sprintf(
                            'Entry %d of field "%s" must be an object with the fields of "%s", "%s" given.',
                            $index,
                            $fieldName,
                            $foreignTable,
                            get_debug_type($childData)
                        )
                    ]);
                }

                if (!isset($childData['uid']) || !is_numeric($childData['uid'])) {
                    continue;
                }

                // Same guard the top level applies: without it a caller could patch a record
                // belonging to someone else, and the cleanup below would delete the real one.
                if (!in_array((int)$childData['uid'], $existingChildUids, true)) {
                    throw new ValidationException([
                        sprintf(
                            'Entry %d of field "%s" references uid %d of "%s", which does not belong to '
                            . 'this record. Omit the uid to add a new entry.',
                            $index,
                            $fieldName,
                            (int)$childData['uid'],
                            $foreignTable
                        )
                    ]);
                }
            }

            // Updating replaces the whole list, so whatever was there before and is not sent
            // again has to go - otherwise a replaced file leaves its old reference behind.
            if ($existingChildUids !== []) {
                $this->deleteOrphanedEmbeddedRelations($foreignTable, $existingChildUids, $value);
            }

            $keys = [];
            foreach (array_values($value) as $index => $childData) {
                $existingUid = (isset($childData['uid']) && is_numeric($childData['uid']) && (int)$childData['uid'] > 0)
                    ? (int)$childData['uid']
                    : null;
                unset($childData['uid']);

                // Stripped here and written after the run - a value sent by the caller
                // would point wherever they like.
                if (!empty($config['foreign_field'])) {
                    unset($childData[$config['foreign_field']]);
                }

                $childData = $this->convertDataForStorage($foreignTable, $childData);

                if ($existingUid === null) {
                    $childData['pid'] = $pid;

                    // e.g. tablenames/fieldname for sys_file_reference
                    foreach (($config['foreign_match_fields'] ?? []) as $matchField => $matchValue) {
                        $childData[$matchField] = $matchValue;
                    }

                    $key = 'NEW' . uniqid() . '_' . $index;
                } else {
                    $key = $this->resolveToWorkspaceUid($foreignTable, $existingUid);
                }

                if (isset($config['foreign_sortby'])) {
                    $childData[$config['foreign_sortby']] = ($index + 1) * 256;
                }

                $this->resolveNestedEmbeddedRelations($dataMap, $foreignTable, $key, $childData, $pid);

                if (!isset($dataMap[$foreignTable])) {
                    $dataMap[$foreignTable] = [];
                }
                $dataMap[$foreignTable][$key] = $childData;
                $keys[] = $key;

                // DataHandler leaves the foreign field of a nested child at 0 here, the same
                // way it does for the top level - both are written directly after the run.
                if (!empty($config['foreign_field'])) {
                    $this->pendingNestedForeignFields[] = [
                        'table' => $foreignTable,
                        'key' => $key,
                        'foreignField' => $config['foreign_field'],
                        'parentTable' => $table,
                        'parentKey' => $recordKey,
                        'parentField' => $fieldName,
                    ];
                }
            }

            // DataHandler expects a comma separated list of keys here, never an array.
            $recordData[$fieldName] = implode(',', $keys);
        }
    }
    
    /**
     * Process independent inline relations (UIDs only)
     */
    protected function processIndependentInlineRelations(
        string $foreignTable,
        string $foreignField,
        $parentUid,
        array $uids,
        ?int $liveUid = null
    ): void {
        // For updates, we need to handle existing relations
        if ($liveUid !== null) {
            // First, clear existing relations
            $this->clearExistingInlineRelations($foreignTable, $foreignField, $liveUid);
        }
        
        // Update foreign field on specified records
        if (!empty($uids)) {
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->BE_USER = $GLOBALS['BE_USER'];
            
            $updateMap = [];
            foreach ($uids as $uid) {
                if (is_numeric($uid) && $uid > 0) {
                    $updateMap[$foreignTable][$uid] = [
                        $foreignField => $liveUid ?? $parentUid
                    ];
                }
            }
            
            if (!empty($updateMap)) {
                $dataHandler->start($updateMap, []);
                $dataHandler->process_datamap();
            }
        }
    }
    
    /**
     * Clear existing inline relations
     */
    protected function clearExistingInlineRelations(string $foreignTable, string $foreignField, int $parentUid): void
    {
        // Get all records that currently have this parent
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($foreignTable);
        
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $GLOBALS['BE_USER']->workspace ?? 0));
        
        $existingRecords = $queryBuilder
            ->select('uid')
            ->from($foreignTable)
            ->where(
                $queryBuilder->expr()->eq($foreignField, $queryBuilder->createNamedParameter($parentUid, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchAllAssociative();
        
        if (!empty($existingRecords)) {
            // Use DataHandler to clear relations to respect workspaces
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->BE_USER = $GLOBALS['BE_USER'];
            
            $updateMap = [];
            foreach ($existingRecords as $record) {
                $updateMap[$foreignTable][$record['uid']] = [
                    $foreignField => 0
                ];
            }
            
            if (!empty($updateMap)) {
                $dataHandler->start($updateMap, []);
                $dataHandler->process_datamap();
            }
        }
    }
    
    /**
     * Fetch the live uids of embedded children currently attached to a parent.
     *
     * Workspace overlays are folded onto their live uid (t3ver_oid) so the result
     * matches the uids visible to the MCP client.
     *
     * @return int[]
     */
    protected function fetchEmbeddedRelationChildUids(
        string $foreignTable,
        string $foreignField,
        int $parentUid,
        array $foreignMatchFields = [],
        ?string $foreignTableField = null,
        string $parentTable = ''
    ): array {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($foreignTable);

        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $GLOBALS['BE_USER']->workspace ?? 0));

        $queryBuilder
            ->select('uid', 't3ver_oid')
            ->from($foreignTable)
            ->where(
                $queryBuilder->expr()->eq($foreignField, $queryBuilder->createNamedParameter($parentUid, ParameterType::INTEGER))
            );

        // Scope to specific field when foreign_match_fields are present (e.g., sys_file_reference)
        foreach ($foreignMatchFields as $matchField => $matchValue) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq($matchField, $queryBuilder->createNamedParameter($matchValue))
            );
        }

        // Scope to the owning parent table when the child table is shared across
        // multiple parent tables (foreign_table_field, e.g. Content Blocks
        // shareAcrossTables). Without this, two unrelated parents on different
        // tables that happen to reuse the same uid could see each other's children.
        if (!empty($foreignTableField) && $parentTable !== '') {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq($foreignTableField, $queryBuilder->createNamedParameter($parentTable))
            );
        }

        $rows = $queryBuilder->executeQuery()->fetchAllAssociative();

        $liveUids = [];
        foreach ($rows as $row) {
            $liveUids[] = (int)($row['t3ver_oid'] ?: $row['uid']);
        }
        return array_values(array_unique($liveUids));
    }

    /**
     * Delete embedded children that the caller dropped from the new record list.
     *
     * @param int[] $existingChildUids live uids previously attached to the parent
     * @param array $newRecords records as supplied by the caller
     */
    protected function deleteOrphanedEmbeddedRelations(
        string $foreignTable,
        array $existingChildUids,
        array $newRecords
    ): void {
        if (empty($existingChildUids)) {
            return;
        }

        $keepUids = [];
        foreach ($newRecords as $record) {
            if (is_array($record) && isset($record['uid']) && is_numeric($record['uid'])) {
                $keepUids[] = (int)$record['uid'];
            }
        }

        $deleteUids = array_values(array_diff($existingChildUids, $keepUids));
        if (empty($deleteUids)) {
            return;
        }

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->BE_USER = $GLOBALS['BE_USER'];

        $cmdMap = [];
        foreach ($deleteUids as $deleteUid) {
            $cmdMap[$foreignTable][$deleteUid]['delete'] = 1;
        }

        $dataHandler->start([], $cmdMap);
        $dataHandler->process_cmdmap();
    }
    
    /**
     * Validate inline relation data
     */
    protected function validateInlineRelationData(array $fieldConfig, $value): ?string
    {
        // Check if value is an array
        if (!is_array($value)) {
            return 'Inline relation field must be an array of UIDs or record data';
        }
        
        // Get foreign table
        $foreignTable = $fieldConfig['config']['foreign_table'] ?? '';
        if (empty($foreignTable)) {
            return 'Invalid inline relation configuration: missing foreign_table';
        }
        
        // Check if foreign table is treated as embedded inline child
        $isHiddenTable = $this->tableAccessService->isEmbeddedChildTable($foreignTable);

        // Validate each item
        foreach ($value as $index => $item) {
            if ($isHiddenTable) {
                // For hidden tables, expect record data arrays
                if (!is_array($item)) {
                    return 'Embedded inline relations must contain record data arrays';
                }
                // Basic validation - must have at least one field
                if (empty($item)) {
                    return 'Embedded inline relation record at index ' . $index . ' is empty';
                }
            } else {
                // For independent tables, expect UIDs
                if (!is_numeric($item) || $item <= 0) {
                    return 'Independent inline relations must contain only positive integer UIDs';
                }
            }
        }
        
        return null;
    }
    
    /**
     * Check if a field is a FlexForm field
     */
    protected function isFlexFormField(string $table, string $fieldName): bool
    {
        return $this->tableAccessService->isFlexFormField($table, $fieldName);
    }
    
    /**
     * Extract search-and-replace operations from the data array.
     *
     * When a non-inline field value is an array of objects with 'search' and 'replace' keys,
     * it's treated as search-and-replace operations instead of a direct value assignment.
     * These are extracted from the data array and returned separately.
     *
     * @param string $table Table name
     * @param array &$data Data array (modified in place to remove search/replace entries)
     * @param string $action Current action (search/replace only valid for 'update')
     * @return array Map of field name => array of search/replace operations
     * @throws ValidationException If search/replace used in non-update action or operations are invalid
     */
    protected function extractSearchReplaceFromData(string $table, array &$data, string $action): array
    {
        $searchReplace = [];

        foreach ($data as $fieldName => $value) {
            if (!is_array($value)) {
                continue;
            }

            // Check if this is an inline/file relation field — those genuinely use arrays
            $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
            $fieldType = $fieldConfig['config']['type'] ?? '';
            if ($fieldConfig && ($fieldType === 'inline' || $fieldType === 'file')) {
                continue;
            }

            // Check if this looks like search/replace operations:
            // sequential array of objects with 'search' and 'replace' keys
            if (!$this->isSearchReplaceArray($value)) {
                continue;
            }

            // Validate action — search/replace only works for update
            if ($action !== 'update') {
                throw new ValidationException(["Search-and-replace operations in data are only supported for the \"update\" action (field '{$fieldName}')"]);
            }

            // Validate each operation
            foreach ($value as $index => $operation) {
                if ($operation['search'] === '') {
                    throw new ValidationException(["Field '{$fieldName}' search-and-replace operation at index {$index} has an empty search string"]);
                }
            }

            $searchReplace[$fieldName] = $value;
            unset($data[$fieldName]);
        }

        return $searchReplace;
    }

    /**
     * Check if a value looks like an array of search/replace operations.
     *
     * Returns true if the value is a non-empty sequential array where every item
     * is an associative array with at least 'search' (string) and 'replace' (string) keys.
     */
    protected function isSearchReplaceArray(array $value): bool
    {
        if (empty($value)) {
            return false;
        }

        // Must be a sequential (non-associative) array
        if (array_keys($value) !== range(0, count($value) - 1)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_array($item)) {
                return false;
            }
            if (!isset($item['search']) || !is_string($item['search'])) {
                return false;
            }
            if (!array_key_exists('replace', $item) || !is_string($item['replace'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve search_replace operations into concrete field values.
     *
     * Fetches the current record (workspace-aware), validates field types,
     * applies search-and-replace operations sequentially, and returns
     * the resolved field values ready to merge into the data array.
     *
     * @param string $table Table name
     * @param int $uid Live record UID
     * @param array $searchReplace Map of field name => array of operations
     * @return array Resolved field values (field name => new value)
     * @throws ValidationException If a field is not a string type or search string is not found/ambiguous
     */
    protected function resolveSearchReplace(string $table, int $uid, array $searchReplace): array
    {
        // String-storable TCA field types that support search_replace
        $stringFieldTypes = ['input', 'text', 'email', 'link', 'slug', 'color'];

        // Collect all field names we need to fetch
        $fieldNames = array_keys($searchReplace);

        // Fetch full record with workspace overlay to get the current workspace version data,
        // which is what the LLM sees from ReadTable output.
        // We fetch all fields because workspaceOL needs uid and workspace metadata fields.
        $record = BackendUtility::getRecord($table, $uid);
        if (is_array($record)) {
            BackendUtility::workspaceOL($table, $record);
        }

        // A record the user may not read is refused before anything about its fields
        // is checked: the field checks depend on the record's type and page, so their
        // error messages would otherwise reveal details of a record outside the mounts.
        if (!is_array($record) || !GeneralUtility::makeInstance(PageAccessService::class)->isRecordReadable($table, $record)) {
            throw new ValidationException(["Record {$uid} not found in table '{$table}'"]);
        }

        // Field access depends on the page and record type (TCEFORM disabled per type),
        // resolved the same way as in validateRecordData(): a page record is its own
        // TSconfig context, any other record the page it lives on.
        $recordType = $this->resolveRecordType($table, [], $record);
        $tsConfigPid = $table === 'pages' ? $uid : (int)($record['pid'] ?? 0);

        // Validate all fields exist, are accessible, and are string-type before touching
        // the field values. Field access MUST be checked before any value is compared to
        // prevent information disclosure via search/replace error messages
        // ("not found" / "found N times").
        foreach ($fieldNames as $fieldName) {
            $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
            if (!$fieldConfig) {
                throw new ValidationException(["search_replace field '{$fieldName}' does not exist in table '{$table}'"]);
            }
            $denialReason = $this->tableAccessService->getFieldAccessDenialReason($table, $fieldName, $recordType, $tsConfigPid);
            if ($denialReason !== null) {
                throw new ValidationException([$this->formatFieldNotAccessible($fieldName, $denialReason)]);
            }
            $fieldType = $fieldConfig['config']['type'] ?? '';
            if (!in_array($fieldType, $stringFieldTypes, true)) {
                throw new ValidationException(["search_replace is not supported for field '{$fieldName}' (type: {$fieldType}). Only string fields (text, input, etc.) are supported."]);
            }
        }

        $resolved = [];
        foreach ($searchReplace as $fieldName => $operations) {
            $currentValue = (string)($record[$fieldName] ?? '');

            foreach ($operations as $index => $operation) {
                $search = $operation['search'];
                $replaceAll = !empty($operation['replaceAll']);
                $replace = $operation['replace'];

                $count = substr_count($currentValue, $search);

                if ($count === 0) {
                    throw new ValidationException(["search_replace field '{$fieldName}' operation {$index}: Search string not found in current field value"]);
                }

                if ($count > 1 && !$replaceAll) {
                    throw new ValidationException(["search_replace field '{$fieldName}' operation {$index}: Search string found {$count} times, must be unique. Set replaceAll to true to replace all occurrences."]);
                }

                if ($replaceAll) {
                    $currentValue = str_replace($search, $replace, $currentValue);
                } else {
                    // Replace only the first (and only) occurrence
                    $pos = strpos($currentValue, $search);
                    $currentValue = substr_replace($currentValue, $replace, $pos, strlen($search));
                }
            }

            $resolved[$fieldName] = $currentValue;
        }

        return $resolved;
    }

    /**
     * Convert data for storage
     *
     * @param int|null $uid The record's uid, when updating an existing record.
     *                      Used to resolve the record's type (e.g. CType) for
     *                      FlexForm sheet resolution when the type field isn't
     *                      part of $data itself. Null for new records, where
     *                      the type is expected to be present in $data.
     */
    protected function convertDataForStorage(string $table, array $data, ?int $uid = null): array
    {
        // Process each field
        foreach ($data as $fieldName => $value) {
            // Skip null values
            if ($value === null) {
                continue;
            }

            // Normalize slug fields: trim all slashes, then prepend exactly one.
            // TYPO3's SlugNormalizer preserves trailing slashes if present in the input,
            // but the frontend routing always strips them. LLMs commonly produce slugs
            // with trailing slashes or missing leading slashes, so we normalize here.
            // The root page slug "/" is handled correctly: trim('/', '/') = '' → '/' + '' = '/'.
            $fieldConfig = $this->tableAccessService->getFieldConfig($table, $fieldName);
            if ($fieldConfig && ($fieldConfig['config']['type'] ?? '') === 'slug' && is_string($value)) {
                $data[$fieldName] = '/' . trim($value, '/');
            }

            // imageManipulation (e.g. sys_file_reference.crop) is stored as a JSON
            // string. DataHandler treats the type as passthrough, so an array value
            // gets cast to the literal string "Array" on the way to the DB. Encode
            // here so the round trip with ReadTableTool (which json_decodes the value
            // back into an array) is symmetric.
            $fieldType = $fieldConfig['config']['type'] ?? '';
            if ($fieldType === 'imageManipulation' && is_array($value)) {
                $data[$fieldName] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                continue;
            }

            // Handle FlexForm fields
            if ($this->isFlexFormField($table, $fieldName)) {
                // If the value is already a string (XML), keep it as is
                if (is_string($value) && strpos($value, '<?xml') === 0) {
                    continue;
                }

                // If the value is an array or JSON string, convert it to XML
                $flexFormArray = is_array($value) ? $value : (is_string($value) && strpos($value, '{') === 0 ? json_decode($value, true) : null);

                if (is_array($flexFormArray)) {
                    $data[$fieldName] = $this->buildFlexFormXml($table, $fieldName, $flexFormArray, $data, $uid);
                }
            }
        }

        return $data;
    }

    /**
     * Build the FlexForm XML for one field, with each value placed in the
     * sheet its real DataStructure declares.
     *
     * @param array $data The record's full data (used to resolve the record
     *                     type when it's part of this write, e.g. CType on create).
     */
    protected function buildFlexFormXml(string $table, string $fieldName, array $flexFormArray, array $data, ?int $uid): string
    {
        // Flatten every top-level array value with its own key as prefix, not
        // just "settings" — a DataStructure isn't required to nest all its
        // fields there (e.g. classic non-Extbase DataStructures commonly
        // don't), and this server's own GetFlexFormSchemaTool examples
        // reflect whatever grouping the real DataStructure declares.
        $flatFields = [];
        foreach ($flexFormArray as $key => $val) {
            if (is_array($val)) {
                $flatFields += $this->flattenFlexFormSettings($val, (string)$key);
            } else {
                $flatFields[$key] = $val;
            }
        }

        // Resolve which sheet each field actually belongs to per the FlexForm's
        // real DataStructure. FlexForms with more than one sheet are common
        // (e.g. a base sheet plus a conditionally shown sheet for
        // preset/filter-style settings); writing everything into "sDEF"
        // regardless silently misplaces any field that belongs elsewhere: the
        // value never reaches wherever the DataStructure-aware readers (the
        // backend edit form, the plugin itself) actually look for it, even
        // though ReadTableTool reads it back fine (it doesn't care about
        // sheets either).
        $recordType = $this->resolveRecordTypeForFlexForm($table, $data, $uid);
        $fieldSheets = $this->resolveFlexFormFieldSheets($table, $fieldName, $recordType, $data, $uid);

        $flexFormData = ['data' => []];
        foreach ($flatFields as $flatFieldName => $flatFieldValue) {
            $sheet = $fieldSheets[$flatFieldName] ?? 'sDEF';
            $flexFormData['data'][$sheet]['lDEF'][$flatFieldName]['vDEF'] = $flatFieldValue;
        }
        // TYPO3's FlexForm processing expects a "sDEF" sheet to be present
        // even when every written value belongs elsewhere (e.g. an update
        // that only touches a conditionally-shown sheet).
        if (!isset($flexFormData['data']['sDEF'])) {
            $flexFormData['data']['sDEF'] = ['lDEF' => []];
        }

        // Use TYPO3's own FlexFormTools to convert the array to XML — NOT
        // GeneralUtility::array2xml() directly. array2xml() always sanitizes
        // tag names down to `[:alnum:]_-` before writing them, silently
        // stripping every dot from a key like "settings.preset.locations"
        // (producing the meaningless tag <settingspresetlocations>, matching
        // no field in any real DataStructure). FlexFormTools::flexArray2Xml()
        // avoids that by writing the real field name into an `index`
        // attribute on a generically-named <field> tag instead of into the
        // tag name itself — attributes aren't subject to that sanitization —
        // which is exactly how TYPO3's own FormEngine persists FlexForm data,
        // and the only shape TYPO3's DataStructure-aware readers (the backend
        // edit form, the plugin itself) recognize.
        $flexFormTools = GeneralUtility::makeInstance(FlexFormTools::class);
        return $flexFormTools->flexArray2Xml($flexFormData);
    }

    /**
     * Flatten nested settings into the dot-separated field names a
     * DataStructure actually declares (e.g. "settings.preset.locations"),
     * the same convention TYPO3 extensions use for FlexForm field names. A
     * list array (sequential integer keys) is treated as the value of a
     * single multi-select field and imploded into TYPO3's comma-separated
     * storage format, rather than recursed into further field names.
     */
    protected function flattenFlexFormSettings(array $settings, string $prefix): array
    {
        $result = [];
        foreach ($settings as $key => $val) {
            $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
            if (is_array($val)) {
                if (array_is_list($val)) {
                    $result[$path] = implode(',', array_map('strval', $val));
                } else {
                    $result += $this->flattenFlexFormSettings($val, $path);
                }
            } else {
                $result[$path] = $val;
            }
        }
        return $result;
    }

    /**
     * Resolve the record type value used to select the correct FlexForm
     * DataStructure. Prefers the value in $data (present on create, or when a
     * caller explicitly updates the type field); falls back to loading the
     * existing record when updating without changing its type.
     *
     * On TYPO3 13, plugins are registered as CType="list" with the real
     * plugin identifier (e.g. "news_pi1") living in a separate subtype field
     * — conventionally "list_type", declared via the type's
     * `subtype_value_field` — rather than in CType itself. The FlexForm
     * DataStructure is keyed by that subtype value, not by "list", so this
     * resolves it the same way TYPO3 core does whenever a subtype field is
     * configured for the resolved type. TYPO3 14 has no plugin subtypes
     * (every plugin is its own CType), so this is a no-op there.
     */
    protected function resolveRecordTypeForFlexForm(string $table, array $data, ?int $uid): ?string
    {
        $typeField = $this->tableAccessService->getTypeFieldName($table);
        if ($typeField === null) {
            return null;
        }

        $recordType = null;
        if (isset($data[$typeField]) && is_string($data[$typeField])) {
            $recordType = $data[$typeField];
        } elseif ($uid !== null) {
            $existingRecord = BackendUtility::getRecord($table, $uid, $typeField);
            if (is_array($existingRecord) && isset($existingRecord[$typeField])) {
                $recordType = (string)$existingRecord[$typeField];
            }
        }

        if ($recordType === null) {
            return null;
        }

        $subtypeField = $GLOBALS['TCA'][$table]['types'][$recordType]['subtype_value_field'] ?? null;
        if (is_string($subtypeField) && $subtypeField !== '') {
            $subtypeValue = $data[$subtypeField] ?? null;
            if (!is_string($subtypeValue) && $uid !== null) {
                $existingRecord = BackendUtility::getRecord($table, $uid, $subtypeField);
                $subtypeValue = $existingRecord[$subtypeField] ?? null;
            }
            if (is_string($subtypeValue) && $subtypeValue !== '') {
                return $subtypeValue;
            }
        }

        return $recordType;
    }

    /**
     * Resolve which sheet each field of a FlexForm's DataStructure belongs to.
     *
     * Returns a [fieldName => sheetName] map built by parsing the actual
     * DataStructure XML/array for the given table/field/record type — the
     * same DS a TYPO3 backend edit form or FlexFormService would resolve.
     * Returns an empty array when no DataStructure could be resolved (e.g.
     * unknown type, missing file); callers should then default every field
     * to "sDEF", matching the previous behaviour for genuinely single-sheet
     * FlexForms.
     */
    protected function resolveFlexFormFieldSheets(string $table, string $fieldName, ?string $recordType, array $data, ?int $uid): array
    {
        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$fieldName] ?? null;
        if (!is_array($fieldConfig) || ($fieldConfig['config']['type'] ?? '') !== 'flex') {
            return [];
        }

        $xmlArray = null;

        // TYPO3 14: DataStructure attached per record type via columnsOverrides,
        // rather than through a central ds map keyed by a pointer field.
        $dsValue = $recordType !== null
            ? ($GLOBALS['TCA'][$table]['types'][$recordType]['columnsOverrides'][$fieldName]['config']['ds'] ?? null)
            : null;

        if ($dsValue !== null) {
            $xmlArray = $this->loadFlexFormDataStructure($dsValue);
        } else {
            $dsMap = $fieldConfig['config']['ds'] ?? null;
            if (is_string($dsMap)) {
                // Single DS for the whole field, no pointer field involved.
                $xmlArray = $this->loadFlexFormDataStructure($dsMap);
            } elseif (is_array($dsMap)) {
                // TYPO3 13 style: central `ds` map keyed by pointer field
                // value(s), e.g. "list_type,CType". Resolved through TYPO3's
                // own FlexFormTools — the exact algorithm DataHandler itself
                // uses — rather than reimplementing it: that algorithm needs
                // BOTH pointer field values at once, in a specific candidate
                // order, to build the right key (a single collapsed
                // "$recordType" can't reproduce that faithfully).
                $row = $this->buildFlexFormPointerRow($table, $fieldConfig, $data, $uid);
                if ($row !== null) {
                    try {
                        $flexFormTools = GeneralUtility::makeInstance(FlexFormTools::class);
                        $identifier = $flexFormTools->getDataStructureIdentifier($fieldConfig, $table, $fieldName, $row);
                        $xmlArray = $flexFormTools->parseDataStructureByIdentifier($identifier);
                    } catch (\Throwable) {
                        $xmlArray = null;
                    }
                }
            }
        }

        if (!is_array($xmlArray)) {
            return [];
        }

        $fieldSheets = [];
        if (isset($xmlArray['sheets']) && is_array($xmlArray['sheets'])) {
            foreach ($xmlArray['sheets'] as $sheetName => $sheet) {
                foreach (array_keys($sheet['ROOT']['el'] ?? []) as $dsFieldName) {
                    $fieldSheets[$dsFieldName] = (string)$sheetName;
                }
            }
        } elseif (isset($xmlArray['ROOT']['el'])) {
            foreach (array_keys($xmlArray['ROOT']['el']) as $dsFieldName) {
                $fieldSheets[$dsFieldName] = 'sDEF';
            }
        }

        return $fieldSheets;
    }

    /**
     * Load a FlexForm DataStructure value (a `ds`/columnsOverrides entry)
     * into its parsed array form, resolving a "FILE:" reference first.
     * Returns null when the value can't be resolved to an array (missing
     * file, invalid XML).
     */
    protected function loadFlexFormDataStructure(string|array $dsValue): ?array
    {
        if (is_array($dsValue)) {
            return $dsValue;
        }

        if (str_starts_with($dsValue, 'FILE:')) {
            $file = GeneralUtility::getFileAbsFileName(substr($dsValue, 5));
            if (empty($file) || !file_exists($file)) {
                return null;
            }
            $dsValue = file_get_contents($file);
            if ($dsValue === false) {
                return null;
            }
        }

        $xmlArray = GeneralUtility::xml2array($dsValue);
        return is_array($xmlArray) ? $xmlArray : null;
    }

    /**
     * Build the row TYPO3's FlexFormTools needs to resolve a `ds_pointerField`
     * DataStructure: the value of each pointer field (one or two, per TCA),
     * preferring the value in $data, then the existing record, then falling
     * back to the field's TCA-declared default (what a fresh record gets for
     * any column the write doesn't mention). Returns null only when the
     * field has no `ds_pointerField` configured at all.
     */
    protected function buildFlexFormPointerRow(string $table, array $fieldConfig, array $data, ?int $uid): ?array
    {
        $pointerFieldConfig = $fieldConfig['config']['ds_pointerField'] ?? null;
        if (!is_string($pointerFieldConfig) || $pointerFieldConfig === '') {
            return null;
        }

        $existingRecord = null;
        $row = ['uid' => $uid ?? 0];
        foreach (GeneralUtility::trimExplode(',', $pointerFieldConfig, true) as $pointerField) {
            if (isset($data[$pointerField]) && is_string($data[$pointerField])) {
                $row[$pointerField] = $data[$pointerField];
                continue;
            }
            if ($existingRecord === null) {
                $existingRecord = $uid !== null ? (BackendUtility::getRecord($table, $uid) ?: []) : [];
            }
            if (isset($existingRecord[$pointerField])) {
                $row[$pointerField] = (string)$existingRecord[$pointerField];
                continue;
            }
            // New record, and this pointer field isn't part of the current
            // write: fall back to its TCA-declared default (e.g. "" for
            // list_type) — the value DataHandler itself persists for a
            // column the write never mentions.
            $row[$pointerField] = (string)($GLOBALS['TCA'][$table]['columns'][$pointerField]['config']['default'] ?? '');
        }

        return $row;
    }

    /**
     * For translation records, set l10n_state to "custom" for fields that
     * have allowLanguageSynchronization enabled and are being explicitly updated.
     *
     * Without this, DataHandler's DataMapProcessor would sync these fields from
     * the default language record and silently discard the values the MCP client sent.
     *
     * This uses the same mechanism as TYPO3's FormEngine: passing l10n_state as an
     * array in the dataMap. DataMapProcessor's DataMapItem::buildState() reads the
     * persisted l10n_state JSON from the database first, then merges incoming array
     * values on top (see DataMapItem::buildState step 4).
     *
     * Inline and file fields have already been taken out of $data at this point
     * (they are written through a separate datamap), so the caller passes their
     * names in $inlineFieldNames. Their override has to travel with the parent's
     * field datamap, which runs before the children are processed.
     *
     * @param list<string> $inlineFieldNames
     */
    protected function ensureL10nStateForTranslation(string $table, int $uid, array $data, array $inlineFieldNames): array
    {
        $translationParentField = $this->tableAccessService->getTranslationParentFieldName($table);
        if (!$translationParentField) {
            return $data;
        }

        // $uid is the live UID; the translation parent is the same in the workspace version
        $record = BackendUtility::getRecord($table, $uid, $translationParentField);
        if (!$record || empty($record[$translationParentField])) {
            // Not a translation — nothing to do
            return $data;
        }

        $columns = $GLOBALS['TCA'][$table]['columns'] ?? [];
        $l10nStateOverrides = [];

        foreach ([...array_keys($data), ...$inlineFieldNames] as $fieldName) {
            $behaviour = $columns[$fieldName]['config']['behaviour'] ?? [];
            if (!empty($behaviour['allowLanguageSynchronization'])) {
                $l10nStateOverrides[$fieldName] = 'custom';
            }
        }

        if (!empty($l10nStateOverrides)) {
            // Pass as array — DataMapProcessor merges this on top of the DB value,
            // exactly like FormEngine's LocalizationStateSelector does.
            $data['l10n_state'] = $l10nStateOverrides;
        }

        return $data;
    }

    /**
     * Get the live UID for a workspace record
     * For workspace records, this returns the t3ver_oid (original/live UID)
     * For new records (placeholders), this returns the placeholder UID
     */
    protected function getLiveUid(string $table, int $workspaceUid): int
    {
        // If we're in live workspace, the UID is already the live UID
        $currentWorkspace = $GLOBALS['BE_USER']->workspace ?? 0;
        if ($currentWorkspace === 0) {
            return $workspaceUid;
        }
        
        // Look up the record to get its t3ver_oid
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($table);
        
        $queryBuilder->getRestrictions()->removeAll();
        
        $record = $queryBuilder
            ->select('t3ver_oid', 't3ver_state', 't3ver_wsid')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($workspaceUid, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchAssociative();
        
        if (!$record) {
            // Record not found, return the original UID
            return $workspaceUid;
        }
        
        // If this is a workspace record with an original, return the original UID
        if ($record['t3ver_oid'] > 0) {
            return (int)$record['t3ver_oid'];
        }
        
        // For new records (t3ver_state = 1), the workspace UID IS the UID we should use
        // New records don't have a live counterpart until published
        if ($record['t3ver_state'] == 1) {
            return $workspaceUid;
        }
        
        // Default: return the workspace UID
        return $workspaceUid;
    }

    /**
     * Write the foreign field of every nested embedded child collected during this write.
     *
     * DataHandler resolves relations of the record it writes, but a child of a child is
     * linked through a field it never evaluates, so the pointer stays at 0. The top level
     * has the same problem and solves it the same way, right after its own run.
     */
    protected function writePendingNestedForeignFields(DataHandler $dataHandler): void
    {
        $pending = $this->pendingNestedForeignFields;
        $this->pendingNestedForeignFields = [];
        $childrenByParent = [];

        foreach ($pending as $link) {
            $childUid = $this->resolveWrittenUid($dataHandler, $link['key']);
            $parentRecordUid = $this->resolveWrittenUid($dataHandler, $link['parentKey']);

            if ($childUid === null || $parentRecordUid === null) {
                continue;
            }

            // Point at the live uid the way the top level does, so workspace overlays resolve.
            $parentUid = $this->getLiveUid($link['parentTable'], $parentRecordUid);

            GeneralUtility::makeInstance(ConnectionPool::class)
                ->getConnectionForTable($link['table'])
                ->update(
                    $link['table'],
                    [$link['foreignField'] => $parentUid],
                    ['uid' => $childUid]
                );

            $childrenByParent[$link['parentTable']][$parentUid][$link['parentField']][$childUid] = true;
        }

        foreach ($childrenByParent as $parentTable => $parents) {
            foreach ($parents as $parentUid => $fields) {
                $this->syncInlineParentBookkeeping($parentTable, $parentUid, array_map('count', $fields));
            }
        }
    }

    /**
     * Turn a datamap key into the uid it ended up with - numeric keys are existing records.
     */
    protected function resolveWrittenUid(DataHandler $dataHandler, int|string $key): ?int
    {
        if (is_numeric($key)) {
            return (int)$key;
        }

        $uid = $dataHandler->substNEWwithIDs[$key] ?? null;

        return $uid ? (int)$uid : null;
    }
    
    /**
     * Resolve a live UID to its workspace version
     * Used for update/delete operations where we receive a live UID but need the workspace version
     */
    protected function resolveToWorkspaceUid(string $table, int $liveUid): int
    {
        $currentWorkspace = $GLOBALS['BE_USER']->workspace ?? 0;
        
        // If we're in live workspace, no resolution needed
        if ($currentWorkspace === 0) {
            return $liveUid;
        }
        
        // Use BackendUtility to get the workspace version
        $record = BackendUtility::getRecord($table, $liveUid);
        if (!$record) {
            return $liveUid;
        }
        
        // Let BackendUtility handle the workspace overlay
        BackendUtility::workspaceOL($table, $record);
        
        // If we got a different UID, that's the workspace version
        if (isset($record['_ORIG_uid']) && $record['_ORIG_uid'] != $liveUid) {
            return (int)$record['uid'];
        }
        
        return $liveUid;
    }

    /**
     * Ensure sys_language_uid is set for language-aware tables.
     * Non-admin users require this field to be set for language permission checks.
     *
     * Note: This method only adds the language field if it's not already set and
     * the table supports it. The validation step will catch if the field is not
     * available for the specific record type.
     *
     * @param string $table Table name
     * @param array $data Record data
     * @return array Modified data with sys_language_uid if needed
     */
    protected function ensureLanguageField(string $table, array $data): array
    {
        // Only modify data for non-admin users who need this for permission checks
        $beUser = $GLOBALS['BE_USER'];
        if ($beUser->isAdmin()) {
            return $data;
        }

        $languageField = $this->tableAccessService->getLanguageFieldName($table);

        // If table has no language field, nothing to do
        if ($languageField === null) {
            return $data;
        }

        // If language field is already set, keep it
        if (isset($data[$languageField])) {
            return $data;
        }

        // Get the type field to check if language field is available for this type
        $typeFieldName = $this->tableAccessService->getTypeFieldName($table);
        $type = '';
        if ($typeFieldName !== null && isset($data[$typeFieldName])) {
            $type = (string)$data[$typeFieldName];
        }

        // Check if the language field is actually available for this record type
        if (!$this->tableAccessService->canAccessField($table, $languageField, $type)) {
            // Language field is not available for this type, don't add it
            return $data;
        }

        // Default to default language (0) for create operations
        $data[$languageField] = 0;

        return $data;
    }

    /**
     * Never fall back to live: when no workspace could be selected or created,
     * DataHandler would write straight to live for every user that keeps the
     * core "live editing" permission.
     *
     * @return string|null Error message if no workspace is active, null otherwise
     */
    protected function getMissingWorkspaceError(string $table): ?string
    {
        if (!$this->isTableWorkspaceCapable($table) || (int)($GLOBALS['BE_USER']->workspace ?? 0) > 0) {
            return null;
        }
        return 'Permission denied: no workspace is available for your account and changes are never written to live, '
            . 'so the change was not saved. Ask an administrator to add you to a workspace.';
    }

    /**
     * Validate that the current user has access to the target page.
     * This checks webmounts for non-admin users.
     *
     * @param int $pid Target page ID
     * @return string|null Error message if access denied, null if access granted
     */
    protected function validatePageAccess(int $pid): ?string
    {
        $beUser = $GLOBALS['BE_USER'];

        // Admin users have access to all pages
        if ($beUser->isAdmin()) {
            return null;
        }

        // Check if user has access to this page through webmounts
        if (!$beUser->isInWebMount($pid)) {
            return sprintf(
                'Permission denied: You do not have access to page %d. Your account needs database mount point (DB Mount) ' .
                'access to this page or its parent pages. Contact your administrator.',
                $pid
            );
        }

        return null;
    }

    /**
     * Validate authMode permissions for fields like CType.
     * Non-admin users need explicit permissions for certain field values.
     *
     * @param string $table Table name
     * @param array $data Record data
     * @return string|null Error message if permission denied, null if all permissions granted
     */
    protected function validateAuthModePermissions(string $table, array $data): ?string
    {
        $beUser = $GLOBALS['BE_USER'];

        // Admin users bypass authMode checks
        if ($beUser->isAdmin()) {
            return null;
        }

        $tca = $GLOBALS['TCA'][$table] ?? [];
        $columns = $tca['columns'] ?? [];

        foreach ($data as $fieldName => $value) {
            if (!isset($columns[$fieldName])) {
                continue;
            }

            $fieldConfig = $columns[$fieldName]['config'] ?? [];
            $authMode = $fieldConfig['authMode'] ?? null;

            // Only check fields with authMode configured
            if ($authMode === null) {
                continue;
            }

            // Check if user has permission for this value
            if (!$beUser->checkAuthMode($table, $fieldName, $value)) {
                $fieldLabel = $this->tableAccessService->translateLabel(
                    $columns[$fieldName]['label'] ?? $fieldName
                );

                // Collect allowed values for this field
                $allowedValues = $this->getAllowedAuthModeValues($table, $fieldName, $fieldConfig);

                $errorMsg = sprintf(
                    'You do not have permission to use %s="%s" for field "%s".',
                    $fieldName,
                    $value,
                    $fieldLabel
                );

                if (!empty($allowedValues)) {
                    $errorMsg .= ' Allowed values for your user: ' . implode(', ', $allowedValues) . '.';
                } else {
                    $errorMsg .= ' No values are allowed for your user group. Contact your administrator.';
                }

                return $errorMsg;
            }
        }

        return null;
    }

    /**
     * Get allowed authMode values for the current user.
     *
     * @param string $table Table name
     * @param string $fieldName Field name
     * @param array $fieldConfig Field configuration
     * @return array List of allowed values
     */
    protected function getAllowedAuthModeValues(string $table, string $fieldName, array $fieldConfig): array
    {
        $beUser = $GLOBALS['BE_USER'];
        $allowedValues = [];

        // Get all possible values from the field config
        $items = $fieldConfig['items'] ?? [];
        $parsed = $this->tableAccessService->parseSelectItems($items, true); // Skip dividers

        foreach ($parsed['values'] as $itemValue) {
            if ($beUser->checkAuthMode($table, $fieldName, $itemValue)) {
                $label = $parsed['labels'][$itemValue] ?? '';
                $translatedLabel = $this->tableAccessService->translateLabel($label);
                $allowedValues[] = $itemValue . ' (' . $translatedLabel . ')';
            }
        }

        return $allowedValues;
    }

    /**
     * Format DataHandler error messages into user-friendly messages.
     *
     * @param array $errorLog DataHandler error log
     * @return string Formatted error message
     */
    protected function formatDataHandlerErrors(array $errorLog): string
    {
        $errors = [];

        foreach ($errorLog as $error) {
            // Parse common TYPO3 DataHandler error patterns
            if (strpos($error, 'Attempt to insert record on pages:') !== false) {
                if (strpos($error, 'not allowed') !== false) {
                    $errors[] = 'Cannot create record on this page. Check that you have database mount point access ' .
                        'and the necessary table permissions.';
                    continue;
                }
            }

            if (strpos($error, 'recordEditAccessInternals()') !== false) {
                if (strpos($error, 'authMode') !== false) {
                    // Already handled by validateAuthModePermissions, but show if it slipped through
                    preg_match('/field "([^"]+)" with value "([^"]+)"/', $error, $matches);
                    if (count($matches) === 3) {
                        $errors[] = sprintf(
                            'Permission denied for %s="%s". Your user group needs explicit permission for this value.',
                            $matches[1],
                            $matches[2]
                        );
                        continue;
                    }
                }

                if (strpos($error, 'languageField') !== false) {
                    $errors[] = 'Language permission check failed. Ensure sys_language_uid is set in your data.';
                    continue;
                }
            }

            // Default: include original error
            $errors[] = $error;
        }

        return implode(' | ', $errors);
    }
}
