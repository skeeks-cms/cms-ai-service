<?php
/**
 * The CRM side of the SkeekS AI service (step У2-4; platform-plan crm/ai-units.md, 4.5, 4.6, 5.1, 5.4, 6.2, 6.3) on the
 * local stand: the service type and the resource of the account, the windows of the service card (connect, grant, top-up,
 * correction, refund, bind and unbind a project) — a form sent twice grants once, the three rules of the remainder at a
 * renewal with the words shown before saving, refusals as form errors; the term of the service written through the model
 * (its journal sees it); the scheduled pass — the burn waits for a working run and happens once, each warning once per
 * term with one notification; rights — an employee without access to the service sees no block and is refused every
 * window, the actions of the section are those of the package; a project bound to another service; the services list
 * column.
 *
 * Everything works on records it creates in one transaction that is rolled back. Needs the migrations m261221_180000 and
 * m261221_200000 on the stand database.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/units-crm-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UnitMaintenance;
use skeeks\cms\models\CmsDeal;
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
// Tariffs and thresholds of the test (the project gives them in params cmsAi.units).
$settings['params']['cmsAi']['units']['tariffs'] = [
    ['code' => 'start', 'name' => 'Старт', 'price' => 350, 'days' => 7, 'units' => 1750000],
    ['code' => 'pro20', 'name' => 'Pro 20', 'price' => 2000, 'days' => 30, 'units' => 10000000],
];
$settings['params']['cmsAi']['units']['warnShare'] = 0.2;
$settings['params']['cmsAi']['units']['warnDays'] = 3;
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
Yii::$app->params['cmsAi']['units'] = $settings['params']['cmsAi']['units'] + (Yii::$app->params['cmsAi']['units'] ?? []);
if (Yii::$app->db->getTableSchema(UnitAccount::ACCOUNT, true) === null) {
    throw new RuntimeException('Apply the migration m261221_180000 on the stand first.');
}

$db = Yii::$app->db;
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};
$now = time();
$day = 86400;
$balance = static fn(int $account) => (int)UnitAccount::find($account)['balance'];
$kinds = static fn(int $account) => (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account])->orderBy('id')->select('kind')->column();
$dealEnd = static fn(int $deal) => (int)(new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->select('end_at')->scalar();
$admin = \skeeks\cms\models\CmsUser::findOne(1);
$signIn = static function ($user): void {
    Yii::$app->user->setIdentity($user);
};
/** A form of a window, sent as the window sends it: loaded from the post, then validated for the submit. */
$send = static function (string $scenario, CmsDeal $deal, array $post, array $extra = []) use (&$now): UnitForm {
    $form = new UnitForm(['scenario' => $scenario, 'deal' => $deal, 'now' => $extra['now'] ?? $now, 'userId' => 1] + array_diff_key($extra, ['now' => 1]));
    $form->load(['AiUnits' => $post]);
    $form->commit = true;
    $form->validate();
    return $form;
};

$transaction = $db->beginTransaction();
$exit = 0;
try {
    $signIn($admin);
    // The service type «SkeekS AI»: found by its name, created once.
    $type = UnitCrm::dealTypeId(true);
    $ok($type > 0 && UnitCrm::dealTypeId(true) === $type && UnitCrm::dealTypeId() === $type, 'the service type «SkeekS AI» is created once and found by its name');

    // A client company of the test and its services: one of the type, one of another type.
    $company = (new Query())->from('{{%cms_company}}')->orderBy(['id' => SORT_ASC])->one();
    $companyRow = array_diff_key($company, ['id' => true]);
    $companyRow['name'] = 'Проверка SkeekS AI ' . $now;
    $companyRow['created_by'] = 1;
    foreach (['updated_by', 'created_at', 'updated_at'] as $column) {
        if (array_key_exists($column, $companyRow)) {
            $companyRow[$column] = $column === 'updated_by' ? 1 : $now;
        }
    }
    $db->createCommand()->insert('{{%cms_company}}', $companyRow)->execute();
    $companyId = (int)$db->lastInsertID;
    $db->createCommand()->delete('{{%cms_company2manager}}', ['cms_company_id' => $companyId])->execute();
    $newDeal = static function (int $type, ?int $end) use ($db, $companyId, $now): CmsDeal {
        $db->createCommand()->insert('{{%cms_deal}}', ['name' => 'SkeekS AI — проверка', 'cms_deal_type_id' => $type, 'cms_company_id' => $companyId,
            'is_active' => 1, 'is_periodic' => 1, 'is_auto' => 0, 'period' => 'month', 'amount' => 0, 'currency_code' => 'RUB',
            'start_at' => $now, 'end_at' => $end, 'created_by' => 1, 'created_at' => $now, 'description' => ''])->execute();
        return CmsDeal::findOne((int)$db->lastInsertID);
    };
    $deal = $newDeal($type, null);
    $otherType = (int)(new Query())->from('{{%cms_deal_type}}')->where(['!=', 'id', $type])->orderBy('id')->select('id')->scalar();
    $other = $newDeal($otherType, null);
    $ok(UnitCrm::isAiDeal($deal) && !UnitCrm::isAiDeal($other), 'a service of the type and of another type');

    // The block of a service of the type without an account: «Подключить»; nothing for a service of another type.
    $block = UnitCrmActions::block($deal);
    $ok(strpos($block, 'Подключить SkeekS AI') !== false && strpos($block, 'ai-units-connect') !== false && UnitCrmActions::block($other) === '',
        'the card of a service of the type offers «Подключить SkeekS AI», another service shows no block');
    $blocks = \skeeks\cms\widgets\admin\CrmCardBlocksWidget::blocks($deal, \skeeks\cms\widgets\admin\CrmCardBlocksWidget::POSITION_MAIN);
    $ok(isset($blocks['skeeks-ai-units']), 'the block comes through the card blocks event (the package bootstrap)');

    // The actions of the section: hidden windows of the services controller, through its container definition.
    Yii::$app->request->setQueryParams(['pk' => (int)$deal->id]);
    [$controller] = Yii::$app->createController('cms/admin-cms-deal');
    Yii::$app->controller = $controller;
    $actions = $controller->actions();
    $ok(isset($actions['ai-units-grant'], $actions['ai-units-connect'], $actions['ai-units-refund'], $actions['ai-units-bind'], $actions['ai-units'], $actions['ai-units-preview'])
        && isset($actions['index']['grid']['columns']['aiUnits'], $actions['index']['grid']['columns']['contract'])
        && !in_array('aiUnits', $actions['index']['grid']['visibleColumns'], true),
        'the windows, the journal tab and the list column (off by default) are actions of the services section; the section keeps its own columns');
    $allow = static function (string $id) use ($controller): bool {
        return (bool)$controller->createAction($id)->isAllow;
    };
    $ok($allow('ai-units-connect') && !$allow('ai-units-grant') && !$allow('ai-units'), 'without an account: only «Подключить» is allowed');

    // Connect: an empty account and a line in the feed of the service.
    $form = $send(UnitForm::CONNECT, $deal, []);
    $account = UnitCrm::account((int)$deal->id);
    $ok(!$form->hasErrors() && $account !== null && (int)$account['balance'] === 0, 'connect creates an empty account');
    $accountId = (int)$account['id'];
    $feed = static fn(int $deal) => (new Query())->from('{{%cms_log}}')->where(['model_code' => CmsDeal::class, 'model_id' => $deal])
        ->orWhere(['model_id' => $deal, 'model_code' => (new CmsDeal())->skeeksModelCode])->orderBy(['id' => SORT_DESC])->all();
    $ok(strpos((string)$feed((int)$deal->id)[0]['comment'], 'Подключён SkeekS AI') !== false, 'connecting is written into the feed of the service');
    $controller = Yii::$app->createController('cms/admin-cms-deal')[0];
    Yii::$app->controller = $controller;
    $ok(!$allow('ai-units-connect') && $allow('ai-units-grant') && $allow('ai-units') && $allow('ai-units-adjust'), 'with an account: the windows are allowed, «Подключить» is not');

    // The resource of the service; it never moves.
    $resources = Yii::$app->get('dealAccess')->resources($deal);
    $mine = array_values(array_filter($resources, static fn($r) => $r->type === UnitCrm::RESOURCE));
    $ok(count($mine) === 1 && (int)$mine[0]->id === $accountId && (int)$mine[0]->dealId === (int)$deal->id && $mine[0]->url[0] === '/cms/admin-cms-deal/ai-units',
        'the account is a resource of its service (dealAccess), its card is the journal tab');
    $moved = null;
    try {
        Yii::$app->get('dealAccess')->moveResource(UnitCrm::RESOURCE, $accountId, $other);
    } catch (\yii\base\UserException $e) {
        $moved = $e->getMessage();
    }
    $ok($moved !== null && strpos($moved, 'не переносится') !== false && (int)UnitCrm::account((int)$deal->id)['id'] === $accountId,
        'the account does not move to another service');

    // Grant by a tariff: the words before saving, the term through the model, the feed of the service.
    $key = UnitAccount::formKey();
    $preview = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $deal, 'now' => $now]);
    $preview->load(['AiUnits' => ['tariff' => 'pro20', 'form_key' => $key]]);
    $ok($preview->grantSummary() === 'Будет начислено 10 млн юнитов. Услуга действует до ' . UnitCrm::date(UnitAccount::endOfDay($now + 30 * $day), $now) . '.',
        'the words of a grant before saving: amount and the end of the service');
    // Red is for errors only: a number that is not an integer gets one error, not a second «не должно превышать …» (Yii
    // compares a non-number with the range too); the words of the grant are the theme's neutral block, not its accent
    // «info» (pink, like an error); the browser does not demand units and a date when a tariff is chosen.
    $bad = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $deal, 'now' => $now]);
    $bad->load(['AiUnits' => ['units' => '3 млн', 'end_date' => date('Y-m-d', $now + 30 * $day), 'form_key' => $key]]);
    $bad->validate();
    $ok($bad->getErrors() === ['units' => ['Целое число юнитов.']], 'units «3 млн»: one error, «Целое число юнитов.»: ' . json_encode($bad->getErrors(), JSON_UNESCAPED_UNICODE));
    $bad->units = '3 000 000 000 000';
    $bad->clearErrors();
    $bad->validate(['units']);
    $ok($bad->getErrors() === ['units' => ['Не больше триллиона юнитов.']], 'units above the limit: one error in words');
    foreach ([UnitForm::ADJUST => '-', UnitForm::REFUND => 'abc'] as $scenario => $value) {
        $wrong = new UnitForm(['scenario' => $scenario, 'deal' => $deal, 'now' => $now]);
        $wrong->load(['AiUnits' => ['amount' => $value, 'comment' => 'Проверка', 'form_key' => $key]]);
        $wrong->validate(['amount']);
        $ok(count($wrong->getErrors('amount')) === 1, "$scenario: «{$value}» gets one error: " . implode(' / ', $wrong->getErrors('amount')));
    }
    $html = '';
    foreach (UnitCrmActions::fields($preview) as $field) {
        $html .= is_array($field) && isset($field['content']) ? $field['content'] : '';
    }
    $ok(str_contains($html, 'id="sx-ai-units-summary" class="alert alert-default"') && !str_contains($html, 'alert-info'),
        'the words of a grant are a neutral block of the theme (alert-default), not alert-info');
    $clientRules = array_values(array_filter($preview->rules(), static fn($r) => $r[1] === 'required' && in_array($r[0], ['units', 'end_date'], true) && isset($r['when'])));
    $ok(count($clientRules) === 2 && !array_filter($clientRules, static fn($r) => !str_contains((string)($r['whenClient'] ?? ''), 'aiunits-tariff')),
        'units and the date are demanded in the browser only without a tariff (whenClient), as on the server');
    $logBefore = count($feed((int)$deal->id));
    $form = $send(UnitForm::GRANT, $deal, ['tariff' => 'pro20', 'form_key' => $key, 'comment' => 'Оплата по счёту']);
    $ok(!$form->hasErrors() && $balance($accountId) === 10000000 && $dealEnd((int)$deal->id) === UnitAccount::endOfDay($now + 30 * $day)
        && UnitCrm::account((int)$deal->id)['tariff'] === 'pro20', 'a grant by the tariff: its units and its term');
    $logs = array_slice($feed((int)$deal->id), 0, count($feed((int)$deal->id)) - $logBefore);
    $termLogged = false;
    $grantLogged = false;
    foreach ($logs as $log) {
        $termLogged = $termLogged || strpos((string)$log['data'], 'end_at') !== false;
        $grantLogged = $grantLogged || strpos((string)$log['comment'], 'Начисление юнитов SkeekS AI по тарифу «Pro 20»') !== false;
    }
    $ok($termLogged && $grantLogged, 'the new end of the service is an ordinary change in its journal, the grant a line in its feed');

    // The same form sent again: nothing is granted twice, no second line in the feed.
    $count = count($feed((int)$deal->id));
    $again = $send(UnitForm::GRANT, $deal, ['tariff' => 'pro20', 'form_key' => $key, 'comment' => 'Оплата по счёту']);
    $ok(!$again->hasErrors() && !empty($again->entry['repeated']) && $balance($accountId) === 10000000 && $kinds($accountId) === ['grant']
        && count($feed((int)$deal->id)) === $count, 'the same grant form sent twice grants once');
    $bad = $send(UnitForm::GRANT, $deal, ['tariff' => '', 'units' => '', 'form_key' => UnitAccount::formKey()]);
    $ok($bad->hasErrors('units') && $bad->hasErrors('end_date') && $balance($accountId) === 10000000, 'own volume needs units and a date');
    $bad = $send(UnitForm::GRANT, $deal, ['tariff' => 'pro20', 'form_key' => 'form:x']);
    $ok($bad->hasErrors('form_key'), 'a form without its key is refused');

    // Spending, then the three rules of the remainder at a renewal before the end (via the form, with its words).
    UnitAccount::debit($accountId, ['id' => 980000001, 'engine' => 'codex', 'created_by' => 1, 'site_id' => 1, 'ai_project_id' => 1, 'tokens_input' => 1, 'tokens_cached' => 0, 'tokens_output' => 1],
        ['units' => 4000000, 'basis' => 'tokens', 'model' => 'gpt-6.2-sol', 'images' => 0, 'factor' => 1000000, 'rates' => ['input' => 1, 'cached' => 1, 'output' => 1]]);
    $end = $dealEnd((int)$deal->id);
    // cap: 6 млн left, the new package 1,75 млн — 1,75 млн carried, 4,25 млн burnt, the term from the old end.
    $cap = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $deal, 'now' => $now + $day]);
    $cap->load(['AiUnits' => ['tariff' => 'start', 'remainder' => 'cap']]);
    $ok($cap->grantSummary() === 'Будет начислено 1,75 млн юнитов. Из остатка 6 млн переносится 1,75 млн (объём нового пакета), 4,25 млн сгорит. '
        . 'Услуга действует до ' . UnitCrm::date(UnitAccount::endOfDay($end + 7 * $day), $now + $day) . '.', 'cap: the words name what is carried and what burns');
    $form = $send(UnitForm::GRANT, $deal, ['tariff' => 'start', 'remainder' => 'cap', 'form_key' => UnitAccount::formKey()], ['now' => $now + $day]);
    $ok(!$form->hasErrors() && $balance($accountId) === 3500000 && $dealEnd((int)$deal->id) === UnitAccount::endOfDay($end + 7 * $day)
        && (int)UnitCrm::account((int)$deal->id)['granted'] === 3500000, 'cap: no more than the new package carried, the term from the old end');
    // carry: everything carried.
    $end = $dealEnd((int)$deal->id);
    $form = $send(UnitForm::GRANT, $deal, ['tariff' => 'start', 'remainder' => 'carry', 'form_key' => UnitAccount::formKey()], ['now' => $now + 2 * $day]);
    $ok(!$form->hasErrors() && $balance($accountId) === 5250000 && $dealEnd((int)$deal->id) === UnitAccount::endOfDay($end + 7 * $day), 'carry: the whole remainder carried');
    // burn: the remainder burns, the term from the day of the grant.
    $burnForm = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $deal, 'now' => $now + 3 * $day]);
    $burnForm->load(['AiUnits' => ['tariff' => 'start', 'remainder' => 'burn']]);
    $ok(strpos((string)$burnForm->grantSummary(), 'Остаток 5,25 млн сгорит.') !== false, 'burn: the words say the remainder burns');
    $form = $send(UnitForm::GRANT, $deal, ['tariff' => 'start', 'remainder' => 'burn', 'form_key' => UnitAccount::formKey()], ['now' => $now + 3 * $day]);
    $ok(!$form->hasErrors() && $balance($accountId) === 1750000 && $dealEnd((int)$deal->id) === UnitAccount::endOfDay($now + 3 * $day + 7 * $day),
        'burn: the remainder burnt, the term from the day of the grant');
    // Own volume with a chosen date.
    $date = UnitAccount::format('Y-m-d', $now + 40 * $day);
    $form = $send(UnitForm::GRANT, $deal, ['tariff' => '', 'units' => '2 000 000', 'end_date' => $date, 'remainder' => 'carry', 'form_key' => UnitAccount::formKey()]);
    $ok(!$form->hasErrors() && $balance($accountId) === 3750000 && $dealEnd((int)$deal->id) === UnitAccount::endOfDay(UnitAccount::parseDay($date)), 'own volume with a chosen date (spaces in the number)');
    $past = $send(UnitForm::GRANT, $deal, ['tariff' => '', 'units' => '5', 'end_date' => UnitAccount::format('Y-m-d', $now - 2 * $day), 'form_key' => UnitAccount::formKey()]);
    $ok($past->hasErrors('end_date') && $balance($accountId) === 3750000, 'a date in the past is refused');

    // Top-up, correction with a required comment, refund from a journal row — once.
    $form = $send(UnitForm::TOPUP, $deal, ['units' => '250000', 'form_key' => $topKey = UnitAccount::formKey()]);
    $send(UnitForm::TOPUP, $deal, ['units' => '250000', 'form_key' => $topKey]);
    $ok(!$form->hasErrors() && $balance($accountId) === 4000000, 'a top-up sent twice tops up once');
    $form = $send(UnitForm::ADJUST, $deal, ['amount' => '-100000', 'comment' => '', 'form_key' => UnitAccount::formKey()]);
    $ok($form->hasErrors('comment') && $balance($accountId) === 4000000, 'a correction needs a comment');
    $form = $send(UnitForm::ADJUST, $deal, ['amount' => '-100 000', 'comment' => 'Ошибка подключения', 'form_key' => UnitAccount::formKey()]);
    $ok(!$form->hasErrors() && $balance($accountId) === 3900000, 'a correction with a minus');
    $form = $send(UnitForm::REFUND, $deal, ['amount' => '5000000', 'comment' => 'Сбой'], ['run_id' => 980000001]);
    $ok($form->hasErrors('amount') && strpos(implode(' ', $form->getErrors('amount')), 'не больше списанного') !== false, 'a refund over the debit is a form error');
    $form = $send(UnitForm::REFUND, $deal, ['amount' => '', 'comment' => 'Сбой на нашей стороне'], ['run_id' => 980000001]);
    $again = $send(UnitForm::REFUND, $deal, ['amount' => '', 'comment' => 'Сбой на нашей стороне'], ['run_id' => 980000001]);
    $ok(!$form->hasErrors() && !empty($again->entry['repeated']) && $balance($accountId) === 7900000, 'a refund for a run: all of the debit, once');
    $form = $send(UnitForm::REFUND, $deal, ['comment' => 'x'], ['run_id' => 980000099]);
    $ok($form->hasErrors('amount') && strpos(implode(' ', $form->getErrors('amount')), 'не списывались') !== false, 'a refund for a run not debited here is refused');

    // Projects: bind, a project of another service, unbind.
    $sites = array_keys(UnitCrm::siteNames());
    $site = (int)$sites[0];
    $otherAccount = UnitAccount::open((int)$other->id);
    $boundBefore = UnitAccount::projects($otherAccount);
    foreach ((new Query())->from(UnitAccount::PROJECT)->where(['site_id' => $site])->all() as $row) {
        $db->createCommand()->delete(UnitAccount::PROJECT, ['id' => $row['id']])->execute();
    }
    UnitAccount::bindProject($otherAccount, $site);
    $form = $send(UnitForm::BIND, $deal, ['site_id' => (string)$site]);
    $ok($form->hasErrors('site_id') && strpos(implode(' ', $form->getErrors('site_id')), 'другой услуги') !== false
        && UnitAccount::projects($accountId) === [] && in_array($site, UnitAccount::projects($otherAccount), true),
        'a project of another service is not bound: a form error, the binding stays');
    UnitAccount::unbindProject($otherAccount, $site);
    $form = $send(UnitForm::BIND, $deal, ['site_id' => (string)$site]);
    $ok(!$form->hasErrors() && UnitAccount::projects($accountId) === [$site], 'a free project is bound');
    $form = $send(UnitForm::BIND, $deal, ['site_id' => '999999']);
    $ok($form->hasErrors('site_id'), 'a project that does not exist is refused');

    // The block with an account: balance, term, breakdown, projects, journal (a fresh debit with «Вернуть»), actions.
    UnitAccount::debit($accountId, ['id' => 980000002, 'engine' => 'codex', 'created_by' => 1, 'site_id' => $site, 'ai_project_id' => $site, 'tokens_input' => 1, 'tokens_cached' => 0, 'tokens_output' => 1],
        ['units' => 100000, 'basis' => 'time', 'model' => 'gpt-6.2-sol', 'images' => 0, 'factor' => 1000000, 'rates' => null]);
    $block = UnitCrmActions::block($deal);
    foreach (['Остаток', '7,8 млн юнитов', 'оценка по времени', 'Тариф', 'В этом сроке', 'По проектам', 'По людям', 'По подключениям и моделям', 'Весь журнал',
                 'Начислить юниты', 'Докупить', 'Корректировка', 'Привязать проект', 'Отвязать проект', 'Вернуть юниты за поручение', 'ai-units-refund'] as $text) {
        $ok(strpos($block, $text) !== false, "the block shows «{$text}»");
    }
    $form = $send(UnitForm::UNBIND, $deal, [], ['site_id' => $site]);
    $ok(!$form->hasErrors() && UnitAccount::projects($accountId) === [], 'a project is unbound');

    // The services list column: balance and term with the tones of the list.
    $column = UnitCrmActions::column(CmsDeal::findOne((int)$deal->id));
    $ok(strpos($column, '7,8 млн юнитов') !== false && strpos($column, 'до ') !== false && UnitCrmActions::column($newDeal($otherType, null)) === '',
        'the list column: balance and term of a service with an account, empty for others');

    // Rights: an employee who does not see the service sees no block and every window is refused.
    $stranger = null;
    foreach (\skeeks\cms\models\CmsUser::find()->andWhere(['is_worker' => 1, 'is_active' => 1])->andWhere(['!=', 'id', 1])->all() as $user) {
        if (Yii::$app->authManager->checkAccess($user->id, \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            continue;
        }
        if (!CmsDeal::find()->forManager($user)->andWhere([CmsDeal::tableName() . '.id' => (int)$deal->id])->exists()) {
            $stranger = $user;
            break;
        }
    }
    $ok($stranger !== null, 'the stand has an employee who does not see the test service');
    $ok(!UnitCrm::canManage($deal, $stranger) && UnitCrm::canManage($deal, $admin), 'the rights of the service decide: the administrator may, the stranger may not');
    $signIn($stranger);
    $ok(UnitCrmActions::block($deal) === '', 'the stranger sees no block');
    $controller = Yii::$app->createController('cms/admin-cms-deal')[0];
    Yii::$app->controller = $controller;
    $refused = null;
    try {
        $controller->getModel();
    } catch (\yii\web\NotFoundHttpException $e) {
        $refused = $e->getMessage();
    }
    $ok($refused !== null, 'the stranger opens no window of the service: the section answers 404');
    $fake = new class {
        public $controller;
    };
    $fake->controller = new class($deal) {
        public $model;

        public function __construct($deal)
        {
            $this->model = $deal;
        }
    };
    $ok(!UnitCrmActions::allowed($fake, true) && !UnitCrmActions::allowed($fake, false) && !UnitCrmActions::allowed($fake, null),
        'every window is refused to the stranger even with the service loaded');
    $signIn($admin);
    $ok(UnitCrmActions::allowed($fake, true), 'the same check lets the administrator in');

    // The scheduled pass: warnings once per term, then the burn waits for a working run and happens once.
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['warned_at' => null, 'expiry_warned_at' => null], ['id' => $accountId])->execute();
    $acc = UnitCrm::account((int)$deal->id);
    $low = (int)ceil((int)$acc['granted'] * 0.2);
    UnitAccount::adjust($accountId, -((int)$acc['balance'] - $low + 1000), UnitAccount::formKey(), 'До порога');
    $notes = static fn() => (int)(new Query())->from('{{%cms_web_notify}}')->where(['model_id' => (int)$deal->id])
        ->andWhere(['kind' => [UnitMaintenance::KIND_LOW, UnitMaintenance::KIND_EXPIRING]])->count();
    $notesBefore = $notes();
    $ok(in_array($accountId, UnitMaintenance::dueWarnings($now), true), 'the low balance is a warning due');
    $summary = UnitMaintenance::run($now);
    // Other accounts of the stand may be warned by the same pass (inside the transaction): only this one is counted.
    $ok($summary['warned'] >= 1 && UnitCrm::account((int)$deal->id)['warned_at'] !== null, 'the low balance warning is given and marked');
    $ok($notes() === $notesBefore + 1, 'one notification to the employee of the service');
    $summary = UnitMaintenance::run($now + 60);
    $ok(!in_array($accountId, UnitMaintenance::dueWarnings($now + 60), true) && $notes() === $notesBefore + 1 && UnitMaintenance::warn($accountId, $now + 120) === [], 'the low balance warning only once per term');
    $ok(strpos(UnitCrmActions::block($deal), 'Ответственный предупреждён') !== false, 'the card shows the warning was given');
    // The end of the term in three days.
    $termEnd = $dealEnd((int)$deal->id);
    $fired = UnitMaintenance::warn($accountId, $termEnd - 2 * $day);
    $ok(array_keys($fired) === [UnitMaintenance::KIND_EXPIRING] && strpos($fired[UnitMaintenance::KIND_EXPIRING], 'сгорят') !== false
        && UnitMaintenance::warn($accountId, $termEnd - $day) === [], 'the expiry warning three days before the end, once');
    $ok(UnitMaintenance::warn($accountId, $termEnd - 5 * $day) === [], 'no expiry warning earlier than three days');
    // A new grant starts a new term: the warnings may come again.
    $send(UnitForm::GRANT, $deal, ['tariff' => 'start', 'remainder' => 'carry', 'form_key' => UnitAccount::formKey()]);
    $acc = UnitCrm::account((int)$deal->id);
    $ok($acc['warned_at'] === null && $acc['expiry_warned_at'] === null, 'a grant clears the warning marks of the term');

    // The burn: the term is over while a run of the account is working.
    $termEnd = $dealEnd((int)$deal->id);
    $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => 1, 'site_id' => $site, 'ai_project_id' => $site, 'title' => 'Проверка сгорания', 'engine' => 'codex', 'updated_at' => $now])->execute();
    $chat = (int)$db->lastInsertID;
    $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $chat, 'role' => 'user', 'text' => 'x', 'created_at' => $now])->execute();
    $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $chat, 'message_id' => (int)$db->lastInsertID, 'request_key' => str_repeat('d', 64),
        'engine' => 'codex', 'status' => 'running', 'state' => '{}', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        'account_id' => $accountId])->execute();
    $run = (int)$db->lastInsertID;
    $after = $termEnd + 60;
    $left = $balance($accountId);
    $ok(in_array($accountId, UnitMaintenance::dueBurns($after), true), 'the account is due to burn after the end');
    UnitMaintenance::run($after);
    $ok($balance($accountId) === $left && UnitAccount::burn($accountId, $after)['status'] === 'active', 'the burn waits for the working run');
    UnitAccount::debit($accountId, ['site_id' => $site, 'ai_project_id' => $site] + ChatApi::findRun($run), ['units' => 50000, 'basis' => 'tokens', 'model' => 'gpt-6.2-sol',
        'images' => 0, 'factor' => 1000000, 'rates' => null]);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => $after], ['id' => $run])->execute();
    UnitMaintenance::run($after + 900);
    $ok($balance($accountId) === 0 && array_slice($kinds($accountId), -1) === ['burn'], 'after the run is debited from this term the rest burns');
    UnitMaintenance::run($after + 1800);
    $scheduled = (int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $accountId, 'kind' => 'burn'])->andWhere(['like', 'source', 'burn:%', false])->count();
    $ok($scheduled === 1 && !in_array($accountId, UnitMaintenance::dueBurns($after + 1800), true), 'the burn of the term happens once (burn:<end>)');
    $ok(!in_array($accountId, UnitMaintenance::dueWarnings($after + 1800), true), 'no warnings after the end of the term');

    // The journal adds up.
    $ok(UnitAccount::reconcile($accountId) === [], 'the journal of the account adds up');
} catch (Throwable $e) {
    $exit = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    $transaction->rollBack();
}

if ($exit === 0) {
    echo "OK: $checks checks — the service type, the resource that never moves, connect, a grant form sent twice grants once, the words "
        . "before saving, the three remainder rules, the term through the model and the feed, top-up, correction, refund, projects "
        . "(another service's project refused), the block and the list column, rights (a stranger sees no block, windows refused), "
        . "warnings once per term with one notification, the burn waits for a working run and happens once.\n";
}
exit($exit);
