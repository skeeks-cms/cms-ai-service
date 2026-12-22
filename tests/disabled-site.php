<?php
/**
 * A site with the packages installed but without params cmsAi works as before: no job type, no
 * queue, no engine rights, no panel routes or button, no AI tools; every API call and the panel
 * answer 404 and nothing is queued. Also checks that the same package configs with params give
 * the run job type, its queue and the engine rights.
 *
 * Boots the stand's web config with the base params group ("params", without the stand's
 * params-dev.php), so the package configs see a site without SkeekS AI. Writes nothing.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/disabled-site.php
 */

declare(strict_types=1);

use skeeks\cms\ai\AiToolProvider;
use skeeks\cms\ai\PanelBootstrap;
use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatList;
use skeeks\cms\ai\service\TaskToolProvider;
use skeeks\cms\backend\widgets\BackendShellHeaderWidget;
use skeeks\cms\widgets\admin\CrmCardBlocksWidget;
use yii\base\Event;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$checks = 0;
$failures = [];
$expect = static function (string $label, bool $ok) use (&$checks, &$failures) {
    $checks++;
    if (!$ok) {
        $failures[] = $label;
    }
};

// 1. The package configs themselves, with and without params.
$load = static function (string $file, array $params): array {
    return (static function () use ($file, $params) {
        return require $file;
    })();
};
$service = dirname(__DIR__) . '/src/config/common.php';
$panel = '/app/vendor/skeeks/cms-ai/src/config/common.php';
$off = $load($service, []);
$expect('off: no job type', !isset($off['components']['jobRegistry']));
$expect('off: no ai-agent queue', !isset($off['components']['jobQueueFactory']));
$expect('off: empty params cmsAi', ($off['params']['cmsAi'] ?? null) === []);
$expect('off: only the SkeekS AI right', array_column($off['components']['authManager']['config']['permissions'], 'name') === [AiAccess::PERMISSION]);
$expect('off: no drafts job type', !isset($load($panel, [])['components']['jobRegistry']));
$on = $load($service, ['cmsAi' => ['executorUrl' => 'http://executor.invalid/agent-turn', 'engines' => ['codex', 'opencode' => false, 'claude-vclaude' => [1]]]]);
$expect('on: run job type', ($on['components']['jobRegistry']['types'][ChatApi::JOB_TYPE]['queue'] ?? null) === 'ai-agent');
$expect('on: ai-agent queue', isset($on['components']['jobQueueFactory']['queues']['ai-agent']));
$expect('on: engine rights for enabled profiles', array_column($on['components']['authManager']['config']['permissions'], 'name')
    === [AiAccess::PERMISSION, 'cmsAi/engine/codex', 'cmsAi/engine/claude-vclaude']);
$expect('on: rights given to administrators', $on['components']['authManager']['config']['roles'][0]['name'] === 'admin');

// 2. The stand's web application with the base params group: SkeekS AI params absent.
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-' . ENV, 'params', 'params-web-' . ENV),
], 'params');
$settings = $config->get($config->has('web-' . ENV) ? 'web-' . ENV : 'web');
$settings['components']['request']['scriptFile'] = '/app/frontend/web/index.php';
$settings['components']['request']['scriptUrl'] = '/index.php';
$settings['components']['request']['hostInfo'] = 'http://localhost:8080';
$settings['components']['user']['enableSession'] = false;
$expect('app config: no cmsAi params', empty($settings['params']['cmsAi']));
$expect('app config: no run job type', !isset($settings['components']['jobRegistry']['types'][ChatApi::JOB_TYPE]));
$expect('app config: panel bootstrap is registered', in_array(PanelBootstrap::class, $settings['bootstrap'], true));
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
Yii::$app->request->setUrl('/ai-panel/api');

$expect('SkeekS AI is off', !AiAccess::configured());
$expect('the administrator is not allowed while off', !AiAccess::allowed());
$expect('no engines while off', AiAccess::engines(1) === []);
// Handlers PanelBootstrap attached to class-level events (other packages may have their own).
$panelHandlers = static function (string $class, string $event): int {
    $property = new ReflectionProperty(Event::class, '_events');
    $property->setAccessible(true);
    $handlers = $property->getValue()[$event][ltrim($class, '\\')] ?? [];
    return count(array_filter($handlers, static fn($h) => $h[0] instanceof Closure
        && (new ReflectionFunction($h[0]))->getClosureScopeClass()?->getName() === PanelBootstrap::class));
};
$expect('no header button handler', $panelHandlers(BackendShellHeaderWidget::class, BackendShellHeaderWidget::EVENT_BEFORE_RUN) === 0);
$expect('no card block handler', $panelHandlers(CrmCardBlocksWidget::class, CrmCardBlocksWidget::EVENT_BLOCKS) === 0);
$panelRules = array_filter(Yii::$app->urlManager->rules, static fn($rule) => $rule instanceof yii\web\UrlRule
    && str_contains((string)$rule->name, 'ai-panel/<action:'));
$expect('no panel URL rule', $panelRules === []);
$expect('no service tools', (new TaskToolProvider())->getTools() === []);
$expect('no panel tools', (new AiToolProvider())->getTools() === []);
$expect('no AI tool in the API', !array_filter(array_keys(Yii::$app->cmsMcp->getTools()), static fn($n) => str_starts_with($n, 'cms_ai_')));

$pushed = 0;
Yii::$app->set('jobs', new class($pushed) {
    private $count;
    public function __construct(&$count) { $this->count = &$count; }
    public function push(...$args) { $this->count++; return (object)['id' => 0]; }
});
foreach ([
    'history' => static fn() => ChatApi::chat(null),
    'send' => static fn() => ChatApi::send(['message' => 'x', 'clientKey' => 'disabled-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], []),
    'events' => static fn() => ChatApi::events(1, 0),
    'usage' => static fn() => ChatApi::usage(null),
    'panel' => static fn() => Yii::$app->runAction('ai-panel/api', ['op' => 'history']),
    'panel sidebar' => static fn() => Yii::$app->runAction('ai-panel/sidebar'),
    'panel projects' => static fn() => Yii::$app->runAction('ai-panel/projects', ['op' => 'list']),
    'lists' => static fn() => ChatList::sidebar(),
    'new chat' => static fn() => ChatApi::blank(),
    'bridge' => static fn() => Yii::$app->runAction('ai-chat-store/index'),
    'preview' => static fn() => Yii::$app->runAction('ai-preview/view', ['id' => 1]),
] as $label => $call) {
    try {
        $call();
        $expect("$label refused", false);
    } catch (yii\web\NotFoundHttpException $expected) {
        $expect("$label: 404", true);
    } catch (Throwable $other) {
        $expect("$label: 404, got " . get_class($other) . ' ' . $other->getMessage(), false);
    }
}
$expect('nothing queued', $pushed === 0);

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\nFAILED: " . count($failures) . " of $checks\n");
    exit(1);
}
echo "OK: $checks checks — package configs with and without params, no panel, button, routes, tools, runs or jobs without params.\n";
