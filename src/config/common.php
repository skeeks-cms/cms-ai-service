<?php
/**
 * SkeekS AI service: rights, the run job type and its queue, tool rights, the unit account as a resource of a CRM service
 * and its scheduled burn and warnings (web and console).
 * Project values come from params cmsAi (AiAccess); without the executor address no job type
 * and no queue are registered, so a site without SkeekS AI gets no extra worker channel.
 *
 * @var array $params
 */

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteHandovers;
use skeeks\cms\ai\service\SiteHandoverSource;
use skeeks\cms\ai\service\SiteLife;
use skeeks\cms\ai\service\SitePaid;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\ai\service\SiteTalkJobHandler;
use skeeks\cms\ai\service\CrmLinkKind;
use skeeks\cms\ai\service\EngineCheck;
use skeeks\cms\ai\service\EngineCheckJobHandler;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\StorageJobHandler;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\TargetKeysJobHandler;
use skeeks\cms\ai\service\TaskToolProvider;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitDealResourceProvider;
use skeeks\cms\ai\service\UnitJobHandler;
use skeeks\cms\ai\service\UnitMaintenance;

$config = [
    // Bills of sites made by requests (SitePaid): payments are stored by the web, by jobs and by the console.
    'bootstrap' => [SitePaid::class],
    // Yii Config gives the params group to config files only: carry cmsAi into Yii::$app->params.
    // cmsAiLinks.kinds — records a project can be linked to (ProjectLinks): the CRM's own here, another package adds its kind
    // in params of its config; `false` in the project's params takes one away.
    // cmsAiTargets.kinds — sites a project can manage (ProjectTargets): none here, the package of the sites adds its kind.
    'params' => ['cmsAi' => $params['cmsAi'] ?? [], 'cmsAiTargets' => ['kinds' => $params['cmsAiTargets']['kinds'] ?? []], 'cmsAiLinks' => ['kinds' => ($params['cmsAiLinks']['kinds'] ?? []) + CrmLinkKind::config()]],
    'components' => [
        // Rights of SkeekS AI: rbac/init creates them and gives them to administrators.
        'authManager' => [
            'config' => AiAccess::rbacConfig($params ?? []),
        ],
        // The executor's tools of this package: only for employees with the SkeekS AI right.
        'cmsMcp' => [
            'toolPermissions' => array_fill_keys(TaskToolProvider::TOOLS, AiAccess::PERMISSION),
        ],
        // The unit account of a SkeekS AI service as a resource of the service («Сделка как услуга»; step У2-4).
        'dealAccess' => [
            'resourceProviders' => [
                UnitCrm::RESOURCE => ['class' => UnitDealResourceProvider::class],
            ],
        ],
        // Warnings of a unit account to the employee of the service (UnitMaintenance), once per term each.
        'notifications' => [
            'kinds' => [
                UnitMaintenance::KIND_LOW => ['name' => 'SkeekS AI: заканчиваются юниты услуги', 'category' => 'finance', 'importance' => 1, 'audience' => 'worker'],
                UnitMaintenance::KIND_EXPIRING => ['name' => 'SkeekS AI: заканчивается срок услуги', 'category' => 'finance', 'importance' => 1, 'audience' => 'worker'],
            ],
        ],
    ],
];

// «Передать клиенту»: the ready site of a deal is one more thing the common window «Отправить клиенту» sends. Only beside a version that knows such things.
if (interface_exists(\skeeks\cms\communication\send\SendWindowInterface::class)) {
    $config['components']['communication']['sendables'][SiteHandovers::TYPE] = SiteHandoverSource::class;
}

// The burn of terms that are over and the warnings of unit accounts (UnitMaintenance): only where the project set up
// units (params cmsAi.units), installation-wide, one at a time, on maintenance.
if (!empty($params['cmsAi']['units'])) {
    $config['components']['jobRegistry']['types'][UnitMaintenance::JOB_TYPE] = [
        'type' => UnitMaintenance::JOB_TYPE, 'handler' => UnitJobHandler::class, 'queue' => 'maintenance',
        'title' => 'Юниты SkeekS AI: сгорание и предупреждения', 'maxAttempts' => 1, 'idempotent' => true,
        'timeout' => 600, 'leaseSeconds' => 120, 'overlapPolicy' => 'skip',
        'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
        'resourceKey' => static function () { return 'cms-ai:units'; },
        'dedupKey' => static function () { return UnitMaintenance::JOB_TYPE; },
    ];
    if (class_exists(\skeeks\cms\agent\CmsAgentComponent::class)) {
        $config['components']['cmsAgent']['jobs'][UnitMaintenance::JOB_TYPE] = [
            'jobType' => UnitMaintenance::JOB_TYPE, 'name' => 'Юниты SkeekS AI: сгорание и предупреждения', 'interval' => 900,
        ];
    }
}

// SkeekS AI for clients (Clients): the access area of its services and the notification exist only where the project has it on.
// The area opens nothing by itself: a service type has to (cms-ai-client/open-type, or the form of the type).
if (($params['cmsAi']['client']['enabled'] ?? false) === true) {
    $config['components']['dealAccess']['areas'][Clients::AREA] = [
        'name' => 'SkeekS AI', 'levels' => [Clients::LEVEL => 'Пользоваться'], 'priority' => 700,
        'hint' => 'Входить в чат с помощником и давать поручения за счёт юнитов услуги',
    ];
    // The key of the site with the chat: a resource of its own with one scope (ClientSite, step К1-2).
    $config['components']['oauth2Server'] = [
        'resources' => [ClientSite::RESOURCE => ['route' => [ClientSite::ROUTE], 'scopes' => [ClientSite::SCOPE]]],
        'scopeLabels' => [ClientSite::SCOPE => ['group' => 'SkeekS AI', 'title' => 'Чат SkeekS AI']],
        // The site is the owner's own: its sign-in gets the short consent screen (ClientSite::ownApp). A sign-in server that
        // does not know `ownApps` yet ignores nothing here by accident: the pair is released together (composer.json).
        'ownApps' => [ClientSite::CLIENT_ID => ClientSite::ownApp($params), ClientSite::SITE_CLIENT_ID => ClientSite::ownApp($params, ClientSite::SITE_CLIENT_ID)],
    ];
    // Sites made by requests: the end of a term, and bills that need an employee (SiteLife, SitePaid).
    $config['components']['notifications']['kinds'][SiteLife::KIND_TERM] = ['name' => 'SkeekS Сайт: скоро отключится, пора удалить', 'category' => 'finance', 'importance' => 1, 'audience' => 'worker'];
    $config['components']['notifications']['kinds'][SiteLife::KIND_PAID] = ['name' => 'SkeekS Сайт: оплата требует внимания', 'category' => 'finance', 'importance' => 1, 'audience' => 'worker'];
    // Talks with guests of skeeks-site.ru live for a day (SiteTalk). Off or on, what is over is removed.
    $config['components']['jobRegistry']['types'][SiteTalk::JOB_TYPE] = [
        'type' => SiteTalk::JOB_TYPE, 'handler' => SiteTalkJobHandler::class, 'queue' => 'maintenance',
        'title' => 'SkeekS Сайт: разговоры старше суток, сроки и оплата сайтов', 'maxAttempts' => 1, 'idempotent' => true,
        'timeout' => 120, 'leaseSeconds' => 150, 'overlapPolicy' => 'skip',
        'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
        'resourceKey' => static function () { return SiteTalk::JOB_TYPE; },
        'dedupKey' => static function () { return SiteTalk::JOB_TYPE; },
    ];
    if (class_exists(\skeeks\cms\agent\CmsAgentComponent::class)) {
        $config['components']['cmsAgent']['jobs'][SiteTalk::JOB_TYPE] = ['jobType' => SiteTalk::JOB_TYPE, 'name' => 'SkeekS Сайт: разговоры старше суток, сроки и оплата сайтов', 'interval' => 600];
    }
    $config['components']['notifications']['kinds'][Gifts::KIND_LIMIT] = ['name' => 'SkeekS AI: бесплатные юниты на сегодня закончились', 'category' => 'finance', 'importance' => 1, 'audience' => 'worker'];
}

if (trim((string)($params['cmsAi']['executorUrl'] ?? '')) !== '') {
    // Limits of the connections (EngineLimits), to administrators: once in a period each.
    $config['components']['notifications']['kinds'][EngineLimits::KIND_LOW] = ['name' => 'SkeekS AI: заканчивается лимит подключения', 'category' => 'system', 'importance' => 1, 'audience' => 'worker'];
    $config['components']['notifications']['kinds'][EngineLimits::KIND_SPENT] = ['name' => 'SkeekS AI: лимит подключения исчерпан', 'category' => 'system', 'importance' => 1, 'audience' => 'worker'];
    // A build with «Показать варианты и спросить меня» waits for the employee (SiteBrief).
    $config['components']['notifications']['kinds'][SiteBrief::KIND_STYLE] = ['name' => 'SkeekS AI: сборка сайта ждёт выбора стиля', 'category' => 'system', 'importance' => 1, 'audience' => 'worker'];
    // Fresh figures of the connections without a run (EngineCheck): every quarter of an hour, one at a time, on maintenance.
    $config['components']['notifications']['kinds'][EngineCheck::KIND_BALANCE] = ['name' => 'SkeekS AI: заканчиваются деньги на счёте подключения', 'category' => 'system', 'importance' => 1, 'audience' => 'worker'];
    $config['components']['jobRegistry']['types'][EngineCheck::JOB_TYPE] = [
        'type' => EngineCheck::JOB_TYPE, 'handler' => EngineCheckJobHandler::class, 'queue' => 'maintenance',
        'title' => 'Проверка лимитов подключений SkeekS AI', 'maxAttempts' => 1, 'idempotent' => true,
        'timeout' => 90, 'leaseSeconds' => 120, 'overlapPolicy' => 'skip',
        'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
        'resourceKey' => static function () { return EngineCheck::JOB_TYPE; },
        'dedupKey' => static function () { return EngineCheck::JOB_TYPE; },
    ];
    if (class_exists(\skeeks\cms\agent\CmsAgentComponent::class)) {
        $config['components']['cmsAgent']['jobs'][EngineCheck::JOB_TYPE] = [
            'jobType' => EngineCheck::JOB_TYPE, 'name' => 'Проверка лимитов подключений SkeekS AI', 'interval' => EngineCheck::INTERVAL,
        ];
    }
    // One run: the job delivers it to the executor and observes it by requeueing itself (RunJobHandler);
    // every observation is short, the run itself lasts up to its time limit (60 minutes, up to 120 by project).
    // 3 attempts only while the executor is unreachable at the first delivery.
    $config['components']['jobRegistry']['types'][ChatApi::JOB_TYPE] = [
        'type' => ChatApi::JOB_TYPE, 'handler' => RunJobHandler::class, 'queue' => 'ai-agent',
        'title' => 'Поручение SkeekS AI', 'maxAttempts' => 3, 'idempotent' => true,
        'timeout' => 120, 'leaseSeconds' => 150,
    ];
    $config['components']['jobQueueFactory']['queues']['ai-agent'] = [];
    // Keys of project sites are withdrawn after the run, repeatedly until the site answers (RunTargets::revoke).
    $config['components']['jobRegistry']['types'][RunTargets::JOB_TYPE] = [
        'type' => RunTargets::JOB_TYPE, 'handler' => TargetKeysJobHandler::class, 'queue' => 'ai-agent',
        'title' => 'Отзыв ключей сайта SkeekS AI', 'maxAttempts' => 5, 'idempotent' => true,
        'timeout' => 120, 'leaseSeconds' => 150,
    ];

    // The daily reconciliation of storage (StorageSync): the pointer against the executor's folders, the store's
    // cleanup by the list of live keys, expired screenshots, usage. Installation-wide, one at a time, on maintenance.
    $config['components']['jobRegistry']['types'][StorageSync::JOB_TYPE] = [
        'type' => StorageSync::JOB_TYPE, 'handler' => StorageJobHandler::class, 'queue' => 'maintenance',
        'title' => 'Сверка хранения SkeekS AI', 'maxAttempts' => 1, 'idempotent' => true,
        'timeout' => 900, 'leaseSeconds' => 180, 'overlapPolicy' => 'skip',
        'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
        'resourceKey' => static function () { return 'cms-ai:storage'; },
        'dedupKey' => static function () { return StorageSync::JOB_TYPE; },
    ];
    // The scheduler is optional; cmsAgent/init creates the system schedule (no worker is provisioned here).
    if (class_exists(\skeeks\cms\agent\CmsAgentComponent::class)) {
        $config['components']['cmsAgent']['jobs'][StorageSync::JOB_TYPE] = [
            'jobType' => StorageSync::JOB_TYPE, 'name' => 'Сверка хранения SkeekS AI', 'interval' => 86400,
        ];
    }
}

return $config;
