<?php

declare(strict_types=1);

namespace Hn\McpServer\Service;

use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\OrderedProviderList;
use TYPO3\CMS\Backend\Form\FormDataProvider\TcaInputPlaceholders;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Resolves the full list of select field items using TYPO3's FormDataCompiler.
 *
 * This runs the same pipeline as the backend FormEngine, including:
 * - Static TCA items
 * - foreign_table items
 * - itemsProcFunc / itemsProcessors callbacks
 * - TSconfig addItems / removeItems / keepItems
 * - authMode filtering
 * - Language and doktype restrictions
 */
class SelectItemResolver
{
    /**
     * Runtime cache for compiled form data, keyed by "table:pid"
     * @var array<string, array>
     */
    private array $cache = [];

    /**
     * Resolve the fully processed list of select items for a field.
     *
     * @param string $table Table name
     * @param string $field Field name
     * @param array $record Record context (used for pid resolution and itemsProcFunc context).
     *                      For updates: merge existing DB record with submitted data.
     *                      For creates: submitted data with pid.
     *                      For schema display: empty array (pid defaults to 0).
     * @param int|null $existingUid Uid of the stored record the values belong to: the form
     *                      is then compiled as when editing that record (command "edit"), so
     *                      an itemsProcFunc sees its uid. Null compiles a new record.
     * @return array|null Array with 'values' and 'labels' keys, or null on failure
     */
    public function resolveSelectItems(string $table, string $field, array $record = [], ?int $existingUid = null): ?array
    {
        if (empty($table) || empty($field)) {
            return null;
        }

        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$field]['config'] ?? null;
        if (!$fieldConfig || ($fieldConfig['type'] ?? '') !== 'select') {
            return null;
        }

        try {
            $formData = $this->compileFormData($table, $record, $existingUid);
        } catch (\Throwable $e) {
            // FormDataCompiler can fail for various reasons (missing DB records, etc.)
            // Return null to signal callers to use their fallback logic
            return null;
        }

        $items = $formData['processedTca']['columns'][$field]['config']['items'] ?? null;
        if (!is_array($items)) {
            // The form was to show the field but dropped it: FormEngine may remove
            // a select without selectable items (TcaColumnsRemoveEmptyRelations in
            // TYPO3 14.3).
            // That is an empty item list, not a failure to resolve, e.g. the colPos
            // of a b13/container child whose column the container grid lacks.
            if (in_array($field, $formData['columnsToProcess'] ?? [], true)
                && !isset($formData['processedTca']['columns'][$field])
            ) {
                return ['values' => [], 'labels' => []];
            }
            return null;
        }

        return $this->parseItems($items);
    }

    /**
     * Compile form data using TYPO3's FormDataCompiler.
     *
     * The record's field values are fed into the compiler as "defaultValues"
     * (the same mechanism the backend uses for &defVals[...] when opening a new
     * record). DatabaseRowInitializeNew copies these into the databaseRow, which
     * is what itemsProcFunc callbacks receive as $parameters['row']. Without this,
     * dynamic select fields whose items depend on sibling field values cannot be
     * resolved — e.g. b13/container's tt_content.colPos itemsProcFunc reads
     * tx_container_parent (and the current colPos) off the row to expose the
     * container's grid columns.
     *
     * @param string $table Table name
     * @param array $record Record context for databaseRow and pid resolution
     * @param int|null $existingUid Stored record to compile an "edit" form for, see resolveSelectItems()
     * @return array The compiled form data
     */
    private function compileFormData(string $table, array $record, ?int $existingUid = null): array
    {
        $pid = (int)($record['pid'] ?? 0);
        $rowValues = $this->extractRowValues($table, $record);
        if ($existingUid !== null && $existingUid <= 0) {
            throw new \InvalidArgumentException('An existing record needs a uid', 1764460800);
        }

        // The cache must key on the full record context, not just table:pid:
        // itemsProcFunc results can differ for two records on the same page
        // (e.g. depending on tx_container_parent or CType), so a table:pid key
        // would hand back a stale item list for a different record.
        $cacheKey = $table . ':' . $pid . ':' . ($existingUid ?? 'new') . ':' . md5(serialize($rowValues));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $request = $this->createMinimalServerRequest($pid);

        // The regular record pipeline, minus TcaInputPlaceholders: placeholder
        // values are irrelevant for select items, and resolving them on a blank
        // "new" record can fail. sys_file_metadata.title has the placeholder
        // __row|file|name; the core drops the empty "file" relation from the
        // processed TCA and then casts its array value to a string ("Array to
        // string conversion"). TcaColumnsProcessPlaceholders stays active, so the
        // columns the active type's placeholders reference are still processed.
        $providers = $GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['formDataGroup']['tcaDatabaseRecord'];
        $providers[TcaInputPlaceholders::class]['disabled'] = true;
        $formDataGroup = GeneralUtility::makeInstance(OrderedProviderList::class);
        $formDataGroup->setProviderList($providers);
        $formDataCompiler = GeneralUtility::makeInstance(FormDataCompiler::class);

        $input = [
            'request' => $request,
            'tableName' => $table,
            'vanillaUid' => $pid,
            'command' => 'new',
            // FormEngine seeds these into the databaseRow (the &defVals mechanism).
            // Empty when no record context is given (e.g. schema display), which
            // makes this a plain blank "new" record exactly as before.
            'defaultValues' => $rowValues === [] ? [] : [$table => $rowValues],
        ];
        if ($existingUid !== null) {
            // Edit the stored record with the given values: DatabaseEditRow keeps a
            // databaseRow that is already set instead of loading it again.
            $input['vanillaUid'] = $existingUid;
            $input['command'] = 'edit';
            $input['databaseRow'] = ['uid' => $existingUid, 'pid' => $pid] + $rowValues;
            unset($input['defaultValues']);
        }

        // Because we seed the record's own field values (above), FormEngine would
        // otherwise echo any seeded select value back as a "[ invalid value ]"
        // pseudo-item (TcaSelectItems::addInvalidItemsFromDatabase) so the backend
        // form does not silently drop an out-of-range stored value. For *validation*
        // that is exactly wrong: it would make every submitted value resolve as
        // "allowed". We want the canonical item set, so suppress that affordance.
        $restoreTca = $this->disableNoMatchingValueElement($table);
        try {
            $result = $formDataCompiler->compile($input, $formDataGroup);
        } finally {
            $restoreTca();
        }
        $this->cache[$cacheKey] = $result;

        return $result;
    }

    /**
     * Temporarily set disableNoMatchingValueElement on every select column of the
     * table so the compiler does not add the seeded value back as an invalid
     * pseudo-item. Returns a restore closure to revert the TCA afterwards.
     *
     * @return callable(): void
     */
    private function disableNoMatchingValueElement(string $table): callable
    {
        $columns = &$GLOBALS['TCA'][$table]['columns'];
        if (!is_array($columns)) {
            return static function (): void {};
        }

        $originals = [];
        foreach ($columns as $fieldName => $fieldConfig) {
            if (($fieldConfig['config']['type'] ?? '') !== 'select') {
                continue;
            }
            $originals[$fieldName] = $columns[$fieldName]['config']['disableNoMatchingValueElement'] ?? null;
            $columns[$fieldName]['config']['disableNoMatchingValueElement'] = true;
        }

        return static function () use ($table, $originals): void {
            foreach ($originals as $fieldName => $original) {
                if ($original === null) {
                    unset($GLOBALS['TCA'][$table]['columns'][$fieldName]['config']['disableNoMatchingValueElement']);
                } else {
                    $GLOBALS['TCA'][$table]['columns'][$fieldName]['config']['disableNoMatchingValueElement'] = $original;
                }
            }
        };
    }

    /**
     * Reduce the record context to the scalar field values to seed into the form's
     * databaseRow, so itemsProcFunc callbacks see the record they are resolving for.
     * Non-scalar values (inline/file collections, etc.) and the pid (handled
     * separately via vanillaUid) are dropped: they are never itemsProcFunc inputs
     * and could trip up the compiler pipeline.
     *
     * @param string $table Table name
     * @param array $record Record context
     * @return array<string, scalar> Field name => value
     */
    private function extractRowValues(string $table, array $record): array
    {
        $columns = $GLOBALS['TCA'][$table]['columns'] ?? [];
        $rowValues = [];
        foreach ($record as $fieldName => $value) {
            if ($fieldName === 'pid') {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            if (!isset($columns[$fieldName])) {
                continue;
            }
            $rowValues[$fieldName] = $value;
        }

        return $rowValues;
    }

    /**
     * Create a minimal PSR-7 ServerRequest with site context for TSconfig resolution.
     */
    public function createMinimalServerRequest(int $pid): \Psr\Http\Message\ServerRequestInterface
    {
        $serverParams = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'localhost',
            'HTTPS' => 'off',
            'SERVER_PORT' => 80,
        ];

        $request = new ServerRequest('http://localhost/', 'GET', 'php://input', [], $serverParams);

        // Try to attach site context for proper TSconfig resolution
        try {
            $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
            $site = $siteFinder->getSiteByPageId($pid);
            $request = $request->withAttribute('site', $site);
            $request = $request->withAttribute('language', $site->getDefaultLanguage());
        } catch (\Throwable $e) {
            // No site found for this pid — proceed without site context.
            // TSconfig resolution will still work for global TSconfig.
        }

        $normalizedParams = NormalizedParams::createFromServerParams($serverParams);
        $request = $request->withAttribute('normalizedParams', $normalizedParams);

        return $request;
    }

    /**
     * Parse resolved items into the values/labels structure.
     *
     * @param array $items Resolved items from FormDataCompiler
     * @return array Array with 'values' and 'labels' keys
     */
    private function parseItems(array $items): array
    {
        $result = [
            'values' => [],
            'labels' => [],
        ];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $value = $item['value'] ?? ($item[1] ?? '');
            $label = $item['label'] ?? ($item[0] ?? '');

            // Skip dividers
            if ((string)$value === '--div--') {
                continue;
            }

            $stringValue = (string)$value;
            if ($stringValue !== '') {
                $result['values'][] = $stringValue;
                $result['labels'][$stringValue] = $label;
            }
        }

        return $result;
    }
}
