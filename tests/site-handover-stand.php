<?php
/**
 * «Передать клиенту» (SiteHandovers, SiteHandover; docs/site-order.md), in process: when a site may be given and why not, whose deal it is, the chat, the letter, a second press, a bot that is
 * switched off, no contacts, what the cards show. Sites are a test double (support/site-kind.php), the messenger is that of the tests of skeeks/cms-communication: nothing leaves the stand.
 * Everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php tests/site-handover-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteHandovers;
use skeeks\cms\ai\service\SiteHandoverTerm;
use skeeks\cms\ai\service\SiteHandoverWords;
use skeeks\cms\ai\service\SiteOrders;
use skeeks\cms\ai\service\SiteTalkAfter;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\communication\bot\BotEvent;
use skeeks\cms\communication\bot\BotIngest;
use skeeks\cms\communication\bot\Bots;
use skeeks\cms\communication\bot\BotSend;
use skeeks\cms\communication\bot\BotUser;
use skeeks\cms\communication\chat\ChatLinks;
use skeeks\cms\communication\helpers\MailUi;
use skeeks\cms\communication\models\CmsCommAccount;
use skeeks\cms\communication\models\CmsCommAccountAccess;
use skeeks\cms\communication\models\CmsCommConnection;
use skeeks\cms\communication\models\CmsCommConversation;
use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\communication\send\SendException;
use skeeks\cms\communication\services\SendOnce;
use skeeks\cms\communication\services\SendService;
use skeeks\cms\communication\tests\FakeMessengerDriver;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLog;
use skeeks\cms\models\CmsUser;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
require_once __DIR__ . '/support/site-kind.php';
require_once Yii::getAlias('@vendor') . '/skeeks/cms-communication/tests/support/FakeMessengerDriver.php';
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => TestSiteTarget::class]]];
$comm = Yii::$app->communication;
$comm->drivers['testbot'] = FakeMessengerDriver::class;
$comm->allowedChats = ['testbot:8001', 'testbot:8002'];
$comm->allowedRecipients = ['@example.org'];
$db = Yii::$app->db;
$checks = $exit = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 1200));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$transaction = $db->beginTransaction();
try {
    $as(1);
    $admin = CmsUser::findOne(1);
    $site = (int)Yii::$app->skeeks->site->id;
    SiteOrders::turn(true, 1);
    TestSiteTarget::$makers = [1];
    $brief = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'venue', 'set' => array_map(static fn(string $f, $v): array => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($set = ['about.what' => 'Кофейня', 'about.name' => 'Зерно', 'contact.address' => 'Тестовая улица, 5',
        'contact.phone' => '8 900 000-00-77', 'contact.hours' => '8:00–20:00', 'content.facts' => [['title' => 'Сами обжариваем зерно']]]), $set)])[0];
    $n = 0;
    $deal = static function (array $more = []) use ($db, $brief, $person, $site, &$n): int {
        $db->createCommand()->insert('{{%cms_lead}}', $more + ['name' => 'SkeekS Сайт: передача', 'description' => '', 'status' => CmsLead::STATUS_NEW, 'source_type' => CmsLead::SOURCE_API, 'source_ref' => 'skeeks-site:' . str_repeat('c', 32) . ':handover-' . getmypid() . '-' . ++$n,
            'source_data' => json_encode(['kind' => 'site', 'text' => '', 'brief' => $brief], JSON_UNESCAPED_UNICODE), 'cms_user_id' => $person('Анна'), 'cms_site_id' => $site, 'created_at' => time(), 'updated_at' => time()])->execute();
        return (int)$db->lastInsertID;
    };
    $lead = static fn(int $id): CmsLead => CmsLead::findOne($id);
    $state = static fn(int $id, bool $ask = false): array => SiteHandovers::state($lead($id), $ask);
    $contact = static fn(string $table, int $id, string $value) => $db->createCommand()->insert('{{%cms_lead_' . $table . '}}', ['cms_lead_id' => $id, 'value' => $value, 'created_at' => time()])->execute();
    $brief2 = static function (int $project, string $state): void {
        (new ReflectionMethod(SiteBrief::class, 'change'))->invoke(null, $project, null, static fn(array $b): array => [['state' => $state, 'built' => $state === 'made'] + $b, []]);
    };
    $log = static fn(int $id): int => (int)CmsLog::find()->andWhere(['model_code' => CmsLead::class, 'model_id' => $id, 'log_type' => CmsCommMessage::LOG_TYPE])->count();
    $errors = static function (callable $do): array {
        try {
            $do();
        } catch (SendException $e) {
            return $e->errors;
        }
        return [];
    };
    $send = static function (int $id, string $channel, string $to, ?string $key = null, ?CmsUser $user = null, string $text = '') use ($lead, $admin): array {
        $service = new SendService($user ?? $admin);
        $request = $service->request('ready_site:' . $id, ['channel' => $channel, 'recipient' => $to, 'text' => $text, 'record' => 'lead:' . $id]);
        return SendOnce::run((int)($user ?? $admin)->id, $key ?? SendOnce::key(), static fn() => $service->send($request));
    };

    // ---------- when it is ready ----------
    $id = $deal();
    $ok(str_contains($state($id)['reason'], 'Сайта ещё нет') && $state($id)['url'] === '', 'сайта ещё не заводили — видно почему');
    $made = SiteOrders::create($id, ['code' => 'zerno']);
    $number = array_key_last(TestSiteTarget::$sites);
    $ok(str_contains($state($id)['reason'], 'ещё не собран'), 'сайт заведён, но не собран', $state($id));
    $brief2($made['project'], 'made');
    $ok($state($id)['reason'] === null && $state($id)['url'] === 'https://zerno.sites.example.test' && TestSiteTarget::$asked === 0, 'собран: можно передать; карточка сам сайт не открывает');
    TestSiteTarget::$sites[$number]['reason'] = 'Сайт отключён.';
    $ok($state($id)['reason'] === 'Сайт отключён.', 'сайт отключён — причина та же, что у проекта');
    unset(TestSiteTarget::$sites[$number]['reason']);
    TestSiteTarget::$silent[$number] = 'Сайт не открывается: нет ответа за 6 с.';
    $sendable = (new SendService($admin))->find('ready_site', $id);
    $ok($state($id)['reason'] === null && $sendable->getSendProblem() === 'Сайт не открывается: нет ответа за 6 с.' && $sendable->getSendProblem() !== null && TestSiteTarget::$asked === 1, 'открыли окно — сайт спрошен один раз, причина видна');
    $before = (int)CmsCommMessage::find()->count();
    $ok(isset($errors(static fn() => $send($id, 'chat', '1'))['sendable']) && (int)CmsCommMessage::find()->count() === $before, 'сайт не отвечает — не отправить и мимо окна');
    TestSiteTarget::$silent = [];

    // ---------- the window: what is sent ----------
    $sendable = (new SendService($admin))->find('ready_site', $id);
    $ok(array_keys((new SendService($admin))->channels($sendable)) === ['chat', 'email'] && isset($comm->getChannels()['sms']), 'чат, потом почта; SMS нет, хотя в CRM он есть');
    $ok(isset($errors(static fn() => $send($id, 'sms', '79000000001'))['channel']), 'SMS не отправить и мимо окна');
    $words = $sendable->getSendText() . $sendable->getSendTitle();
    $ok(!preg_match('/\bИИ\b|нейросет|помощник|модел|бот|SkeekS AI|собра|\d/ui', $words) && str_contains($words, 'готов') && $sendable->getSendNotes() === ['У сайта нет услуги: срок поставить некуда.'], 'текст клиенту: ни слова о сборке и ИИ; услуги у сайта нет — и срока в тексте нет', $words);
    $ok(!in_array('ready_site', array_column(MailUi::sendableSources(), 'type'), true), 'в «Прикрепить из…» обычного письма сайта нет');

    // ---------- a chat ----------
    $driver = $comm->createDriver('testbot');
    $driver->setAttributes(['token' => '1:handover', 'botId' => '998', 'botUsername' => 'handover_test_bot'], false);
    $bot = new CmsCommConnection(['cms_site_id' => $site, 'name' => 'Передача: тестовый бот', 'driver' => 'testbot', 'is_active' => 1]);
    $bot->applyDriver($driver);
    $bot->save(false);
    (new CmsCommAccountAccess(['cms_comm_account_id' => (int)Bots::account($bot)->id, 'cms_user_id' => 1, 'read_level' => CmsCommAccountAccess::READ_ALL, 'send_level' => CmsCommAccountAccess::SEND_ANY, 'is_notify' => 0]))->save(false);
    $chat = static function (string $who, int $lead) use ($bot, $admin): CmsCommConversation {
        $event = new BotEvent(BotEvent::MESSAGE, $who, 'private');
        $event->sender = new BotUser($who, 'Анна');
        $event->messageId = '1';
        $event->text = 'Здравствуйте';
        $event->date = time() - 60;
        (new BotIngest($bot, Bots::driver($bot)))->applyEvent($event);
        $chat = CmsCommConversation::find()->andWhere(['thread_key' => (int)$bot->id . ':' . $who])->one();
        (new ChatLinks($admin))->link($chat, 'lead', $lead);
        return $chat;
    };
    $dialog = $chat('8001', $id);
    $contacts = (new SendService($admin))->contacts($sendable, $lead($id));
    $ok(array_column($contacts, 'kind') === ['chat'] && $contacts[0]['value'] === (string)$dialog->id, 'получатель — чат, который привязан к сделке', $contacts);
    $feed = $log($id);
    $key = SendOnce::key();
    [$message, $repeated] = $send($id, 'chat', (string)$dialog->id, $key, null, 'Анна, здравствуйте! Сайт готов.');
    $ok(!$repeated && $message->status === CmsCommMessage::STATUS_QUEUED && str_contains($message->body_text, 'Сайт готов.') && str_contains((string)$message->provider_ref, 'zerno.sites.example.test') && str_contains($message->provider_ref, 'Открыть сайт') && (int)$message->sent_by_user_id === 1, 'сообщение в чате: свой текст сотрудника и кнопка с адресом сайта', $message->attributes);
    $ok($log($id) === $feed + 1, 'оно в ленте сделки');
    $handed = $state($id)['handed'];
    $ok($handed['at'] >= time() - 60 && $handed['by'] === (string)$admin->shortDisplayName && $handed['failed'] === false && str_contains(SiteHandovers::told($handed), 'в очереди'), 'записано, кто и когда передал, и что с сообщением', $handed);
    $count = (int)CmsCommMessage::find()->count();
    [$again, $repeated] = $send($id, 'chat', (string)$dialog->id, $key);
    $ok($repeated && (int)$again->id === (int)$message->id && (int)CmsCommMessage::find()->count() === $count, 'то же окно ещё раз (двойное нажатие, потерянный ответ): то же сообщение, второго нет');
    [$again, $repeated] = $send($id, 'email', 'anna@example.org', $key);
    $ok($repeated && (int)$again->id === (int)$message->id, 'и другим способом из того же окна — тоже');
    $ok(str_contains($errors(static fn() => $send($id, 'chat', (string)$dialog->id))['sendable'] ?? '', 'только что передали') && (int)CmsCommMessage::find()->count() === $count, 'другое окно сразу после: сказано, что уже передали');
    $ok(str_starts_with((new SendService($admin))->find('ready_site', $id)->getSendNotes()[0], 'Сайт уже передан: '), 'в новом окне видно, что сайт уже передан');

    // ---------- what became of the message ----------
    FakeMessengerDriver::reset();
    BotSend::deliver((int)$message->id);
    $ok(count(FakeMessengerDriver::$sent) === 1 && str_contains(SiteHandovers::told($state($id)['handed']), 'отправлено'), 'дошло до мессенджера: в карточке «отправлено»', $state($id)['handed']);
    $db->createCommand()->update(CmsCommMessage::tableName(), ['status' => CmsCommMessage::STATUS_UNKNOWN], ['id' => $message->id])->execute();
    $ok(str_contains(SiteHandovers::told($state($id)['handed']), 'неизвестно') && isset($errors(static fn() => $send($id, 'chat', (string)$dialog->id))['sendable']), 'итог неизвестен: так и сказано, вслепую не повторяем');
    $db->createCommand()->update(CmsCommMessage::tableName(), ['status' => CmsCommMessage::STATUS_FAILED], ['id' => $message->id])->execute();
    $block = SiteTalkAfter::cardBlock($lead($id));
    $ok($state($id)['handed']['failed'] && str_contains($block, 'Не дошёл до клиента') && str_contains($block, 'Передать ещё раз'), 'не ушло: видно в сделке, можно повторить', $block);
    [$second] = $send($id, 'chat', (string)$dialog->id);
    $ok((int)$second->id > (int)$message->id && $state($id)['handed']['failed'] === false, 'повтор после неудачи — новое сообщение');

    // ---------- the bot, the letter, no contacts ----------
    $other = $deal();
    $made = SiteOrders::create($other, ['code' => 'elka']);
    $brief2($made['project'], 'made');
    $dialog2 = $chat('8002', $other);
    $bot->updateAttributes(['is_active' => 0]);
    $count = (int)CmsCommMessage::find()->count();
    $ok($errors(static fn() => $send($other, 'chat', (string)$dialog2->id)) !== [] && $state($other)['handed'] === null && (int)CmsCommMessage::find()->count() === $count, 'бот выключен: отказ, сайт не отмечен переданным');
    $bot->updateAttributes(['is_active' => 1]);
    $free = SendOnce::key();
    $ok($errors(static fn() => $send($other, 'chat', '999999999', $free)) !== [] && $send($other, 'chat', (string)$dialog2->id, $free)[1] === false, 'после отказа то же окно отправляет: ключ не потрачен');

    $mail = $deal();
    $made = SiteOrders::create($mail, ['code' => 'pochta']);
    $brief2($made['project'], 'made');
    $contact('email', $mail, 'anna@example.org');
    $boxes = CmsCommAccount::findMailboxes()->andWhere(['cms_site_id' => $site, 'is_active' => 1])->andWhere(['not', ['cms_comm_connection_id' => null]])->one();
    $ok($boxes !== null, 'на стенде есть ящик для письма');
    CmsCommAccountAccess::deleteAll(['cms_comm_account_id' => $boxes->id, 'cms_user_id' => 1]);
    (new CmsCommAccountAccess(['cms_comm_account_id' => (int)$boxes->id, 'cms_user_id' => 1, 'read_level' => CmsCommAccountAccess::READ_ALL, 'send_level' => CmsCommAccountAccess::SEND_ANY, 'is_default' => 1, 'is_notify' => 0]))->save(false);
    [$letter] = $send($mail, 'email', 'anna@example.org');
    $ok($letter->channel === 'email' && $letter->subject === 'Ваш сайт готов' && str_contains($letter->body_html, 'href="https://pochta.sites.example.test"') && !str_contains($letter->body_html, SendService::PLACEHOLDER_HOST) && $log($mail) >= 1 && $state($mail)['handed'] !== null, 'нет чата — письмо: тема, кнопка с адресом сайта, лента сделки', $letter->body_html);
    $ok($errors(static fn() => $send($mail, 'email', 'client@real.example')) !== [], 'стенд настоящим людям не пишет');

    $bare = $deal();
    $made = SiteOrders::create($bare, ['code' => 'telefon']);
    $brief2($made['project'], 'made');
    $contact('phone', $bare, '+7 900 000-00-77');
    $only = (new SendService($admin))->contacts((new SendService($admin))->find('ready_site', $bare), $lead($bare));
    $ok(array_column($only, 'kind') === ['phone'] && (new SendService($admin))->find('ready_site', $bare)->getSendCopyUrl() === 'https://telefon.sites.example.test', 'есть только телефон: окну есть что дать скопировать');

    // ---------- whose deal ----------
    $worker = $person('Сотрудник', true);
    Yii::$app->authManager->assign(Yii::$app->authManager->getPermission(skeeks\cms\rbac\CmsManager::PERMISSION_ADMIN_ACCESS), $worker);
    Yii::$app->authManager->invalidateCache();
    $as($worker);
    $ok((new SendService(CmsUser::findOne($worker)))->find('ready_site', $bare) === null && SiteHandovers::ofProject($made['project']) === null, 'чужая сделка: ни окна, ни кнопки в чате');
    $db->createCommand()->update('{{%cms_lead}}', ['executor_id' => $worker], ['id' => $bare])->execute();
    $own = CmsUser::findOne($worker);
    $ok((new SendService($own))->find('ready_site', $bare) !== null && $errors(static fn() => $send($bare, 'chat', (string)$dialog->id, null, $own)) !== [], 'сделка своя, но писать в чужой чат нельзя');
    $as(1);
    $plain = $deal(['source_ref' => 'form:' . getmypid()]);
    $ok((new SendService($admin))->find('ready_site', $plain) === null && (new SendService($admin))->find('ready_site', 999999999) === null, 'не заявка на сайт — нечего передавать');

    // ---------- the free days ----------
    $service = static function (array $more = []) use ($db, $site): int {
        $type = (int)(new Query())->from('{{%cms_deal_type}}')->select('id')->scalar();
        $db->createCommand()->insert('{{%cms_deal}}', $more + ['cms_deal_type_id' => $type, 'cms_user_id' => 1, 'name' => 'Быстрый сайт', 'description' => '', 'amount' => 0, 'currency_code' => 'RUB', 'is_periodic' => 1, 'period' => 'year', 'is_active' => 1, 'start_at' => time(), 'created_at' => time()])->execute();
        return (int)$db->lastInsertID;
    };
    $ready = static function (string $code, ?int $service) use ($deal, $brief2, $contact): int {
        $id = $deal();
        $made = SiteOrders::create($id, ['code' => $code]);
        $brief2($made['project'], 'made');
        $service && TestSiteTarget::$services[array_key_last(TestSiteTarget::$sites)] = $service;
        $contact('email', $id, 'anna@example.org');
        return $id;
    };
    $ends = static fn(int $service): ?int => ($v = (new Query())->from('{{%cms_deal}}')->select('end_at')->where(['id' => $service])->scalar()) ? (int)$v : null;
    $status = static fn(CmsCommMessage $m, string $s) => $db->createCommand()->update(CmsCommMessage::tableName(), ['status' => $s], ['id' => $m->id])->execute();
    $open = static fn(int $id) => (new SendService($admin))->find('ready_site', $id);
    $until = SiteHandoverTerm::end(time());
    $day = SiteHandoverWords::day($until);
    $ok(UnitAccount::format('H:i:s', $until) === '23:59:59' && UnitAccount::format('Y-m-d', $until) === UnitAccount::format('Y-m-d', time() + 7 * 86400) && SiteHandoverWords::DAYS === 7, 'семь дней от сегодняшнего, до конца дня');

    $s1 = $service();
    $f1 = $ready('srok', $s1);
    $ok(str_contains($open($f1)->getSendText(), 'бесплатно, до ' . $day) && str_contains(implode($open($f1)->getSendNotes()), 'Сайт будет работать бесплатно до ' . $day), 'дата — в тексте и в окне до нажатия, одна и та же', $open($f1)->getSendNotes());
    [$m1] = $send($f1, 'email', 'anna@example.org');
    $ok($ends($s1) === null && str_contains(SiteTalkAfter::cardBlock($lead($f1)), 'начнутся, когда сообщение уйдёт') && SiteHandoverTerm::settle() === 0 && $ends($s1) === null, 'сообщение в очереди: срок ещё не начался');
    $status($m1, CmsCommMessage::STATUS_SENT);
    $ok(SiteHandoverTerm::settle() === 1 && $ends($s1) === $until && SiteHandoverTerm::settle() === 0, 'сообщение ушло: в услуге та же дата, один раз', [$ends($s1), $until]);
    $ok(str_contains(SiteTalkAfter::cardBlock($lead($f1)), 'Бесплатно до ' . $day), 'в сделке видно, до какого дня');
    $db->createCommand()->update(SiteOrders::TABLE, ['handed_at' => time() - 3 * 86400, 'free_since' => time() - 3 * 86400, 'free_until' => $until - 3 * 86400], ['cms_lead_id' => $f1])->execute();
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $until - 3 * 86400], ['id' => $s1])->execute();
    $ok(str_contains($open($f1)->getSendText(), 'до ' . SiteHandoverWords::day($until - 3 * 86400)) && str_contains(implode($open($f1)->getSendNotes()), 'срок не меняет'), 'повторная передача через три дня: в тексте прежняя дата');
    [$m1] = $send($f1, 'email', 'anna@example.org');
    $status($m1, CmsCommMessage::STATUS_SENT);
    SiteHandoverTerm::settle();
    $ok($ends($s1) === $until - 3 * 86400, 'и срок она не сдвинула');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $until + 30 * 86400], ['id' => $s1])->execute();
    $ok(!str_contains($open($f1)->getSendText(), 'бесплатно') && str_contains(implode($open($f1)->getSendNotes()), 'теперь срок — в услуге'), 'сотрудник продлил услугу: о бесплатных днях больше не говорим');

    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() - 60], ['id' => $s1])->execute();
    $db->createCommand()->update(SiteOrders::TABLE, ['free_until' => time() - 60], ['cms_lead_id' => $f1])->execute();
    $ok(str_contains(SiteTalkAfter::cardBlock($lead($f1)), 'Бесплатные дни закончились') && !str_contains($open($f1)->getSendText(), 'бесплатно'), 'срок прошёл: так и сказано');

    foreach ([CmsCommMessage::STATUS_FAILED => 'не ушло', CmsCommMessage::STATUS_UNKNOWN => 'итог неизвестен'] as $bad => $what) {
        $s = $service();
        $f = $ready('srok-' . $bad, $s);
        [$m] = $send($f, 'email', 'anna@example.org');
        $status($m, $bad);
        $ok(SiteHandoverTerm::settle() === 0 && $ends($s) === null && str_contains(SiteTalkAfter::cardBlock($lead($f)), $bad === CmsCommMessage::STATUS_UNKNOWN ? 'Сообщение дошло' : 'Передал сам'), "сообщение $what: срок не начался, есть чем подтвердить");
        $ok(SiteHandovers::byHand($lead($f)) === null && $ends($s) === $until && str_contains((string)SiteHandovers::byHand($lead($f)), 'уже передан') === ($bad === CmsCommMessage::STATUS_FAILED), 'сотрудник подтвердил: срок начался', [$ends($s), $until]);
        $ok($ends($s) === $until, 'второе подтверждение его не сдвигает');
    }
    $s = $service();
    $f = $ready('rukami', $s);
    $db->createCommand()->delete('{{%cms_lead_email}}', ['cms_lead_id' => $f])->execute();
    $ok($open($f)->getSendByHand()['label'] === 'Передал сам' && SiteHandovers::byHand($lead($f)) === null && $ends($s) === $until && str_contains(SiteTalkAfter::cardBlock($lead($f)), 'отмечено вручную') && $open($f)->getSendByHand() === null, 'только телефон: «Передал сам» начинает срок, второй раз не предлагается');

    // What an employee has set is not ours.
    $bill = $service();
    $db->createCommand()->insert('{{%shop_bill}}', ['shop_pay_system_id' => (int)(new Query())->from('{{%shop_pay_system}}')->select('id')->scalar(), 'amount' => 100, 'currency_code' => 'RUB', 'created_at' => time(), 'code' => 'handover-' . getmypid()])->execute();
    $db->createCommand()->insert('{{%cms_deal2bill}}', ['cms_deal_id' => $bill, 'shop_bill_id' => (int)$db->lastInsertID, 'created_at' => time()])->execute();
    foreach ([['srok-est', $service(['end_at' => $until + 86400]), 'уже есть срок'], ['schet', $bill, 'счёт или оплата'], ['vykl', $service(['is_active' => 0]), 'выключена']] as [$code, $s, $why]) {
        $f = $ready($code, $s);
        $was = $ends($s);
        $ok(!str_contains($open($f)->getSendText(), 'бесплатно') && str_contains(implode($open($f)->getSendNotes()), $why), "$code: срок не предлагаем, в окне видно почему", $open($f)->getSendNotes());
        [$m] = $send($f, 'email', 'anna@example.org');
        $status($m, CmsCommMessage::STATUS_SENT);
        $ok(SiteHandoverTerm::settle() === 0 && $ends($s) === $was, 'и не ставим');
    }
    $s = $service();
    $f = $ready('vybran', $s);
    $db->createCommand()->update(SiteOrders::TABLE, ['code' => null], ['cms_lead_id' => $f])->execute();
    $ok(str_contains(implode($open($f)->getSendNotes()), 'не по этой заявке') && SiteHandovers::byHand($lead($f)) === null && $ends($s) === null, 'сайт был у клиента раньше: его услугу не трогаем');
    $s = $service();
    $f = $ready('uspeli', $s);
    [$m] = $send($f, 'email', 'anna@example.org');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $until + 400 * 86400], ['id' => $s])->execute();
    $status($m, CmsCommMessage::STATUS_SENT);
    $ok(SiteHandoverTerm::settle() === 0 && $ends($s) === $until + 400 * 86400, 'срок поставили, пока письмо шло: остаётся он');

    // The date in the text is the date of the service.
    $s = $service();
    $f = $ready('pravka', $s);
    $chat3 = $chat('8001', $f);
    foreach (['Сайт работает бесплатно до 31 января 2030 года.' => false, 'Бесплатно до 01.02.2030, пользуйтесь.' => false, 'Первые дни бесплатно, до ' . $day . '.' => true, 'Сайт готов, пользуйтесь!' => true, 'Бесплатно до ' . UnitAccount::format('d.m.Y', $until) => true, 'Мы работаем до 20 часов, звоните бесплатно.' => true] as $text => $fine) {
        $ok((SiteHandoverTerm::mismatch($text, $until) === null) === $fine, ($fine ? 'можно: ' : 'чужая дата: ') . $text, SiteHandoverTerm::mismatch($text, $until));
    }
    $ok(str_contains($errors(static fn() => $send($f, 'chat', (string)$chat3->id, null, null, 'Бесплатно до 31 января 2030 года'))['sendable'] ?? '', 'Поставьте эту дату') && $state($f)['handed'] === null, 'другую дату клиенту не обещаем: отказ словами');

    // ---------- the cards ----------
    $block = SiteTalkAfter::cardBlock($lead($bare));
    $ok(str_contains($block, 'Можно передать') && str_contains($block, 'Передать клиенту') && str_contains($block, 'ready_site'), 'в сделке — кнопка рядом с «Где ждёт ответа»');
    $chatOf = (new Query())->from(ChatApi::CHAT)->where(['id' => $made['chat']])->one();
    $card = SiteBrief::view($chatOf);
    $ok($card['handover']['reason'] === null && str_contains($card['handover']['url'], 'ready_site') && $card['handover']['told'] === null, 'на карточке готового брифа — та же кнопка', $card['handover'] ?? null);
    $brief2($made['project'], 'build');
    $ok(!isset(SiteBrief::view($chatOf)['handover']) && str_contains(SiteTalkAfter::cardBlock($lead($bare)), 'Пока не передать') && !str_contains(SiteTalkAfter::cardBlock($lead($bare)), 'Передать клиенту'), 'сайт собирают заново: кнопки нет, видно почему');
    unset(TestSiteTarget::$sites[(int)explode(':', SiteOrders::row($bare)['target'])[1]]);
    $ok(str_contains($state($bare)['reason'], 'Сайта ещё нет'), 'сайт удалили: собирают заново');
    echo "OK: $checks checks\n";
} catch (\Throwable $e) {
    echo get_class($e) . ' ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n";
    $exit = 1;
} finally {
    $transaction->rollBack();
}
exit($exit);
