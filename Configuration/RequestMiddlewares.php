<?php

return [
    'frontend' => [
        'b13/backend-user-section-login/guard' => [
            'target' => \B13\BackendUserSectionLogin\Middleware\BackendUserSectionGuard::class,
            'after' => [
                'typo3/cms-frontend/page-resolver',
                'typo3/cms-frontend/backend-user-authentication',
                'typo3/cms-frontend/authentication',
                'typo3/cms-frontend/page-argument-validator',
            ],
            'before' => [
                // v13: TypoScriptFrontendInitialization calls PageInformationFactory
                'typo3/cms-frontend/tsfe',
                // v14: tsfe is removed, PrepareTypoScriptFrontendRendering takes its role
                'typo3/cms-frontend/prepare-tsfe-rendering',
            ],
        ],
    ],
];
