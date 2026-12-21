<?php

use skeeks\cms\ai\service\TaskToolProvider;

return [
    // The block «SkeekS AI» of the service card and the windows of the unit account (step У2-4).
    'bootstrap' => [\skeeks\cms\ai\service\UnitCrmBootstrap::class],
    'params' => [
        'cmsMcp' => ['toolProviders' => ['cms-ai-service' => TaskToolProvider::class]],
    ],
];
