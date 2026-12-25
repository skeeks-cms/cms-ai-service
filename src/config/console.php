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
        // Units of runs and unit accounts (steps У2-1, У2-2, У2-4): recalc [--apply] [--all], check, maintain, deal-type.
        'cms-ai-units' => [
            'class' => \skeeks\cms\ai\service\console\UnitsController::class,
        ],
        // SkeekS AI for clients (step К1-1): open-type [--apply], status.
        'cms-ai-client' => [
            'class' => \skeeks\cms\ai\service\console\ClientsController::class,
        ],
        // The set of skills a project's site is made with (docs/site-sets.md): show <project>, choose <project> <set>.
        'cms-ai-site-set' => [
            'class' => \skeeks\cms\ai\service\console\SiteSetsController::class,
        ],
    ],
];
