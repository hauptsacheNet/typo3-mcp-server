<?php

declare(strict_types=1);

namespace Hn\McpServer\MCP\Tool;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\ArrayParameterType;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use Hn\McpServer\Service\PageAccessService;
use Hn\McpServer\Service\SiteInformationService;
use Hn\McpServer\Service\LanguageService;
use Hn\McpServer\Service\RecordUrlService;
use Hn\McpServer\Service\TableAccessService;
use Hn\McpServer\MCP\Tool\Record\AbstractRecordTool;
use Hn\McpServer\Database\Query\Restriction\WorkspaceDeletePlaceholderRestriction;

/**
 * Tool for retrieving the TYPO3 page tree
 */
class GetPageTreeTool extends AbstractRecordTool
{
    /** Deeper levels are counted, not listed, however large "depth" is */
    protected const MAX_DEPTH = 10;

    /** Pages listed per call; the rest of a large site is reached with a deeper startPage */
    protected const MAX_PAGES = 500;

    private int $remainingPages = 0;
    private bool $truncated = false;
    private bool $depthCapped = false;

    /** @var array<int, int> Siblings left out of a level because the budget ran out, by parent uid */
    private array $omittedPages = [];

    protected SiteInformationService $siteInformationService;
    protected LanguageService $languageService;
    protected RecordUrlService $recordUrlService;

    public function __construct(
        SiteInformationService $siteInformationService,
        LanguageService $languageService
    ) {
        parent::__construct();
        $this->siteInformationService = $siteInformationService;
        $this->languageService = $languageService;
        $this->recordUrlService = GeneralUtility::makeInstance(RecordUrlService::class);
    }

    /**
     * Get the tool schema
     */
    public function getSchema(): array
    {
        $schema = [
            'description' => 'Get the TYPO3 page tree structure as a readable text tree.Essential for understanding page hierarchy before creating new pages, finding pages by their position, and verifying parent-child relationships. Large trees are cut after ' . static::MAX_PAGES . ' pages (the output says so). '
                . 'Each page shows its URL' . ($this->recordUrlService->isPreviewLinkEnabled() ? '; pages with unpublished changes also show a temporary preview URL that displays them without login.' : '.'),
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'startPage' => [
                        'type' => 'integer',
                        'description' => 'The page ID to start from (0 for root)',
                    ],
                    'depth' => [
                        'type' => 'integer',
                        'description' => 'The depth of pages to retrieve (default: 3, max: ' . static::MAX_DEPTH . ')',
                        'minimum' => 1,
                        'maximum' => static::MAX_DEPTH,
                    ],
                ],
                'required' => ['startPage'],
            ],
        ];

        // Only add language parameter if multiple languages are configured
        $availableLanguages = $this->languageService->getAvailableIsoCodes();
        if (count($availableLanguages) > 1) {
            $schema['inputSchema']['properties']['language'] = [
                'type' => 'string',
                'description' => 'Language ISO code to show translated page titles (e.g., "de", "fr"). Translated pages are then listed under the uid of their translation record, which is the one to edit in that language.',
                'enum' => $availableLanguages,
            ];
        }

        // Add annotations
        $schema['annotations'] = [
            'readOnlyHint' => true,
            'idempotentHint' => true
        ];

        return $schema;
    }

    /**
     * Execute the tool logic
     */
    protected function doExecute(array $params): CallToolResult
    {
        // Reads pages directly, so the table access rules (incl. allowedTables /
        // excludedTables) have to be checked here
        $this->tableAccessService->validateTableAccess('pages');

        $startPage = (int)($params['startPage'] ?? 0);
        $requestedDepth = (int)($params['depth'] ?? 3);
        $depth = max(1, min($requestedDepth, static::MAX_DEPTH));
        $this->remainingPages = static::MAX_PAGES;
        $this->truncated = false;
        $this->depthCapped = $requestedDepth > static::MAX_DEPTH;
        $this->omittedPages = [];
        $languageUid = null;

        // Handle language parameter if provided
        if (isset($params['language'])) {
            $languageUid = $this->languageService->getUidFromIsoCode($params['language']);
            if ($languageUid === null) {
                throw new \InvalidArgumentException('Unknown language code: ' . $params['language']);
            }
        }

        // Language views list translated pages under their translation's uid; such a
        // uid starts the tree at its default-language page, in the translation's language
        if ($startPage > 0) {
            $startRecord = BackendUtility::getRecordWSOL('pages', $startPage);
            if ((int)($startRecord['sys_language_uid'] ?? 0) > 0 && (int)($startRecord['l10n_parent'] ?? 0) > 0) {
                $startPage = (int)$startRecord['l10n_parent'];
                $languageUid ??= (int)$startRecord['sys_language_uid'];
            }
        }

        // Get page tree with the specified parameters
        $pageTree = $this->getPageTree($startPage, $depth, $languageUid);
        
        // Collect all page UIDs from the tree
        $pageUids = $this->collectPageUids($pageTree);

        // Resolve URLs for the whole tree at once, so detecting unpublished
        // content changes costs one query instead of one per page
        $pageUrls = $this->recordUrlService->getUrls('pages', $this->collectVersioningRows($pageTree), $languageUid ?? 0);
        $pageTree = $this->assignPageUrls($pageTree, $pageUrls);
        
        // Get record counts for all pages
        $recordCounts = $this->getRecordCounts($pageUids);
        
        // Get plugin hints for all pages
        $pluginHints = $this->getPluginStorageHints($pageUids);

        // Convert the page tree to a text-based tree with indentation
        $textTree = $this->renderTextTree($pageTree, 0, $languageUid, $recordCounts, $pluginHints)
            . $this->renderOmittedPages($startPage, 0);

        $textTree = $this->getWorkspaceHint() . $this->getLanguageHint($languageUid) . $this->getTruncationHint() . $textTree;

        return new CallToolResult([new TextContent($textTree)]);
    }

    /**
     * Query builder for pages as the current workspace sees them.
     *
     * WorkspaceRestriction: shows live records + workspace-new + move-pointer pages,
     * but NOT workspace overlays (t3ver_oid>0, t3ver_state≠4) — prevents duplicate
     * pages appearing for live records that have pending workspace modifications.
     * WorkspaceDeletePlaceholderRestriction drops live pages that are deleted or
     * moved in the workspace; a moved page is represented by its move pointer,
     * which carries the new pid and sorting.
     * Callers apply workspaceOL() to each record to replace live data with
     * its workspace-modified version where applicable.
     */
    private function createPageQueryBuilder(): QueryBuilder
    {
        $currentWorkspace = $GLOBALS['BE_USER']->workspace ?? 0;
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $currentWorkspace))
            ->add(GeneralUtility::makeInstance(WorkspaceDeletePlaceholderRestriction::class, $currentWorkspace));

        return $queryBuilder;
    }

    /**
     * Number of default-language subpages per parent, one query for all of them.
     * Counts pages the user may not read too, so it only orders and skips work.
     *
     * @param int[] $parentUids
     * @return array<int, int>
     */
    private function countChildren(array $parentUids): array
    {
        if ($parentUids === []) {
            return [];
        }
        $queryBuilder = $this->createPageQueryBuilder();
        $rows = $queryBuilder->select('pid')
            ->addSelectLiteral('COUNT(*) AS children')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($parentUids, ArrayParameterType::INTEGER)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER))
            )
            ->groupBy('pid')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_column(array_map(
            static fn(array $row): array => [(int)$row['pid'], (int)$row['children']],
            $rows
        ), 1, 0);
    }

    /**
     * Get the page tree
     */
    protected function getPageTree(int $startPage, int $depth, ?int $languageUid = null): array
    {
        $queryBuilder = $this->createPageQueryBuilder();
        $currentWorkspace = $GLOBALS['BE_USER']->workspace ?? 0;

        // Build the query
        $query = $queryBuilder->select('*')
            ->from('pages');

        // Non-admin users only see their DB mounts: the readable mount roots take
        // the place of the root level, and every level is limited to readable pages
        $pageAccess = GeneralUtility::makeInstance(PageAccessService::class);
        if ($pageAccess->isRestricted()) {
            if ($startPage !== 0 && !$pageAccess->isPageReadable($startPage)) {
                throw new \InvalidArgumentException('Page not found or outside your page mounts: ' . $startPage);
            }
            $restriction = $pageAccess->buildRecordRestriction($queryBuilder, 'pages');
            if ($restriction !== null) {
                $query->andWhere($restriction);
            }
        }

        // Filter by pid (parent ID) for the starting page
        if ($startPage === 0 && $pageAccess->isRestricted()) {
            // A mount root moved in the workspace is represented by its move pointer,
            // which carries its own uid and points to the root via t3ver_oid
            $mountRoots = $queryBuilder->quoteArrayBasedValueListToIntegerList($pageAccess->getReadableMountRoots() ?: [-1]);
            $query->andWhere(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->in('uid', $mountRoots),
                    $queryBuilder->expr()->in('t3ver_oid', $mountRoots)
                ),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER))
            );
        } elseif ($startPage === 0) {
            // Root level pages have pid=0
            $query->andWhere(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER))
            );
        } else {
            // Get subpages of the specified page
            $query->andWhere(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($startPage, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER))
            );
        }

        // Order by sorting
        $query->orderBy('sorting');

        // Execute the query
        $pages = $query->executeQuery()->fetchAllAssociative();

        $pageRepository = $languageUid !== null && $languageUid > 0
            ? $this->createLanguageOverlayRepository($languageUid)
            : null;

        // Process the result
        $pageTree = [];
        foreach ($pages as $index => $page) {
            // Apply workspace overlay: replaces live record data with workspace-modified
            // version, or returns false if the page is a delete-placeholder in this workspace.
            if ($currentWorkspace > 0) {
                BackendUtility::workspaceOL('pages', $page);
                if ($page === false) {
                    // Page is marked for deletion in this workspace — skip it
                    continue;
                }
            }

            if ($this->remainingPages <= 0) {
                $this->omittedPages[$startPage] = count($pages) - $index;
                $this->truncated = true;
                break;
            }
            $this->remainingPages--;

            // After workspaceOL(): overlay records have uid swapped to the live record's uid.
            // A move pointer selected directly (page moved here in the workspace) has no
            // further version to overlay, so it still carries its own uid: map it back
            // to the live uid via t3ver_oid. Workspace-new pages (t3ver_oid=0) keep theirs.
            if ((int)($page['t3ver_oid'] ?? 0) > 0) {
                $page['uid'] = (int)$page['t3ver_oid'];
            }
            $displayUid = (int)$page['uid'];

            $pageData = [
                'uid' => $displayUid,
                'pid' => (int)$page['pid'],
                'title' => $page['title'],
                'nav_title' => $page['nav_title'],
                'hidden' => (bool)$page['hidden'],
                'doktype' => (int)$page['doktype'],
                'subpageCount' => 0,
                // Resolved in one batch for the whole tree, see assignPageUrls()
                '_versioning' => [
                    'uid' => $displayUid,
                    'pid' => (int)$page['pid'],
                    't3ver_oid' => (int)($page['t3ver_oid'] ?? 0),
                    't3ver_wsid' => (int)($page['t3ver_wsid'] ?? 0),
                    't3ver_state' => (int)($page['t3ver_state'] ?? 0),
                ],
            ];

            // Get language overlay if language specified
            if ($pageRepository !== null) {
                $overlaidPage = $pageRepository->getPageOverlay($page, $languageUid);
                $translationUid = $this->getOverlayTranslationUid($overlaidPage);

                if ($translationUid !== null) {
                    // Apply overlay data
                    $pageData['title'] = $overlaidPage['title'] ?: $pageData['title'];
                    $pageData['nav_title'] = $overlaidPage['nav_title'] ?: $pageData['nav_title'];
                    $pageData['hidden'] = (bool)$overlaidPage['hidden'];
                    $pageData['_translated'] = true;
                    $pageData['_translationUid'] = $translationUid;
                } else {
                    $pageData['_translated'] = false;
                }
            }

            $pageTree[] = $pageData;
        }

        // Listing all siblings comes first, so a large first branch cannot use up the
        // budget of the ones after it. Subtrees are then filled smallest first, each
        // with an equal share of what is left, so what a small subtree does not need
        // goes to the larger ones that follow.
        $childCounts = $depth > 1 ? $this->countChildren(array_column($pageTree, 'uid')) : [];
        $order = array_keys($pageTree);
        usort($order, static fn(int $a, int $b): int => ($childCounts[$pageTree[$a]['uid']] ?? 0) <=> ($childCounts[$pageTree[$b]['uid']] ?? 0));

        $unexpanded = count($order);
        foreach ($order as $key) {
            $uid = $pageTree[$key]['uid'];
            $share = $depth > 1 ? intdiv($this->remainingPages, $unexpanded) : 0;
            $unexpanded--;

            if ($depth > 1 && ($childCounts[$uid] ?? 0) === 0) {
                continue;
            }

            if ($share > 0) {
                $pool = $this->remainingPages;
                $this->remainingPages = $share;
                $subpages = $this->getPageTree($uid, $depth - 1, $languageUid);
                $this->remainingPages = $pool - ($share - $this->remainingPages);
                $pageTree[$key]['subpages'] = $subpages;
                $pageTree[$key]['subpageCount'] = count($subpages) + ($this->omittedPages[$uid] ?? 0);
            } else {
                // Max depth or no budget left: count the subpages instead of listing them
                $pageTree[$key]['subpageCount'] = $this->countSubpages($uid);
                $this->truncated = $this->truncated || ($depth > 1 && $pageTree[$key]['subpageCount'] > 0);
            }
        }

        return $pageTree;
    }
    
    /**
     * Count the number of subpages for a page
     */
    protected function countSubpages(int $pageId): int
    {
        $queryBuilder = $this->createPageQueryBuilder();

        $query = $queryBuilder->count('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER))
            );
        $restriction = GeneralUtility::makeInstance(PageAccessService::class)->buildRecordRestriction($queryBuilder, 'pages');
        if ($restriction !== null) {
            $query->andWhere($restriction);
        }

        return (int)$query->executeQuery()->fetchOne();
    }
    

    /**
     * Collect the versioning rows of all pages in the tree, keyed by page uid
     *
     * @return array<int, array<string, int>>
     */
    protected function collectVersioningRows(array $pageTree): array
    {
        $rows = [];
        foreach ($pageTree as $page) {
            $rows[$page['uid']] = $page['_versioning'];
            if (!empty($page['subpages'])) {
                $rows += $this->collectVersioningRows($page['subpages']);
            }
        }
        return $rows;
    }

    /**
     * Put the resolved URLs into the tree
     *
     * @param array<int, array{frontend_url?: string, preview_url?: string}> $pageUrls Keyed by page uid
     */
    protected function assignPageUrls(array $pageTree, array $pageUrls): array
    {
        foreach ($pageTree as &$page) {
            $page['url'] = $pageUrls[$page['uid']]['frontend_url'] ?? null;
            $page['preview_url'] = $pageUrls[$page['uid']]['preview_url'] ?? null;
            unset($page['_versioning']);
            if (!empty($page['subpages'])) {
                $page['subpages'] = $this->assignPageUrls($page['subpages'], $pageUrls);
            }
        }
        unset($page);
        return $pageTree;
    }

    /**
     * Collect all page UIDs from the tree structure
     */
    protected function collectPageUids(array $pageTree): array
    {
        $uids = [];
        
        foreach ($pageTree as $page) {
            $uids[] = $page['uid'];
            
            if (!empty($page['subpages'])) {
                $uids = array_merge($uids, $this->collectPageUids($page['subpages']));
            }
        }
        
        return $uids;
    }
    
    /**
     * Get record counts for given page UIDs
     */
    protected function getRecordCounts(array $pageUids): array
    {
        if (empty($pageUids)) {
            return [];
        }
        
        $recordCounts = [];
        
        // Get accessible tables (exclude read-only system tables)
        $accessibleTables = $this->tableAccessService->getAccessibleTables(false);
        
        foreach ($accessibleTables as $table => $accessInfo) {
            // Skip pages table itself
            if ($table === 'pages') {
                continue;
            }
            
            $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
                ->getQueryBuilderForTable($table);
            
            // Only apply DeletedRestriction
            $queryBuilder->getRestrictions()
                ->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            
            // Count records grouped by pid
            $counts = $queryBuilder
                ->select('pid')
                ->addSelectLiteral('COUNT(*) AS count')
                ->from($table)
                ->where(
                    $queryBuilder->expr()->in(
                        'pid', 
                        $queryBuilder->createNamedParameter(
                            $pageUids, 
                            ArrayParameterType::INTEGER
                        )
                    )
                )
                ->groupBy('pid')
                ->executeQuery()
                ->fetchAllAssociative();
            
            // Store counts
            foreach ($counts as $row) {
                $pid = (int)$row['pid'];
                $count = (int)$row['count'];
                
                if (!isset($recordCounts[$pid])) {
                    $recordCounts[$pid] = [];
                }
                
                $recordCounts[$pid][$table] = $count;
            }
        }
        
        return $recordCounts;
    }

    /**
     * Storage hints of news plugins, one query for all pages
     *
     * @param int[] $pageIds
     * @return array<int, string> Hint per page uid, only for pages that have one
     */
    protected function getPluginStorageHints(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tt_content');

        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        // Match news plugins on both TYPO3 13 (CType=list, list_type=news_pi1)
        // and TYPO3 14 (CType=news_pi1).
        $newsPluginCondition = TableAccessService::hasPluginSubtypes()
            ? $queryBuilder->expr()->or(
                $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter('news_pi1')),
                $queryBuilder->expr()->and(
                    $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter('list')),
                    $queryBuilder->expr()->eq('list_type', $queryBuilder->createNamedParameter('news_pi1'))
                )
            )
            : $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter('news_pi1'));

        $plugins = $queryBuilder
            ->select('pid', 'pi_flexform')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($pageIds, ArrayParameterType::INTEGER)),
                $newsPluginCondition
            )
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();

        $hints = [];
        foreach ($plugins as $plugin) {
            if (!empty($plugin['pi_flexform'])
                && preg_match('/<field index="settings\.startingpoint">.*?<value[^>]*>(\d+)<\/value>/s', $plugin['pi_flexform'], $matches)
            ) {
                $pid = (int)$plugin['pid'];
                $hints[$pid] = ($hints[$pid] ?? '') . ' [news plugin → pid:' . (int)$matches[1] . ']';
            }
        }

        return $hints;
    }

    private function renderOmittedPages(int $parentUid, int $level): string
    {
        $omitted = $this->omittedPages[$parentUid] ?? 0;
        if ($omitted === 0) {
            return '';
        }
        // A restricted user's root view lists the mount roots, which are not the pages with pid 0
        $where = $parentUid === 0 && GeneralUtility::makeInstance(PageAccessService::class)->isRestricted()
            ? 'without a pid filter'
            : 'with pid ' . $parentUid;
        return str_repeat('  ', $level) . '- … ' . $omitted . ' more pages not listed (use ReadTable on "pages" ' . $where . ' to list them)' . PHP_EOL;
    }

    private function getTruncationHint(): string
    {
        $reasons = [];
        if ($this->depthCapped) {
            $reasons[] = 'depth is capped at ' . static::MAX_DEPTH . ' levels';
        }
        if ($this->truncated) {
            $reasons[] = 'at most ' . static::MAX_PAGES . ' pages are listed; pages whose subpages are not listed show their count, and left-out siblings are marked with "more pages"';
        }
        if ($reasons === []) {
            return '';
        }
        return '[TREE TRUNCATED: ' . implode('; ', $reasons) . '. Request a deeper startPage to see more.]' . "\n\n";
    }

    /**
     * Get human-readable doktype label
     */
    protected function getDoktypeLabel(int $doktype): string
    {
        return match ($doktype) {
            PageRepository::DOKTYPE_DEFAULT => 'Page',
            PageRepository::DOKTYPE_LINK => 'Link',
            PageRepository::DOKTYPE_SHORTCUT => 'Shortcut',
            PageRepository::DOKTYPE_BE_USER_SECTION => 'Backend Section',
            PageRepository::DOKTYPE_MOUNTPOINT => 'Mount Point',
            PageRepository::DOKTYPE_SPACER => 'Spacer',
            PageRepository::DOKTYPE_SYSFOLDER => 'System Folder',
            default => 'Unknown Type'
        };
    }

    /**
     * Which language the tree shows and how to reach the others; empty on single-language sites
     */
    protected function getLanguageHint(?int $languageUid): string
    {
        $isoCodes = $this->languageService->getAvailableIsoCodes();
        if (count($isoCodes) < 2) {
            return '';
        }
        $defaultIsoCode = $this->languageService->getDefaultIsoCode() ?? 'default';
        if ($languageUid === null || $languageUid === 0) {
            $others = array_values(array_diff($isoCodes, [$defaultIsoCode]));
            return '[LANGUAGE: ' . strtoupper($defaultIsoCode) . ' (default language). Translations: '
                . strtoupper(implode(', ', $others)) . ' — pass "language" to list their page uids.]' . "\n\n";
        }
        $isoCode = strtoupper($this->languageService->getIsoCodeFromUid($languageUid) ?? (string)$languageUid);
        return '[LANGUAGE: ' . $isoCode . '. Translated pages are listed under the uid of their ' . $isoCode
            . ' translation record — edit that uid. Untranslated pages show the ' . strtoupper($defaultIsoCode)
            . ' original; use WriteTable action "translate" to translate them.]' . "\n\n";
    }

    /**
     * Render the page tree as a text-based tree with indentation
     */
    protected function renderTextTree(array $pageTree, int $level = 0, ?int $languageUid = null, array $recordCounts = [], array $pluginHints = []): string
    {
        $result = '';
        $indent = str_repeat('  ', $level);
        
        foreach ($pageTree as $page) {
            $title = $page['nav_title'] ?: $page['title'];
            $hiddenMark = $page['hidden'] ? ' [HIDDEN]' : '';
            $doktypeLabel = $this->getDoktypeLabel($page['doktype']);
            
            // Start building the line: [uid] Title [Type]. In a language view the
            // translation record is the one to edit, so its uid is the primary one.
            $result .= $indent . '- [' . ($page['_translationUid'] ?? $page['uid']) . '] ' . $title . ' [' . $doktypeLabel . ']' . $hiddenMark;

            // Add translation status if language specified
            if ($languageUid !== null && $languageUid > 0) {
                $isoCode = strtoupper($this->languageService->getIsoCodeFromUid($languageUid) ?? (string)$languageUid);
                if (isset($page['_translationUid'])) {
                    $result .= ' [' . $isoCode . ' translation of page ' . $page['uid'] . ']';
                } else {
                    $defaultIsoCode = strtoupper($this->languageService->getDefaultIsoCode() ?? 'default');
                    $result .= ' [NOT TRANSLATED, ' . $defaultIsoCode . ' original]';
                }
            }

            // Add record counts if available
            if (!empty($recordCounts[$page['uid']])) {
                foreach ($recordCounts[$page['uid']] as $table => $count) {
                    $result .= ' [' . $table . ': ' . $count . ']';
                }
            }

            // Add URL if available
            if (!empty($page['url'])) {
                $result .= ' - ' . $page['url'];
            }
            if (!empty($page['preview_url'])) {
                $result .= ' (' . (empty($page['url']) ? 'not published yet, ' : '') . 'preview with unpublished changes: ' . $page['preview_url'] . ')';
            }
            
            // If the page has subpages but we've reached max depth, show the count
            if (empty($page['subpages']) && $page['subpageCount'] > 0) {
                $result .= ' (' . $page['subpageCount'] . ' subpages)';
            }
            
            // Add plugin hints if available
            if (!empty($pluginHints[$page['uid']])) {
                $result .= $pluginHints[$page['uid']];
            }
            
            $result .= PHP_EOL;
            
            if (!empty($page['subpages'])) {
                $result .= $this->renderTextTree($page['subpages'], $level + 1, $languageUid, $recordCounts, $pluginHints);
                $result .= $this->renderOmittedPages($page['uid'], $level + 1);
            }
        }
        
        return $result;
    }

}
