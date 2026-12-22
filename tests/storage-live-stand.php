<?php
/**
 * The daily reconciliation of storage (StorageSync, job cms-ai.storage) against the REAL executor of the local stand
 * (step З1в-6): the same requests the job makes — the project's full list, the store's cleanup by the list of live
 * keys, usage — then the pointer must equal the executor's list and the workspace row must carry usage, quota and the
 * time of the cleanup. The cleanup is two-pass at the executor (an object goes only after two lists a day apart), so a
 * run of this test removes nothing that is live. Needs the stand executor running (ops/stand/restart.py).
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/storage-live-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\Workspace;
use yii\db\Query;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-' . ENV, 'params', 'params-web-' . ENV),
], 'params-web-' . ENV);
$settings = $config->get($config->has('web-' . ENV) ? 'web-' . ENV : 'web');
$settings['components']['request']['scriptFile'] = '/app/frontend/web/index.php';
$settings['components']['request']['scriptUrl'] = '/index.php';
$settings['components']['request']['hostInfo'] = 'http://localhost:8080';
$settings['components']['user']['enableSession'] = false;
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
if (!AiAccess::configured()) {
    throw new RuntimeException('params cmsAi with the executor address required.');
}

$checks = 0;
$check = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$exit = 0;
try {
    $started = time();
    $journal = [];
    $summary = StorageSync::run(static function (string $level, string $message, array $data) use (&$journal): void { $journal[] = "$level: $message " . json_encode($data, JSON_UNESCAPED_UNICODE); });
    $check(empty($summary['unavailable']) && $summary['projects'] >= 1, 'the stand executor answered: projects reconciled — ' . $summary['projects'] . ', skipped — ' . $summary['skipped']);
    foreach (StorageSync::projects() as $site) {
        [$status, $index] = ExecutorClient::json('GET', '/workspaces/' . $site . '/index');
        if ($status !== 200) {
            continue;
        }
        $files = [];
        foreach ($index['files'] as $f) {
            if (($f['type'] ?? 'file') === 'file' && mb_strlen($f['path']) <= 700) {
                $files[$f['path']] = $f['sha'];
            }
        }
        ksort($files);
        $pointer = (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site])->select(['sha', 'path'])->indexBy('path')->orderBy('path')->column();
        ksort($pointer);
        $check($pointer === $files, "project $site: the pointer equals the executor's folder (" . count($files) . ' files)');
        $ws = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $site])->one();
        $check((int)$ws['usage_at'] >= $started && (int)$ws['used_bytes'] > 0 && (int)$ws['quota_bytes'] > 0 && (int)$ws['swept_at'] >= $started,
            "project $site: usage " . round((int)$ws['used_bytes'] / 1048576, 1) . ' MB of ' . round((int)$ws['quota_bytes'] / 1048576) . ' MB and the time of the store cleanup kept');
        $live = StorageSync::liveObjects($site);
        $missing = 0;
        foreach ($live as $sha) {
            [$st] = ExecutorClient::fetch('/store/' . $site . '/' . $sha);
            $missing += $st === 200 ? 0 : 1;
        }
        $check($missing === 0, "project $site: every live attachment (" . count($live) . ') is still in the executor\'s store after the cleanup');
    }
    echo "journal:\n  " . implode("\n  ", $journal) . "\n";
    echo "OK: $checks checks — the daily reconciliation against the stand executor: pointer, usage, store cleanup without losing live attachments.\n";
} catch (Throwable $error) {
    echo get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n";
    $exit = 1;
}
exit($exit);
