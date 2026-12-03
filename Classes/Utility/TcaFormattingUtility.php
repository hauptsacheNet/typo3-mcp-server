<?php

declare(strict_types=1);

namespace Hn\McpServer\Utility;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use Hn\McpServer\Service\DateTimeFieldService;
use Hn\McpServer\Service\DisplayConditionService;
use Hn\McpServer\Service\SelectItemResolver;
use Hn\McpServer\Service\TableAccessService;
use Hn\McpServer\Service\LanguageService as McpLanguageService;

/**
 * Utility for formatting TCA and FlexForm information
 */
class TcaFormattingUtility
{

    /**
     * Add field details inline for TCA or FlexForm configuration
     *
     * @param string &$result The result string to append to
     * @param array $config The field configuration
     * @param string $fieldName Optional field name for special handling
     * @param string $table Optional table name for authMode filtering
     * @param int|null $pid Optional page id for TSconfig context (filters select items via FormDataCompiler)
     * @param string|array|null $displayCond The field's displayCond: a required field is only required when it is shown
     */
    public static function addFieldDetailsInline(string &$result, $config, string $fieldName = '', string $table = '', ?int $pid = null, string|array|null $displayCond = null): void
    {
        // Get the field type
        $type = $config['type'] ?? '';
        
        // Add field details based on type
        switch ($type) {
            case 'input':
                if (isset($config['size'])) {
                    $result .= " [size: " . $config['size'] . "]";
                }
                if (isset($config['max'])) {
                    $result .= " [max: " . $config['max'] . "]";
                }
                
                // Check for typolink support via softref
                if (isset($config['softref']) && strpos($config['softref'], 'typolink_tag') !== false) {
                    $result .= " [Supports typolinks - Examples: t3://page?uid=123 for pages, t3://record?identifier=table&uid=456 for records, t3://file?uid=789 for files, https://example.com for external URLs, mailto:email@example.com for emails]";
                }
                break;
                
            case 'text':
                if (isset($config['cols'])) {
                    $result .= " [cols: " . $config['cols'] . "]";
                }
                if (isset($config['rows'])) {
                    $result .= " [rows: " . $config['rows'] . "]";
                }
                
                // Check for richtext enabled
                if (isset($config['enableRichtext']) && $config['enableRichtext']) {
                    $result .= " [Richtext/HTML]";
                }
                
                // Check for typolink support via softref
                if (isset($config['softref']) && strpos($config['softref'], 'typolink_tag') !== false) {
                    $result .= " [Supports typolinks - Examples: t3://page?uid=123 for pages, t3://record?identifier=table&uid=456 for records, t3://file?uid=789 for files, https://example.com for external URLs, mailto:email@example.com for emails]";
                }
                break;
                
            case 'datetime':
                $dateTimeService = GeneralUtility::makeInstance(DateTimeFieldService::class);
                $dateTimeSettings = $dateTimeService->getSettingsFromConfig($config);
                if ($dateTimeSettings !== null) {
                    $result .= " [format: " . $dateTimeSettings['format'] . " - write as "
                        . $dateTimeService->describeExpectedInput($dateTimeSettings) . "]";
                }
                break;

            case 'check':
                if (isset($config['default'])) {
                    $result .= " [Default: " . $config['default'] . "]";
                }
                break;
                
            case 'select':
                // Add renderType if available
                if (isset($config['renderType'])) {
                    $result .= " [renderType: " . $config['renderType'] . "]";
                }

                // Add foreign table and MM information
                if (isset($config['foreign_table'])) {
                    $result .= " [foreign table: " . $config['foreign_table'] . "]";
                }
                if (isset($config['MM'])) {
                    $result .= " [MM table: " . $config['MM'] . "]";
                }

                // Resolve select options using FormDataCompiler (handles static items, foreign_table, itemsProcFunc, TSconfig).
                // Pass the pid context so TSconfig defined on real pages (rootline) is applied — vanillaUid=0 misses it.
                $resolved = null;
                if (!empty($table) && !empty($fieldName)) {
                    $resolver = GeneralUtility::makeInstance(SelectItemResolver::class);
                    $resolverPid = GeneralUtility::makeInstance(TableAccessService::class)->resolveTSconfigPid($pid);
                    $resolved = $resolver->resolveSelectItems($table, $fieldName, ['pid' => $resolverPid]);
                }

                if ($resolved !== null && !empty($resolved['values'])) {
                    // Use dynamically resolved items
                    $hasAuthMode = !empty($config['authMode']);
                    $beUser = $GLOBALS['BE_USER'] ?? null;
                    $isAdmin = $beUser && $beUser->isAdmin();

                    // tt_content.CType also honours TCEMAIN.disableCTypes, which
                    // FormDataCompiler doesn't apply.
                    $disabledCTypes = self::getDisabledCTypes($table, $fieldName, $resolverPid ?? 0);

                    $options = [];
                    foreach ($resolved['values'] as $value) {
                        // Filter by authMode for non-admin users
                        if ($hasAuthMode && !$isAdmin && $beUser) {
                            if (!$beUser->checkAuthMode($table, $fieldName, $value)) {
                                continue;
                            }
                        }

                        if (in_array((string)$value, $disabledCTypes, true)) {
                            continue;
                        }

                        $label = $resolved['labels'][$value] ?? '';
                        if ($label) {
                            $translatedLabel = TableAccessService::translateLabel($label);
                            $options[] = $value . " (" . $translatedLabel . ")";
                        }
                    }

                    if (!empty($options)) {
                        $result .= " [Options: " . implode(', ', $options) . "]";
                    }
                } elseif (isset($config['items']) && is_array($config['items'])) {
                    // Fallback: use static TCA items
                    $tableAccessService = GeneralUtility::makeInstance(TableAccessService::class);
                    $parsed = $tableAccessService->parseSelectItems($config['items'], false);

                    $hasAuthMode = !empty($config['authMode']);
                    $beUser = $GLOBALS['BE_USER'] ?? null;
                    $isAdmin = $beUser && $beUser->isAdmin();
                    $disabledCTypes = self::getDisabledCTypes($table, $fieldName, $tableAccessService->resolveTSconfigPid($pid));

                    $options = [];
                    foreach ($parsed['values'] as $value) {
                        if ($value === '--div--') {
                            continue;
                        }
                        if ($hasAuthMode && !$isAdmin && $beUser && !empty($table) && !empty($fieldName)) {
                            if (!$beUser->checkAuthMode($table, $fieldName, $value)) {
                                continue;
                            }
                        }
                        if (in_array((string)$value, $disabledCTypes, true)) {
                            continue;
                        }
                        $label = $parsed['labels'][$value] ?? '';
                        if ($label) {
                            $translatedLabel = TableAccessService::translateLabel($label);
                            $options[] = $value . " (" . $translatedLabel . ")";
                        }
                    }

                    if (!empty($options)) {
                        $result .= " [Options: " . implode(', ', $options) . "]";
                    }
                }
                
                // Special handling for sys_language_uid field
                if ($fieldName === 'sys_language_uid') {
                    // Add note about ISO code support
                    $languageService = GeneralUtility::makeInstance(McpLanguageService::class);
                    $isoCodes = $languageService->getAvailableIsoCodes();
                    
                    if (!empty($isoCodes)) {
                        $result .= " [ISO codes accepted: " . implode(', ', $isoCodes) . "]";
                        $result .= " (Use ISO codes like 'de' instead of numeric IDs in WriteTable tool)";
                    }
                }
                break;
                
            case 'group':
                // Add allowed table if available
                if (isset($config['allowed'])) {
                    $result .= " [allowed: " . $config['allowed'] . "]";
                    // ReadTable returns the same notation, so a value read can be written back
                    $allowedTables = GeneralUtility::trimExplode(',', (string)$config['allowed'], true);
                    $singleTable = count($allowedTables) === 1 && $allowedTables[0] !== '*';
                    if ((int)($config['maxitems'] ?? 0) === 1) {
                        $result .= $singleTable ? " (a uid)" : " (a \"<table>_<uid>\" value, e.g. \"pages_12\")";
                    } else {
                        $result .= $singleTable ? " (list of uids)" : " (list of \"<table>_<uid>\" values, e.g. \"pages_12\")";
                    }
                }
                break;
                
            case 'inline':
            case 'file':
                $foreignTable = $config['foreign_table'] ?? '';
                if (empty($foreignTable)) {
                    break;
                }

                $tableAccessService = GeneralUtility::makeInstance(TableAccessService::class);
                $isHiddenTable = $tableAccessService->isEmbeddedChildTable($foreignTable);

                if ($isHiddenTable) {
                    // Embedded relation: LLM writes array of record objects
                    $result .= " [embedded records from " . $foreignTable . " - write as: [";
                    $result .= self::generateMiniExample($foreignTable);
                    $result .= "]. Use GetTableSchema on " . $foreignTable . " for all fields.]";
                    if ($tableAccessService->canAccessField($foreignTable, 'crop', '', $pid)) {
                        $result .= self::formatCropVariants($config, $foreignTable);
                    }
                } else {
                    // Independent relation: LLM writes array of UIDs
                    $result .= " [relation to " . $foreignTable . " - write as array of UIDs, e.g. [12, 34]]";
                }
                break;
                
            case 'flex':
                // TYPO3 13: surface ds_pointerField configuration if present.
                // Removed in TYPO3 14; schemas use columnsOverrides instead.
                if (isset($config['ds_pointerField'])) {
                    $result .= " [ds_pointerField: " . $config['ds_pointerField'] . "]";
                }
                break;


            case 'language':
                // Special handling for language type fields (TYPO3 11.2+)
                // Add note about ISO code support
                $languageService = GeneralUtility::makeInstance(McpLanguageService::class);
                $isoCodes = $languageService->getAvailableIsoCodes();
                
                if (!empty($isoCodes)) {
                    $result .= " [ISO codes accepted: " . implode(', ', $isoCodes) . "]";
                    $result .= " (Use ISO codes like 'de' instead of numeric IDs in WriteTable tool)";
                }
                break;
        }
        
        $minItems = (int)($config['minitems'] ?? 0);
        $maxItems = (int)($config['maxitems'] ?? 0);
        $isRequired = !empty($config['required'])
            || $minItems > 0
            || in_array('required', GeneralUtility::trimExplode(',', (string)($config['eval'] ?? ''), true), true);
        if ($isRequired) {
            $result .= self::formatRequiredMarker($displayCond);
        }
        if (in_array($type, ['inline', 'file', 'group', 'select', 'category', 'folder'], true)) {
            if ($minItems > 0) {
                $result .= " [minitems: " . $minItems . "]";
            }
            if ($maxItems > 0) {
                $result .= " [maxitems: " . $maxItems . "]";
            }
        }
        
        // Add default value if set
        if (isset($config['default']) && $type !== 'check') {
            $result .= " [Default: " . $config['default'] . "]";
        }
    }

    /**
     * "[Required]", or "[Required when <condition>]" for a field the backend form
     * only shows under a condition (WriteTable checks it only then as well)
     */
    protected static function formatRequiredMarker(string|array|null $displayCond): string
    {
        if ($displayCond === null || $displayCond === '' || $displayCond === []) {
            return " [Required]";
        }
        $condition = GeneralUtility::makeInstance(DisplayConditionService::class)->describe($displayCond);
        if ($condition === '') {
            return " [Required]";
        }
        return $condition === null ? " [Required when shown]" : " [Required when " . $condition . "]";
    }

    /**
     * Resolve TCEMAIN.table.tt_content.disableCTypes for tt_content.CType.
     * FormDataCompiler doesn't apply this — it's read by the New Content Element
     * Wizard — so callers must filter manually to match what TYPO3 would show.
     */
    protected static function getDisabledCTypes(string $table, string $fieldName, int $pid): array
    {
        if ($table !== 'tt_content' || $fieldName !== 'CType') {
            return [];
        }
        $TSconfig = BackendUtility::getPagesTSconfig($pid);
        $disableCTypes = $TSconfig['TCEMAIN.']['table.']['tt_content.']['disableCTypes'] ?? '';
        if (empty($disableCTypes)) {
            return [];
        }
        return GeneralUtility::trimExplode(',', $disableCTypes, true);
    }

    /**
     * The variants usually live on the parent field (overrideChildTca of the crop column), not in the
     * sys_file_reference schema. Like ImageManipulationElement, merge them over the child table's own
     * config and skip disabled entries. Ratio keys have dots replaced by underscores, as in Ratio::prepareAspectRatioId().
     */
    protected static function formatCropVariants(array $config, string $foreignTable): string
    {
        $variants = array_replace_recursive(
            $GLOBALS['TCA'][$foreignTable]['columns']['crop']['config']['cropVariants'] ?? [],
            $config['overrideChildTca']['columns']['crop']['config']['cropVariants'] ?? [],
        );

        $parts = [];
        foreach ($variants as $variantName => $variant) {
            if (!empty($variant['disabled'])) {
                continue;
            }
            $ratios = [];
            foreach ($variant['allowedAspectRatios'] ?? [] as $ratioKey => $ratio) {
                if (!empty($ratio['disabled'])) {
                    continue;
                }
                $value = (float)($ratio['value'] ?? 0);
                $ratios[] = '"' . str_replace('.', '_', (string)$ratioKey) . '"' . ($value === 0.0 ? ' (free)' : '=' . round($value, 4));
            }
            if ($ratios !== []) {
                $parts[] = $variantName . ' (ratios: ' . implode(', ', $ratios) . ')';
            }
        }
        if ($parts === []) {
            return '';
        }

        return ' [crop variants, set per reference in "crop" as {"<variant>": {"cropArea": {"x", "y", "width", "height"} as fractions 0 to 1, "selectedRatio": "<ratio key>"}}: '
            . implode('; ', $parts) . ']';
    }

    /**
     * Generate a mini example object from a table's accessible fields.
     * Shows a few key user-editable fields to give the LLM a sense of the record structure.
     */
    protected static function generateMiniExample(string $foreignTable): string
    {
        $foreignTCA = $GLOBALS['TCA'][$foreignTable] ?? [];
        $columns = $foreignTCA['columns'] ?? [];

        // System/auto-managed fields to skip in the example
        $skipFields = [
            'pid', 'tstamp', 'crdate', 'deleted', 'hidden', 'sorting', 'sorting_foreign',
            'uid_foreign', 'tablenames', 'fieldname',
            'sys_language_uid', 'l10n_parent', 'l10n_diffsource', 'l10n_state',
            't3ver_oid', 't3ver_wsid', 't3ver_state', 't3_origuid',
        ];

        $exampleFields = [];
        $tableAccessService = GeneralUtility::makeInstance(TableAccessService::class);

        foreach ($columns as $fieldName => $fieldConfig) {
            if (in_array($fieldName, $skipFields, true)) {
                continue;
            }

            if (!$tableAccessService->canAccessField($foreignTable, $fieldName)) {
                continue;
            }

            $fieldType = $fieldConfig['config']['type'] ?? '';

            // Generate a placeholder value based on field type
            switch ($fieldType) {
                case 'input':
                case 'text':
                case 'link':
                case 'email':
                case 'slug':
                    $exampleFields[$fieldName] = '...';
                    break;
                case 'number':
                case 'group':
                    $exampleFields[$fieldName] = '0';
                    break;
                case 'check':
                    $exampleFields[$fieldName] = '0';
                    break;
                default:
                    // Skip complex types (imageManipulation, flex, etc.) in the mini example
                    continue 2;
            }

            // Limit to a few fields to keep it concise
            if (count($exampleFields) >= 4) {
                break;
            }
        }

        if (empty($exampleFields)) {
            return '{}';
        }

        $parts = [];
        foreach ($exampleFields as $name => $placeholder) {
            if ($placeholder === '0') {
                $parts[] = '"' . $name . '": ' . $placeholder;
            } else {
                $parts[] = '"' . $name . '": "' . $placeholder . '"';
            }
        }

        return '{' . implode(', ', $parts) . '}';
    }
}
