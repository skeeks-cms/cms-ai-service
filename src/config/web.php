<?php

use skeeks\cms\ai\service\TaskToolProvider;

$config = [
    // The block «SkeekS AI» of the service card and the windows of the unit account (step У2-4).
    'bootstrap' => [\skeeks\cms\ai\service\UnitCrmBootstrap::class],
    // The sections of units: always registered (the journal of a service card is one of them), they answer 404 by
    // themselves without params cmsAi.units.
    'modules' => [
        'cmsAiService' => ['class' => \skeeks\cms\ai\service\AiServiceModule::class],
    ],
    'params' => [
        'cmsMcp' => ['toolProviders' => ['cms-ai-service' => TaskToolProvider::class]],
    ],
];

// «Услуги» → «SkeekS AI»: only where the project set up units.
if (!empty($params['cmsAi']['units'])) {
    $config['components']['backendAdmin']['menu']['data']['project']['items']['skeeks-ai-units'] = [
        'label' => 'SkeekS AI',
        // After the hosting sections of the group (100, the default), before the project's own ones with a greater priority.
        'priority' => 105,
        'url' => ['cmsAiService/admin-ai-unit-account'],
    ];
}

// The interface of the chat for clients (step К1-2): only where the project has clients on; the address does not exist otherwise.
if (($params['cmsAi']['client']['enabled'] ?? false) === true) {
    $config['controllerMap']['ai-client'] = \skeeks\cms\ai\service\controllers\ClientApiController::class;
    $config['components']['urlManager']['rules']['ai-client/<op:[a-z-]+>'] = 'ai-client/index';
    // «Подтвердить телефон»: a page of the CRM for a person of the chat who has signed in without a telephone.
    $config['controllerMap']['ai-phone'] = \skeeks\cms\ai\service\controllers\ClientPhoneController::class;
    $config['components']['urlManager']['rules']['ai-phone'] = 'ai-phone/index';
    $config['components']['urlManager']['rules']['ai-phone/<action:send|check>'] = 'ai-phone/<action>';
}

return $config;
