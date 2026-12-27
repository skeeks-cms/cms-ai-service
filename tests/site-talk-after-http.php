<?php
/**
 * After the brief of a guest has been sent, over HTTP (SiteTalkAfter): links of the bots only by the key of the talk, made once, a stranger learns nothing,
 * the chat of who opened it is the deal's, a mail left later, a day from the sending, no bots — no links, no links in a journal.
 * Needs the stand of site-talk-http.php and two bots of a fake messenger in its config that can make links and are allowed to write to the chat 9001
 * (skeeks/cms-communication, tests/support/FakeMessengerDriver.php). Without them it says so and stops.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 STK_FAKE=http://exec:18765 php tests/site-talk-after-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\ai\service\SiteTalkAfter;
use skeeks\cms\communication\bot\BotEvent;
use skeeks\cms\communication\bot\BotIngest;
use skeeks\cms\communication\bot\Bots;
use skeeks\cms\communication\bot\BotUser;
use skeeks\cms\communication\models\CmsCommConnection;
use skeeks\cms\communication\models\CmsCommConversation;
use skeeks\cms\communication\models\CmsCommIdentity;
use skeeks\cms\communication\models\CmsCommLinkToken;
use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadEmail;
use skeeks\cms\oauth2\models\CmsOauthClient;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$fake = getenv('STK_FAKE') ?: 'http://exec:18765';
$checks = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 900));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$run = static function (array $asks): array {
    $multi = curl_multi_init();
    $curls = array_map(static function (array $ask) use ($multi) {
        [$url, $method, $body, $headers] = $ask + [2 => null, 3 => []];
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(['Expect:', 'Content-Type: application/json'], $headers), CURLOPT_POSTFIELDS => json_encode($body)]);
        curl_multi_add_handle($multi, $curl);
        return $curl;
    }, $asks);
    do {
        curl_multi_exec($multi, $active);
        $active && curl_multi_select($multi, 0.2);
    } while ($active);
    return array_map(static fn($c): array => ['status' => (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => (string)curl_multi_getcontent($c), 'json' => json_decode((string)curl_multi_getcontent($c), true)], $curls);
};
$db = Yii::$app->db;
$site = (int)Yii::$app->skeeks->site->id;
$bots = array_values(array_filter(Bots::canReceive() ? CmsCommConnection::find()->andWhere(['cms_site_id' => $site, 'is_active' => 1, 'driver' => array_keys(Bots::drivers())])->orderBy(['id' => SORT_ASC])->all() : [], static fn($c): bool => is_subclass_of(Bots::drivers()[$c->driver], \skeeks\cms\communication\tests\FakeMessengerDriver::class)));
if (count($bots) < 2) {
    echo "Нужны два подставных бота в настройках стенда.\n";
    exit(2);
}
$formerClient = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::SITE_CLIENT_ID])->asArray()->one();
$formerSwitch = SiteTalk::switched();
$before = (int)CmsLead::find()->max('id');
$exit = 0;
try {
    $secret = (string)ClientSite::save($formerClient ? null : ['http://localhost:8086/ai/return'], true, ClientSite::SITE_CLIENT_ID);
    $auth = 'Authorization: Basic ' . base64_encode(ClientSite::SITE_CLIENT_ID . ':' . $secret);
    SiteTalk::turn(true, 1);
    $db->createCommand()->delete(SiteTalk::TABLE)->execute();
    $db->createCommand()->delete(SiteTalk::DAY)->execute();
    $key = static fn(): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $hex = static fn(): string => bin2hex(random_bytes(16));
    $consent = ['accepted' => true, 'document' => 'https://skeeks-site.ru/~talk-consent', 'version' => '25.12.2026'];
    $ask = static fn(array $data): array => [$base . '/ai-client/site-talk', 'POST', $data, [$auth, 'Host: localhost:8080']];
    $call = static fn(array $data): array => $run([$ask($data)])[0];
    $leads = static fn(): array => CmsLead::find()->andWhere(['>', 'id', $before])->andWhere(['like', 'source_ref', 'skeeks-site:%', false])->orderBy(['id' => SORT_ASC])->all();
    $talk = static function () use ($run, $call, $fake, $key, $hex, $consent): string {
        $run([[$fake . '/script', 'PUT', [[200, ['kind' => 'venue', 'set' => (object)[], 'reply' => 'Ясно. Как называется кофейня?', 'ask' => ['about.name']], 0]]]]);
        $k = $key();
        $said = $call(['op' => 'say', 'id' => $hex(), 'text' => 'Секретная кофейня на Лесной', 'key' => $k, 'visitor' => $hex(), 'browser' => $hex(), 'consent' => $consent, 'page' => 'https://skeeks-site.ru/', 'terms' => '']);
        return $said['status'] === 200 ? $k : throw new RuntimeException($said['body']);
    };
    $form = static fn(string $k, array $more = []): array => $more + ['op' => 'send', 'key' => $k, 'name' => 'Лена', 'email' => '', 'phone' => '+7 926 ' . random_int(100, 999) . '-' . random_int(10, 99) . '-12', 'consent' => $consent];
    $tokens = static fn(int $lead): array => CmsCommLinkToken::find()->andWhere(['model_code' => CmsLead::class, 'model_id' => $lead])->orderBy(['id' => SORT_ASC])->all();
    $state = static fn(string $k): ?array => $call(['op' => 'state', 'key' => $k])['json']['talk'];

    $a = $talk();
    $sending = $form($a);
    $ok($state($a)['state'] === 'talk' && !isset($state($a)['chats']), 'до отправки ссылок нет');
    $answers = $run([$ask($sending), $ask($sending), $ask($sending)]);
    $lead = $leads()[0];
    $ok(count($leads()) === 1 && count($tokens((int)$lead->id)) === 2, 'три отправки сразу: одна сделка, по одной ссылке на мессенджер', array_column($answers, 'status'));
    $ok($call($sending)['json'] === ['accepted' => true] && count($tokens((int)$lead->id)) === 2, 'повтор отправки ключей не плодит');
    $view = $state($a);
    $urls = array_column($view['chats'], 'url');
    $ok($view['state'] === 'sent' && count($urls) === 2 && array_column($view['chats'], 'on') === [false, false] && $state($a) === $view && count($tokens((int)$lead->id)) === 2, 'по ключу разговора — те же две ссылки, сколько ни спрашивай', $view);
    $ok(array_diff(array_keys($view['chats'][0]), ['channel', 'title', 'url', 'on']) === [] && $view['mail'] === true && preg_match('/^•••-\d\d-12$/u', $view['contacts'][0]) === 1, 'номеров записей в ответе нет, телефон закрыт', $view);
    foreach ($tokens((int)$lead->id) as $n => $token) {
        $ok(str_contains($urls[$n], (string)$token->token) && !str_contains($urls[$n], (string)$lead->id . '&') && $token->created_by === null && $token->greeting === SiteTalkAfter::GREETING, 'в ссылке только ключ, приветствие — о заявке на сайт');
    }
    $strange = $call(['op' => 'state', 'key' => $key()]);
    $ok($strange['json']['talk'] === null && $call(['op' => 'mail', 'key' => $key(), 'email' => 'x@example.org'])['status'] === 404, 'с чужим ключом нет ни ссылок, ни почты');
    $row = $db->createCommand('SELECT * FROM ' . SiteTalk::TABLE)->queryOne();
    $token = (string)$tokens((int)$lead->id)[0]->token;
    $ok(!str_contains(json_encode($row), $token) && !str_contains((string)base64_decode((string)$row['data']), $token) && (int)$row['sent_at'] > 0, 'у разговора ссылка хранится закрытой его ключом');

    // ---------- the bot is opened ----------
    $press = static function (CmsCommConnection $bot, string $who, string $name, string $payload): CmsCommConversation {
        $event = new BotEvent(BotEvent::STARTED, $who, 'private');
        $event->sender = new BotUser($who, $name);
        $event->payload = $payload;
        $event->date = time();
        (new BotIngest($bot, Bots::driver($bot)))->applyEvent($event);
        return CmsCommConversation::find()->andWhere(['thread_key' => (int)$bot->id . ':' . $who])->one();
    };
    $linked = static fn(CmsCommConversation $c): bool => \skeeks\cms\communication\models\CmsCommConversationLink::find()->andWhere(['cms_comm_conversation_id' => $c->id, 'model_code' => CmsLead::class, 'model_id' => $lead->id])->exists();
    $out = static fn(CmsCommConversation $c): array => CmsCommMessage::find()->select('body_text')->andWhere(['cms_comm_conversation_id' => $c->id, 'direction' => 'out'])->column();
    $chat = $press($bots[0], '9001', 'Лена', $token);
    $ok($linked($chat) && $out($chat) === [SiteTalkAfter::GREETING], 'открывший бота и его чат — у сделки, бот здоровается словами о заявке', $out($chat));
    $ok(!str_contains(implode($out($chat)), 'Секретная') && !str_contains(implode($out($chat)), 'Лена'), 'из брифа бот ничего не говорит');
    $ok(array_column($state($a)['chats'], 'on') === [true, false], 'экран узнаёт, какой чат подключён', $state($a));
    $other = $press($bots[0], '9003', 'Чужой', $token);
    $ok(!$linked($other) && !array_filter($out($other), static fn(string $t): bool => str_contains($t, 'Заявка')), 'та же ссылка у второго человека ничего не открывает', $out($other));
    $crossed = $press($bots[0], '9003', 'Чужой', (string)$tokens((int)$lead->id)[1]->token);
    $ok(!$linked($crossed) && $state($a)['chats'][1]['on'] === false, 'ключ одного бота у другого не действует');

    // ---------- the mail ----------
    $mail = static fn(string $k, $email): array => $ask(['op' => 'mail', 'key' => $k, 'email' => $email]);
    $ok($run([$mail($a, 'нет')])[0]['status'] === 400 && $run([$mail($a, ['x'])])[0]['status'] === 400 && $state($a)['mail'], 'негодная почта — отказ, поле остаётся');
    $many = $run([$mail($a, 'Lena@Example.org'), $mail($a, 'lena@example.org'), $mail($a, 'other@example.org')]);
    $kept = CmsLeadEmail::find()->select('value')->andWhere(['cms_lead_id' => $lead->id])->column();
    $ok(count($kept) === 1 && $state($a)['mail'] === false && count($state($a)['contacts']) === 2, 'почта одна, сколько ни нажимай, и она у сделки', [$kept, array_column($many, 'status')]);
    $ok(str_contains($state($a)['contacts'][1], '•••@example.org') && !str_contains(json_encode($state($a)), $kept[0]), 'на экране она закрыта');
    $ok(!str_contains((string)CmsCommIdentity::find()->andWhere(['external_id' => '9001'])->one()->cms_user_id, '1') && $lead->refresh() && $lead->cms_user_id === null, 'учётная запись не тронута');

    // ---------- a day from the sending ----------
    $db->createCommand()->update(SiteTalk::TABLE, ['created_at' => time() - SiteTalk::KEEP - 100])->execute();
    SiteTalk::sweep();
    $ok(($state($a)['state'] ?? null) === 'sent', 'сутки — от отправки, а не от начала разговора');
    $db->createCommand()->update(SiteTalk::TABLE, ['sent_at' => time() - SiteTalk::KEEP - 1])->execute();
    $ok($state($a) === null && SiteTalk::sweep() === 1, 'через сутки ни экрана, ни строки');

    // ---------- bots that do not work ----------
    CmsCommConnection::updateAll(['is_active' => 0], ['id' => (int)$bots[1]->id]);
    $b = $talk();
    $call($form($b, ['email' => 'anna@example.org', 'phone' => '']));
    $ok(array_column($state($b)['chats'], 'channel') === [Bots::drivers()[$bots[0]->driver]::channel()] && $state($b)['mail'] === false && $state($b)['contacts'] === ['a•••@example.org'], 'выключенного бота не предлагаем; почта есть — поля нет', $state($b));
    CmsCommConnection::updateAll(['is_active' => 0], ['id' => (int)$bots[0]->id]);
    $c = $talk();
    $ok($call($form($c))['json'] === ['accepted' => true] && $state($c)['chats'] === [] && $state($c)['mail'] === true && count($leads()) === 3, 'ботов нет — бриф уходит как прежде', $state($c));
    $db->createCommand()->update(SiteTalk::TABLE, ['data' => null], ['state' => 'sent'])->execute();
    $ok($state($c) === ['state' => 'sent'] && $run([$mail($c, 'a@example.org')])[0]['status'] === 404, 'отправленное до этой версии: прежний ответ');

    // ---------- the card of the deal ----------
    CmsCommConnection::updateAll(['is_active' => 1], ['id' => [(int)$bots[0]->id, (int)$bots[1]->id]]);
    Yii::$app->user->setIdentity(\skeeks\cms\models\CmsUser::findOne(1));
    $card = html_entity_decode(strip_tags(preg_replace('/<svg.*?<\/svg>/s', '', SiteTalkAfter::cardBlock(CmsLead::findOne($lead->id)))));
    $ok(str_contains($card, 'Где ждёт ответа') && substr_count($card, 'Чат подключён') === 1 && substr_count($card, 'Бота пока не открыл') === 1 && str_contains($card, $kept[0]) && str_contains($card, '926'), 'в карточке сделки видно, где ждёт ответа', $card);
    $ok(!str_contains($card, $token), 'ключа в карточке нет');
    $logs = $db->createCommand('SELECT COUNT(*) FROM {{%log}} WHERE message LIKE :t', [':t' => '%' . $token . '%']);
    $ok($db->getTableSchema('{{%log}}') === null || (int)$logs->queryScalar() === 0, 'в журнале ключа нет');
    $exit = 0;
    echo "OK: $checks\n";
} catch (Throwable $e) {
    $exit = 1;
    echo $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    CmsCommConnection::updateAll(['is_active' => 1], ['id' => [(int)$bots[0]->id, (int)$bots[1]->id]]);
    foreach (CmsCommConversation::find()->andWhere(['thread_key' => [(int)$bots[0]->id . ':9001', (int)$bots[0]->id . ':9003']])->all() as $c) {
        $c->delete();
    }
    foreach (CmsLead::find()->andWhere(['>', 'id', $before])->andWhere(['like', 'source_ref', 'skeeks-site:%', false])->all() as $l) {
        CmsCommLinkToken::deleteAll(['model_code' => CmsLead::class, 'model_id' => $l->id]);
        $l->delete();
    }
    if ($formerClient) {
        $db->createCommand()->update(CmsOauthClient::tableName(), ['secret_hash' => $formerClient['secret_hash']], ['client_id' => ClientSite::SITE_CLIENT_ID])->execute();
    }
    $db->createCommand()->update(SiteTalk::SWITCH, array_intersect_key($formerSwitch, array_flip(['is_on', 'updated_by', 'updated_at', 'failures', 'pause_until', 'pause_reason'])), ['id' => 1])->execute();
}
exit($exit);
