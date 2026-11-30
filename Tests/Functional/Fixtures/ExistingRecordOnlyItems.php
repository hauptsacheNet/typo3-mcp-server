<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Fixtures;

use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * itemsProcFunc that offers an extra item only for a record that already exists,
 * like extensions that offer a "keep the current value" option when editing.
 * Registered on a TCA column by the tests that need it.
 */
class ExistingRecordOnlyItems
{
    public const VALUE = '7';

    public function addItems(array &$params): void
    {
        $uid = $params['row']['uid'] ?? '';
        if (MathUtility::canBeInterpretedAsInteger($uid) && (int)$uid > 0) {
            $params['items'][] = ['label' => 'Only when editing', 'value' => self::VALUE];
        }
    }
}
