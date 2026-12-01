<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

// Embedded children with a required field below a page: they are stored on the
// page itself, so its own TSconfig applies to them, not that of its parent page.
ExtensionManagementUtility::addTCAcolumns('pages', [
    'tx_testrequiredfields_slides' => [
        'label' => 'Slides',
        'config' => [
            'type' => 'inline',
            'foreign_table' => 'tx_testrequiredfields_slide',
            'foreign_field' => 'parent_uid',
        ],
    ],
]);
ExtensionManagementUtility::addToAllTCAtypes('pages', 'tx_testrequiredfields_slides');
