<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Backend User Section Login',
    'description' => 'Shows a login prompt instead of a 403 error for Backend User Section pages, allowing backend users to authenticate from the frontend.',
    'category' => 'fe',
    'state' => 'stable',
    'author' => 'b13 GmbH',
    'author_email' => 'typo3@b13.com',
    'author_company' => 'b13 GmbH',
    'version' => '1.0.0',
    'constraints' => [
        'depends' => [
            'typo3' => '12.4.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
