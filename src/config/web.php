<?php

use skeeks\cms\ai\service\TaskToolProvider;

return [
    'params' => [
        'cmsMcp' => ['toolProviders' => ['cms-ai-service' => TaskToolProvider::class]],
    ],
];
