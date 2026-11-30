<?php

declare(strict_types=1);

/**
 * Required time fields stored as seconds since midnight. In the nullable one
 * NULL is "no time" and 0 is midnight; in the other one 0 is "no time".
 */
return [
    'ctrl' => [
        'title' => 'Test opening hours',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'versioningWS' => true,
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'title' => [
            'label' => 'Title',
            'config' => [
                'type' => 'input',
            ],
        ],
        'opens_at' => [
            'label' => 'Opens at',
            'config' => [
                'type' => 'datetime',
                'format' => 'time',
                'nullable' => true,
                'required' => true,
            ],
        ],
        'closes_at' => [
            'label' => 'Closes at',
            'config' => [
                'type' => 'datetime',
                'format' => 'time',
                'required' => true,
            ],
        ],
    ],
    'types' => [
        0 => [
            'showitem' => 'title, opens_at, closes_at',
        ],
    ],
];
