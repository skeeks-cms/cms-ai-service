<?php
/**
 * SkeekS AI service: rights, the run job type and its queue, tool rights (web and console).
 * Project values come from params cmsAi (AiAccess); without the executor address no job type
 * and no queue are registered, so a site without SkeekS AI gets no extra worker channel.
 *
 * @var array $params
 */

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\StorageJobHandler;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\TaskToolProvider;

$config = [
    // Yii Config gives the params group to config files only: carry cmsAi into Yii::$app->params.
    'params' => ['cmsAi' => $params['cmsAi'] ?? []],
    'components' => [
        // Rights of SkeekS AI: rbac/init creates them and gives them to administrators.
        'authManager' => [
            'config' => AiAccess::rbacConfig($params ?? []),
        ],
        // The executor's tools of this package: only for employees with the SkeekS AI right.
        'cmsMcp' => [
            'toolPermissions' => array_fill_keys(TaskToolProvider::TOOLS, AiAccess::PERMISSION),
        ],
    ],
];

if (trim((string)($params['cmsAi']['executorUrl'] ?? '')) !== '') {
    // One run: the job delivers it to the executor and observes it by requeueing itself (RunJobHandler);
    // every observation is short, the run itself lasts up to its time limit (60 minutes, up to 120 by project).
    // 3 attempts only while the executor is unreachable at the first delivery.
    $config['components']['jobRegistry']['types'][ChatApi::JOB_TYPE] = [
        'type' => ChatApi::JOB_TYPE, 'handler' => RunJobHandler::class, 'queue' => 'ai-agent',
        'title' => 'Поручение SkeekS AI', 'maxAttempts' => 3, 'idempotent' => true,
        'timeout' => 120, 'leaseSeconds' => 150,
    ];
    $config['components']['jobQueueFactory']['queues']['ai-agent'] = [];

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
