<?php
/**
 * The brief on the side of a client (SiteBrief, ClientApiController), in process on the local stand: the card and its two buttons through the
 * client's own operations, a person of the same service, another client, an employee outside the profile, a stopped service. No model; one
 * transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/site-brief-client-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\controllers\ClientApiController;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\TargetKind;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

/** Two sites: the first of the client's service, the second of another client. */
final class BriefSite extends TargetKind
{
    public static array $deals = [];

    public function describe(int $id, int $user): ?array
    {
        return isset(self::$deals[$id]) ? ['name' => "Сайт $id", 'url' => "https://s$id.example", 'address' => "https://s$id.sites.example", 'card' => null, 'state' => self::READY, 'status' => 'Работает', 'reason' => null] : null;
    }

    public function describeFor(int $id, int $deal): ?array
    {
        return (self::$deals[$id] ?? 0) === $deal ? $this->describe($id, 0) : null;
    }

    public function issue(int $id, int $seconds, string $ref): array
    {
        return ['key' => 'k', 'expires_at' => time() + $seconds];
    }

    public function revoke(int $id, string $ref): void
    {
    }
}
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => BriefSite::class]]];
$params['siteApproval'] = true;
$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$text = '';
$code = static function (callable $call) use (&$text): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
$bridge = static function (string $op, int $id, array $fields = []) use ($db): array {
    $r = ChatApi::findRun($id);
    $r['lease'] === null && $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('p', 40), 'status' => 'running', 'deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time()], ['id' => $id])->execute();
    ChatApi::lock((int)$r['chat_id']);
    return RunBridge::handle($op, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => str_repeat('p', 40)]);
};
/** The operation of the client's API with a body, past the key and the profile, which other suites check. */
$post = static function (string $op, array $data): array {
    Yii::$app->request->setRawBody(json_encode($data));
    $method = new ReflectionMethod(ClientApiController::class, 'change');
    return $method->invoke(new ClientApiController('x', Yii::$app), $op);
};
$exit = 0;
try {
    [$anna, $boris, $vera, $ivan] = [$person('Анна'), $person('Борис'), $person('Вера'), $person('Иван', true)];
    $deal = $service($company('Ромашка', [$anna, $boris]), null, 'SkeekS AI Ромашки');
    $other = $service($company('Лютик', [$vera]), null, 'SkeekS AI Лютика');
    $openType();
    $params['client']['users'] = [$anna, $boris, $vera];
    BriefSite::$deals = [1 => $deal, 2 => $other];
    // The studio has opened both sites to their services.
    $as(1);
    Clients::openSite($deal, 'quick_site:1');
    Clients::openSite($other, 'quick_site:2');
    $as($anna, $deal);
    $project = Projects::create(['name' => 'Проект Анны', 'target' => 'quick_site:1', 'site' => 'quick_site:1'])['id'];
    $sent = ChatApi::send(['message' => 'Сделай сайт кофейни', 'model' => 'standard', 'project' => $project, 'clientKey' => 'brief-' . bin2hex(random_bytes(9))], []);
    $chat = (int)$sent['chatId'];
    $said = static fn(array $fields): array => array_map(static fn($f, $v) => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($fields), $fields);
    $row = static fn(): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
    $bridge('agentHeartbeat', $sent['id']);
    $b = SiteBrief::report($row(), ['run' => $sent['id'], 'kind' => 'venue', 'set' => $said(['about.what' => 'кофейня', 'contact.phone' => '+7 495 111-22-33', 'contact.address' => 'Липовая, 7', 'contact.hours' => '8:00–22:00'])]);
    $bridge('agentFinish', $sent['id'], ['text' => 'Готов бриф']);
    $state = ChatApi::chat($chat);
    $ok($b['brief']['ready'] && $state['brief']['ready'] && $state['brief']['canSave'] && !isset($state['engine']), 'a client gets the card in his own state of the chat');
    $revision = $state['brief']['revision'];
    $card = $post('brief-save', ['chatId' => $chat, 'revision' => $revision, 'field' => 'contact.hours', 'value' => '9:00–22:00'])['brief'];
    $ok(array_column($card['rows'], null, 'title')['Часы']['value'] === '9:00–22:00' && $card['revision'] === $revision + 1, 'he corrects a line by his own operation');
    $ok($code(fn() => $post('brief-save', ['chatId' => $chat, 'revision' => $revision, 'field' => 'contact.hours', 'value' => '1'])) === 409, 'an older card is refused: ' . $text);
    $ok($code(fn() => $post('brief-save', ['chatId' => $chat, 'revision' => $revision + 1, 'field' => 'state', 'value' => 'made'])) === 400 && $code(fn() => $post('brief-save', ['chatId' => $chat, 'revision' => $revision + 1, 'field' => 'photos', 'value' => 'x'])) === 400, 'nothing beside the fields of the scheme');
    $html = '<img src=x onerror=alert(1)>';
    $card = $post('brief-save', ['chatId' => $chat, 'revision' => $revision + 1, 'field' => 'about.name', 'value' => $html])['brief'];
    $ok(array_column($card['rows'], null, 'title')['Имя или название']['value'] === $html, 'a text is kept as a text');
    foreach ([[$boris, $deal, 'another person of the same service'], [$vera, $other, 'another client'], [$ivan, null, 'an employee outside the profile']] as [$user, $space, $who]) {
        $as($user, $space);
        $ok(in_array($code(fn() => $post('brief-save', ['chatId' => $chat, 'revision' => $card['revision'], 'field' => 'about.name', 'value' => 'x'])), [403, 404], true) && in_array($code(fn() => $post('brief-build', ['chatId' => $chat, 'revision' => $card['revision']])), [403, 404], true), "$who neither corrects nor builds");
    }
    $as($anna, $deal);
    $run = $post('brief-build', ['chatId' => $chat, 'revision' => $card['revision']]);
    $r = ChatApi::findRun((int)$run['id']);
    $ok($r['approval'] === 'auto' && $r['model'] === 'secret-fast' && $r['credential'] === null && ChatApi::chat($chat)['approval']['mode'] === 'auto', '«Собрать сайт» of a client: his model, no key of the CRM, the mode for this run');
    $bridge('agentHeartbeat', (int)$run['id']);
    $bridge('agentFinish', (int)$run['id'], ['text' => 'Собрал']);
    $ok(ChatApi::chat($chat)['approval']['mode'] === 'ask', 'and it is over with the run');
    // The set of skills (SiteSets) is the studio's own matter: neither shown to a client nor changed by him.
    $fresh = (int)Projects::create(['name' => 'Второй проект Анны'])['id'];
    $kept = static fn(): ?string => (new Query())->from(Projects::TABLE)->where(['id' => $fresh])->select('site_set')->scalar() ?: null;
    $form = $post('project-settings-save', ['project' => $fresh, 'instructions' => 'Кратко', 'skills' => '', 'revision' => 0, 'siteSet' => 'four', 'site_set' => 'four']);
    $ok($form['instructions'] === 'Кратко' && !isset($form['siteSet']) && !isset(Projects::settings($fresh)['siteSet']) && $kept() === null, 'a set sent by a client with his settings is not heard, and he is told of none');
    $ok($code(fn() => Projects::saveSettings($fresh, ['siteSet' => 'four', 'instructions' => 'x', 'skills' => '', 'revision' => 1])) === 403 && $kept() === null, 'nor by any other way');
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 0], ['id' => $deal])->execute();
    $revision = (int)(new Query())->from(SiteBrief::TABLE)->where(['ai_project_id' => $project])->select('revision')->scalar();
    $ok($code(fn() => $post('brief-build', ['chatId' => $chat, 'revision' => $revision])) !== 200, 'a stopped service builds nothing: ' . $text);
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
}
exit($exit);
