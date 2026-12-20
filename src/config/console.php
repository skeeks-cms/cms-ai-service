<?php

return [
    'controllerMap' => [
        'migrate' => [
            'migrationPath' => ['@skeeks/cms/ai/service/migrations'],
        ],
        // Files SkeekS AI kept in the CRM database → the executor (step З1в-7): import [--apply], verify.
        'cms-ai-files' => [
            'class' => \skeeks\cms\ai\service\console\FilesController::class,
        ],
    ],
];
