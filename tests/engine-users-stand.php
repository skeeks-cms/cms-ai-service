<?php
/**
 * A profile of the engine given to people by name (AiAccess::engineUsers, params cmsAi.engineUsers), on the local stand in a transaction that is
 * rolled back: who sees it and works on it; rbac/init gives it to nobody; neither a client nor the first site of the studio gets it; other
 * administrators read nothing of its limits and are not told of them; a wrong value of the setting closes it.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/engine-users-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientModels;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\EngineLimitsView;
use skeeks\cms\ai\service\SiteBuild;
use skeeks\cms\ai\service\Space;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

$params['executorUrl'] = 'http://127.0.0.1:18793';
Yii::$app->set('jobs', new class {
    private int $n = 0;
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => 984000000 + getmypid() % 10000 * 1000 + ++$this->n]; }
    public function cancel($job, $userId = null): void {}
});
$params['engines'] = ['codex', 'mine'];
$params['engineTitles'] = ['codex' => 'Основной', 'mine' => 'Личный'];
$params['models']['own-model'] = ['title' => 'Own', 'engine' => 'mine', 'efforts' => ['high'], 'input' => 3, 'cached' => 0.15, 'output' => 15];
$params['engineModels']['mine'] = 'own-model';
$params['client']['models']['mine'] = ['title' => 'Личная', 'engine' => 'mine', 'model' => 'own-model', 'effort' => 'high'];

$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$code = static function (callable $call): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        return $e->statusCode;
    }
    return 200;
};
$n = 0;
$send = static function (array $data) use (&$n): array {
    return ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'users-' . getmypid() . '-' . str_pad((string)++$n, 8, '0', STR_PAD_LEFT)], []);
};
$transaction = $db->beginTransaction();
try {
    $auth = Yii::$app->authManager;
    $admins = EngineLimits::administrators();
    $owner = 1;
    $ok(in_array($owner, $admins, true), 'user 1 of the stand is an administrator');
    // Two more administrators: the role and the highest right there is — given everything rbac/init could ever give.
    $others = [$person('Админ', true), $person('Корень', true)];
    $auth->assign($auth->getRole(skeeks\cms\rbac\CmsManager::ROLE_ADMIN), $others[0]);
    $auth->assign($auth->getRole(skeeks\cms\rbac\CmsManager::ROLE_ROOT), $others[1]);
    foreach (['codex', 'mine'] as $engine) {
        $name = AiAccess::enginePermission($engine);
        $permission = $auth->getPermission($name);
        if (!$permission) {
            $auth->add($permission = $auth->createPermission($name));
        }
        foreach ([$owner, ...$others] as $id) {
            $auth->getAssignment($name, $id) || $auth->assign($permission, $id);
        }
    }
    foreach ($others as $id) {
        $auth->checkAccess($id, AiAccess::PERMISSION) || $auth->assign($auth->getPermission(AiAccess::PERMISSION), $id);
    }
    $auth->invalidateCache();

    // ---------- an ordinary profile, as before ----------
    $names = static function () use (&$params): array { return array_column(AiAccess::rbacConfig(['cmsAi' => $params])['permissions'], 'name'); };
    foreach ([$owner, ...$others] as $id) {
        $as($id);
        $ok(AiAccess::engines($id) === ['codex', 'mine'], "without the setting the permission decides, user $id");
    }
    $ok(in_array('cmsAi/engine/mine', $names(), true) && isset(ClientModels::all()['mine']), 'without the setting: a permission for administrators, a model for clients');

    // ---------- by name ----------
    $params['engineUsers'] = ['mine' => [$owner]];
    $as($owner);
    $state = ChatApi::blank();
    $ok(AiAccess::engines($owner) === ['codex', 'mine'] && in_array('mine', $state['engines'], true) && array_column($state['models']['mine'], 'id') === ['own-model'], 'the named person has it in the list with its models');
    foreach ($others as $id) {
        $as($id);
        $state = ChatApi::blank();
        $ok(AiAccess::engines($id) === ['codex'] && !str_contains(json_encode($state, JSON_UNESCAPED_UNICODE), 'mine') && !str_contains(json_encode($state, JSON_UNESCAPED_UNICODE), 'Личный'), "another administrator sees nothing of it, even with the old permission, user $id");
        $ok($code(fn() => $send(['engine' => 'mine'])) === 403, "and an order on it past the window is refused, user $id");
    }
    $as($others[0]);
    $ok(AiAccess::engines($owner) === ['codex', 'mine'] && AiAccess::engines($others[1]) === ['codex'], 'asked about another person, the answer is about that person');
    $config = AiAccess::rbacConfig(['cmsAi' => $params]);
    $ok(!in_array('cmsAi/engine/mine', $names(), true) && in_array('cmsAi/engine/codex', $names(), true) && !in_array('cmsAi/engine/mine', $config['roles'][0]['child']['permissions'], true), 'rbac/init creates no permission of it and gives it to nobody');
    $auth->remove($auth->getPermission('cmsAi/engine/mine'));
    $auth->invalidateCache();
    $as($owner);
    $ok(AiAccess::engines($owner) === ['codex', 'mine'] && !in_array('mine', AiAccess::enginesWithoutPermission(), true), 'without a permission at all it works for the named and nobody is told to run rbac/init');

    // ---------- clients and the studio ----------
    $ok(!isset(ClientModels::all()['mine']) && !in_array('mine', ClientModels::engines(), true) && isset(ClientModels::all()['fast']), 'a model of clients on it is left out, the others stay');
    $human = $person('Клиент');
    $deal = $service($company('Компания', [$human]), null, 'Услуга');
    $openType();
    $as($human, $deal);
    $params['engineUsers'] = ['mine' => [$owner, $human]];
    $ok(Space::isClient() && !in_array('mine', AiAccess::engines($human), true) && !str_contains(json_encode(ChatApi::blank(), JSON_UNESCAPED_UNICODE), 'Личн'), 'a client does not get it even when his number is in the list');
    $params['engineUsers'] = ['mine' => [$owner]];
    $ok(SiteBuild::delay(['engine' => 'mine', 'model' => 'own-model', 'effort' => 'high']) !== null && SiteBuild::delay(['engine' => 'codex', 'model' => 'secret-fast', 'effort' => 'high']) === null, 'the first site is never built on it, whatever the settings say');

    // ---------- limits ----------
    $db->createCommand()->delete(EngineLimits::TABLE)->execute();
    $told = static fn(): array => array_map('intval', (new Query())->from('{{%cms_web_notify}}')->where(['kind' => EngineLimits::KIND_SPENT])->andWhere(['like', 'name', 'Личный'])->select('cms_user_id')->column());
    EngineLimits::record('mine', null, ['resetsAt' => time() + 3600]);
    $ok($told() === [$owner], 'a spent limit of it is told to the named administrator only');
    $as($owner);
    $ok(str_contains(EngineLimitsView::render(), 'Личный'), 'he sees it in «Лимиты подключений»');
    $as($others[0]);
    $view = EngineLimitsView::render();
    $ok(str_contains($view, 'Основной') && !str_contains($view, 'Личный') && !str_contains($view, 'mine'), 'another administrator sees the other connections only');
    $as($owner);
    $ok($code(fn() => $send(['engine' => 'mine'])) === 429, 'his order waits for the limit as on any other connection');
    EngineLimits::lift('mine', $owner);

    // ---------- his chat, and the list without him ----------
    $params['units']['enabled'] = false; // the account of the studio is not what is checked here
    $sent = $send(['engine' => 'mine', 'model' => 'own-model', 'effort' => 'high']);
    $ok((new Query())->from(ChatApi::RUN)->where(['id' => $sent['id']])->select('engine')->scalar() === 'mine', 'the named person works on it');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $sent['id']])->execute();
    $params['engineUsers'] = ['mine' => []];
    $ok($code(fn() => $send(['chatId' => $sent['chatId']])) === 403 && $code(fn() => ChatApi::chat($sent['chatId'])) === 200, 'taken from the list: the chat is read, a new order is refused');
    foreach ([null, true, $owner, (string)$owner, [(string)$owner], ['*'], [0], [true]] as $bad) {
        $params['engineUsers'] = ['mine' => $bad];
        if (AiAccess::engines($owner) !== ['codex'] || in_array('cmsAi/engine/mine', $names(), true) || isset(ClientModels::all()['mine'])) {
            throw new RuntimeException('FAILED: a wrong list ' . json_encode($bad));
        }
    }
    $params['engineUsers'] = 'mine';
    $ok(AiAccess::engines($owner) === [] && !in_array('cmsAi/engine/mine', $names(), true), 'a wrong value closes it for everybody, never opens it');
    echo "OK: $checks checks\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
}
exit($exit);
