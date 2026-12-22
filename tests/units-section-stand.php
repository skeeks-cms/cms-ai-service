<?php
/**
 * The section «SkeekS AI» of the services on the local stand: the menu item and the sections only with params
 * cmsAi.units; the list — what an employee sees (only the services available to them, with the real rules of the CRM), the
 * states and the ready tabs, the tones and the order (SQL equals UnitCrm::tone), the search, the facts of a page; the
 * windows of a row are those of the service card; «Добавить» — a service with its account in one operation, the same form
 * sent twice, a client not available, a failure in the middle; the journal of all services and of one — one list, its
 * filters and rights; the service type by its code after a rename, an older core without codes; the resource without
 * «Перенести»; the column of the services list off by default.
 *
 * Everything works on records it creates in one transaction that is rolled back. Needs the migrations of the package
 * applied on the stand. With a skeeks/cms without codes of types and DealResource::$isMovable (OLD_CORE=1) checks that the
 * package works as before.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/units-section-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\controllers\AdminAiUnitEntryController;
use skeeks\cms\ai\service\models\AiUnitAccount;
use skeeks\cms\ai\service\models\AiUnitAccountQuery;
use skeeks\cms\ai\service\models\AiUnitEntry;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitAccountOpenedException;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UnitServiceForm;
use skeeks\cms\deal\DealResource;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsUser;
use yii\db\Query;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require __DIR__ . '/support/projects.php';
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};

// The package config: the menu item only with units set up, the module always.
$package = static fn(array $params): array => (static function () use ($params) {
    return require dirname(__DIR__) . '/src/config/web.php';
})();
$units = ['dealType' => 'SkeekS AI', 'warnShare' => 0.2, 'warnDays' => 3, 'tariffs' => [
    ['code' => 'pro20', 'name' => 'Pro 20', 'price' => 2000, 'days' => 30, 'units' => 10000000],
]];
$off = $package([]);
$on = $package(['cmsAi' => ['units' => $units]]);
$ok(!isset($off['components']['backendAdmin']) && isset($off['modules']['cmsAiService']), 'without cmsAi.units there is no menu item');
$ok(($on['components']['backendAdmin']['menu']['data']['project']['items']['skeeks-ai-units']['url'] ?? null) === ['cmsAiService/admin-ai-unit-account'],
    'with cmsAi.units the item «SkeekS AI» is in the group «Услуги»');

$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-' . ENV, 'params', 'params-web-' . ENV),
], 'params-web-' . ENV);
$settings = $config->get($config->has('web-' . ENV) ? 'web-' . ENV : 'web');
$settings['components']['request']['scriptFile'] = '/app/frontend/web/index.php';
$settings['components']['request']['scriptUrl'] = '/index.php';
$settings['components']['request']['hostInfo'] = 'http://localhost:8080';
$settings['components']['user']['enableSession'] = false;
$settings['components']['session'] = ['class' => yii\web\CacheSession::class, 'cache' => ['class' => yii\caching\ArrayCache::class]];
$settings['components']['backendAdmin']['menu']['data']['project']['items']['skeeks-ai-units'] = $on['components']['backendAdmin']['menu']['data']['project']['items']['skeeks-ai-units'];
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
Yii::$app->params['cmsAi']['units'] = $units;
$db = Yii::$app->db;
if ($db->getTableSchema(UnitAccount::ACCOUNT, true)->getColumn('open_key') === null) {
    throw new RuntimeException('Apply the migrations of the package on the stand first.');
}
$oldCore = (bool)getenv('OLD_CORE');
$ok($oldCore === !property_exists(DealResource::class, 'isMovable') && $oldCore === !UnitCrm::hasTypeCodes(), 'the core of the test: ' . ($oldCore ? 'older' : 'with codes and isMovable'));

$now = time();
$day = 86400;
$admin = CmsUser::findOne(1);
$signIn = static function ($user): void {
    // A fresh component: the access cache of the former user must not answer for this one.
    Yii::$app->set('user', ['class' => get_class(Yii::$app->user), 'identityClass' => CmsUser::class, 'enableSession' => false]);
    Yii::$app->user->setIdentity($user);
};
// The administration as a request starts it: the pages of the lists are drawn with its shell.
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/~sxx/cmsAiService/admin-ai-unit-account';
$_SERVER['REQUEST_METHOD'] = 'GET';
$signIn($admin);
Yii::$app->get('backendAdmin')->run();
/** The section controller as a request opens it, with its query parameters. */
$open = static function (string $route, array $params = []) {
    Yii::$app->request->setQueryParams($params);
    $controller = Yii::$app->createController($route)[0];
    Yii::$app->controller = $controller;
    return $controller;
};
/** The query of a list as the page builds it: the action's own «on init». */
$listQuery = static function ($controller, string $class) {
    $provider = new yii\data\ActiveDataProvider(['query' => $class::find(), 'pagination' => false]);
    $controller->actions()['index']['grid']['on init'](new yii\base\Event(['sender' => (object)['dataProvider' => $provider]]));
    return $provider->query;
};
/** The query with a filter of the page applied. */
$filtered = static function ($controller, string $class, string $field, $value) use ($listQuery) {
    $query = $listQuery($controller, $class);
    $apply = $controller->actions()['index']['filters']['filtersModel']['fields'][$field]['on apply'];
    $apply(new skeeks\cms\queryfilters\QueryFiltersEvent(['field' => (object)['value' => $value], 'dataProvider' => (object)['query' => $query]]));
    return $query;
};

$transaction = $db->beginTransaction();
$exit = 0;
try {
    $signIn($admin);

    // ---- the service type by its code
    if ($oldCore) {
        $type = UnitCrm::dealTypeId(true);
        $ok($type > 0 && UnitCrm::dealTypeId() === $type, 'an older core: the type is found by its name');
    } else {
        $db->createCommand()->update('{{%cms_deal_type}}', ['code' => null], ['code' => UnitCrm::DEAL_TYPE_CODE])->execute();
        $db->createCommand()->update('{{%cms_deal_type}}', ['name' => 'Прежний тип'], ['name' => 'SkeekS AI'])->execute();
        $ok(UnitCrm::dealTypeId() === null, 'no type yet');
        // A type of the former version: only a name. It is found, and gets the code once.
        $db->createCommand()->insert('{{%cms_deal_type}}', ['name' => 'SkeekS AI', 'is_periodic' => 1, 'period' => 'month', 'created_at' => $now])->execute();
        $type = (int)$db->lastInsertID;
        $code = static fn(int $id) => (new Query())->from('{{%cms_deal_type}}')->where(['id' => $id])->select('code')->scalar();
        $ok(UnitCrm::dealTypeId() === $type && $code($type) === null, 'a type without the code is still found by its name, reading changes nothing');
        require_once dirname(__DIR__) . '/src/migrations/m261222_120000_ai_units_section.php';
        ob_start();
        (new m261222_120000_ai_units_section(['db' => $db]))->safeUp();
        ob_end_clean();
        $ok($code($type) === 'skeeks-ai', 'the migration gives the code to the type with the former name');
        $db->createCommand()->update('{{%cms_deal_type}}', ['name' => 'Помощник для сайта'], ['id' => $type])->execute();
        $db->createCommand()->insert('{{%cms_deal_type}}', ['name' => 'SkeekS AI', 'is_periodic' => 1, 'period' => 'month', 'created_at' => $now])->execute();
        $twin = (int)$db->lastInsertID;
        $ok(UnitCrm::dealTypeId() === $type && UnitCrm::dealTypeId(true) === $type, 'the renamed type is found by its code; a new type with the former name does not take its place');
        ob_start();
        (new m261222_120000_ai_units_section(['db' => $db]))->safeUp();
        ob_end_clean();
        $ok($code($twin) === null && $code($type) === 'skeeks-ai', 'the migration run again changes nothing');
        $db->createCommand()->update('{{%cms_deal_type}}', ['code' => null, 'name' => 'SkeekS AI'], ['id' => $type])->execute();
        $db->createCommand()->delete('{{%cms_deal_type}}', ['id' => $twin])->execute();
        $ok(UnitCrm::dealTypeId(true) === $type && $code($type) === 'skeeks-ai', 'the command cms-ai-units/deal-type gives the code too');
        $db->createCommand()->update('{{%cms_deal_type}}', ['name' => 'Помощник для сайта'], ['id' => $type])->execute();
    }

    // ---- «Добавить»: a service with its account in one operation
    $newCompany = static function (string $name) use ($db, $now): int {
        $row = array_diff_key((new Query())->from('{{%cms_company}}')->orderBy(['id' => SORT_ASC])->one(), ['id' => true]);
        $row = array_merge($row, array_intersect_key(['name' => $name, 'created_by' => 1, 'updated_by' => 1, 'created_at' => $now, 'updated_at' => $now], $row));
        $db->createCommand()->insert('{{%cms_company}}', $row)->execute();
        $id = (int)$db->lastInsertID;
        $db->createCommand()->delete('{{%cms_company2manager}}', ['cms_company_id' => $id])->execute();
        return $id;
    };
    $companyA = $newCompany('Ромашка-раздел ' . $now);
    $companyB = $newCompany('Василёк-раздел ' . $now);
    $create = static function (array $post): UnitServiceForm {
        $form = new UnitServiceForm();
        $form->load(['AiUnitService' => $post]);
        $form->commit = true;
        $form->validate();
        return $form;
    };
    $deals = static fn() => (int)(new Query())->from('{{%cms_deal}}')->count();
    $accounts = static fn() => (int)(new Query())->from(UnitAccount::ACCOUNT)->count();
    [$dealsBefore, $accountsBefore] = [$deals(), $accounts()];
    $key = UnitAccount::formKey();
    $form = $create(['form_key' => $key, 'cms_company_id' => (string)$companyA, 'name' => ' SkeekS AI для Ромашки ']);
    $ok(!$form->hasErrors() && $deals() === $dealsBefore + 1 && $accounts() === $accountsBefore + 1, 'one submit: one service and one account ' . json_encode($form->getErrors(), JSON_UNESCAPED_UNICODE));
    $dealA = CmsDeal::findOne((int)$form->deal->id);
    $accountA = (int)$form->accountId;
    $row = UnitCrm::account((int)$dealA->id);
    $ok((int)$dealA->cms_deal_type_id === $type && (int)$dealA->cms_company_id === $companyA && $dealA->name === 'SkeekS AI для Ромашки' && (int)$dealA->is_active === 1
        && $dealA->period === 'month' && !$dealA->end_at && (int)$dealA->created_by === 1 && (int)$row['id'] === $accountA && (int)$row['balance'] === 0,
        'the service of the type with the client, without a term, and its empty account');
    $ok((new Query())->from('{{%cms_log}}')->where(['model_id' => (int)$dealA->id])->andWhere(['like', 'comment', 'Подключён SkeekS AI'])->exists(), 'the feed of the service tells it');
    $again = $create(['form_key' => $key, 'cms_company_id' => (string)$companyA, 'name' => 'SkeekS AI для Ромашки']);
    $ok(!$again->hasErrors() && $again->repeated && (int)$again->deal->id === (int)$dealA->id && $again->accountId === $accountA
        && $deals() === $dealsBefore + 1 && $accounts() === $accountsBefore + 1, 'the same form sent again: the same service, nothing new');
    // The same key at the same moment: the second insert is refused by the unique key, not silently dropped.
    $other = new CmsDeal(['cms_deal_type_id' => $type, 'name' => 'Одновременная', 'cms_company_id' => $companyA, 'is_active' => 1, 'is_periodic' => 1, 'period' => 'month', 'amount' => 0, 'start_at' => $now, 'description' => '']);
    $other->save(false);
    $refused = false;
    try {
        UnitAccount::open((int)$other->id, 1, $key);
    } catch (UnitAccountOpenedException $e) {
        $refused = true;
    }
    $ok($refused && UnitCrm::account((int)$other->id) === null, 'the key opens one account only: a simultaneous submit is rolled back');
    $other->delete();
    foreach ([
        'without a client' => [[], 'cms_company_id'],
        'with both clients' => [['cms_company_id' => (string)$companyA, 'cms_user_id' => '1'], 'cms_company_id'],
        'with an unknown company' => [['cms_company_id' => '999999999'], 'cms_company_id'],
        'without a name' => [['cms_company_id' => (string)$companyA, 'name' => ' '], 'name'],
        'with a broken key' => [['cms_company_id' => (string)$companyA, 'form_key' => 'x'], 'form_key'],
    ] as $what => [$post, $field]) {
        $bad = $create($post + ['form_key' => UnitAccount::formKey(), 'name' => 'x']);
        $ok($bad->hasErrors($field) && $deals() === $dealsBefore + 1, "«Добавить» $what: an error of the field, nothing is created");
    }
    // A failure after the service is saved leaves neither the service nor the account.
    $failing = static function () {
        throw new yii\base\UserException('Сбой проверки');
    };
    yii\base\Event::on(CmsDeal::class, CmsDeal::EVENT_AFTER_INSERT, $failing);
    $bad = $create(['form_key' => UnitAccount::formKey(), 'cms_company_id' => (string)$companyA, 'name' => 'Со сбоем']);
    yii\base\Event::off(CmsDeal::class, CmsDeal::EVENT_AFTER_INSERT, $failing);
    $ok($bad->hasErrors('name') && $deals() === $dealsBefore + 1 && $accounts() === $accountsBefore + 1, 'a failure in the middle leaves no half of the operation');

    // ---- accounts of every state (the services of company B)
    $make = static function (string $name, ?int $end, int $balance, int $granted, int $active = 1) use ($db, $type, $companyB, $now, $day): array {
        $db->createCommand()->insert('{{%cms_deal}}', ['name' => $name, 'cms_deal_type_id' => $type, 'cms_company_id' => $companyB, 'is_active' => $active, 'is_periodic' => 1,
            'is_auto' => 0, 'period' => 'month', 'amount' => 0, 'currency_code' => 'RUB', 'start_at' => $now, 'end_at' => $end, 'created_by' => 1, 'created_at' => $now, 'description' => ''])->execute();
        $deal = (int)$db->lastInsertID;
        $account = UnitAccount::open($deal, 1);
        if ($granted) {
            UnitAccount::adjust($account, $granted, UnitAccount::formKey(), 'Проверка', 1);
            if ($balance !== $granted) {
                UnitAccount::adjust($account, $balance - $granted, UnitAccount::formKey(), 'Проверка', 1);
            }
            $db->createCommand()->update(UnitAccount::ACCOUNT, ['granted' => $granted, 'term_started_at' => $now - $day], ['id' => $account])->execute();
        }
        return [$deal, $account];
    };
    $set = [
        'fine' => $make('Раздел хватает', $now + 20 * $day, 9000, 10000),
        'new' => $make('Раздел пустой', null, 0, 0),
        'low' => $make('Раздел мало', $now + 20 * $day, 1999, 10000),
        'edge' => $make('Раздел ровно порог', $now + 20 * $day, 2000, 10000),
        'expiring' => $make('Раздел скоро', $now + 2 * $day, 9000, 10000),
        'ended' => $make('Раздел закончился', $now - $day, 0, 10000),
        'debt' => $make('Раздел долг', $now + 20 * $day, -500, 10000),
        'off' => $make('Раздел отключён', $now + 20 * $day, 9000, 10000, 0),
    ];
    $byAccount = array_combine(array_column($set, 1), array_keys($set));
    $names = static function ($query) use ($byAccount): array {
        $result = [];
        foreach ($query->all() as $account) {
            if (isset($byAccount[(int)$account->id])) {
                $result[] = $byAccount[(int)$account->id];
            }
        }
        return $result;
    };
    $section = $open('cmsAiService/admin-ai-unit-account');
    $expected = [
        'acting' => ['debt', 'edge', 'expiring', 'fine', 'low', 'new'],
        'low' => ['debt', 'low'],
        'expiring' => ['expiring'],
        'ended' => ['ended', 'off'],
        'debt' => ['debt'],
    ];
    foreach ($expected as $state => $list) {
        $found = $names($filtered($section, AiUnitAccount::class, 'state', $state));
        sort($found);
        $ok($found === $list, "the state «$state»: " . implode(', ', $found));
    }
    $ok(array_keys(AiUnitAccountQuery::states()) === array_keys($expected) && $names($filtered($section, AiUnitAccount::class, 'state', 'unknown')) === [], 'an unknown state gives nothing');

    // The tones and the order: SQL equals PHP, over or in debt first, then ending or low, services switched off last.
    $listed = $listQuery($section, AiUnitAccount::class)->orderBy(['tone_order' => SORT_ASC, 'term_order' => SORT_ASC])->all();
    $rowOptions = $section->actions()['index']['grid']['rowOptions'];
    $classes = [];
    foreach ($listed as $account) {
        $tone = $account->deal && $account->deal->is_active ? ['danger' => 0, 'warning' => 1, '' => 2][$account->getTone($now)] : 3;
        $ok((int)$account->raw_row['tone_order'] === $tone, 'the order of the list agrees with the tone of account ' . $account->id);
        if (isset($byAccount[(int)$account->id])) {
            $classes[$byAccount[(int)$account->id]] = $rowOptions($account)['class'] ?? '';
        }
    }
    $ok($classes['ended'] === 'sx-collection-item--danger' && $classes['debt'] === 'sx-collection-item--danger' && $classes['low'] === 'sx-collection-item--warning'
        && $classes['expiring'] === 'sx-collection-item--warning' && $classes['edge'] === '' && $classes['fine'] === '' && $classes['new'] === '' && $classes['off'] === 'sx-collection-item--disabled',
        'the tones of the rows: ' . json_encode($classes));
    $ok(array_slice(array_keys($classes), 0, 4) === ['ended', 'debt', 'expiring', 'low'] && array_key_last($classes) === 'off', 'the order: ' . implode(', ', array_keys($classes)));

    // The search: the service by its name and number, the client by the search of the CRM.
    $search = static fn(string $word) => $names($listQuery($section, AiUnitAccount::class)->search($word));
    $ok($search('раздел порог') === ['edge'] && $search('№' . $set['low'][0]) === ['low'] && $search((string)$set['low'][0]) === ['low'], 'the search by the service: words of the name, the number');
    $ok(count($search('Василёк-раздел')) === count($set) && $search('Ромашка-раздел') === [] && $search('нет такого клиента') === [], 'the search by the client');

    // The facts of a page: spent in the term only, projects, the last run.
    [, $fine] = $set['fine'];
    $site = (int)(new Query())->from('{{%cms_site}}')->orderBy(['id' => SORT_ASC])->select('id')->scalar();
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => $site])->execute();
    UnitAccount::bindProject($fine, $site, 1);
    testSiteProject($site);
    $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => 1, 'site_id' => $site, 'ai_project_id' => $site, 'title' => 'Проверка раздела', 'engine' => 'codex', 'updated_at' => $now])->execute();
    $chat = (int)$db->lastInsertID;
    $run = static function (int $account, int $created, int $units, ?int $siteId, int $user = 1) use ($db, $chat): int {
        $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $chat, 'role' => 'user', 'text' => 'x', 'created_at' => $created])->execute();
        $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $chat, 'message_id' => (int)$db->lastInsertID, 'request_key' => bin2hex(random_bytes(32)), 'engine' => 'codex',
            'status' => 'succeeded', 'state' => '{}', 'created_by' => $user, 'created_at' => $created, 'updated_at' => $created, 'account_id' => $account])->execute();
        $id = (int)$db->lastInsertID;
        UnitAccount::debit($account, ['site_id' => $siteId, 'ai_project_id' => $siteId] + ChatApi::findRun($id), ['units' => $units, 'basis' => 'tokens', 'model' => 'gpt-6.2-sol', 'images' => 0, 'factor' => 1000000, 'rates' => null]);
        $db->createCommand()->update(UnitAccount::ENTRY, ['created_at' => $created], ['account_id' => $account, 'source' => 'run:' . $id])->execute();
        return $id;
    };
    $run($fine, $now - 5 * $day, 700, $site);
    $last = $run($fine, $now - 60, 300, null);
    $facts = UnitCrm::listFacts([$fine, $set['new'][1]]);
    $ok($facts[$fine]['spent'] === 300 && $facts[$fine]['sites'] === [$site] && (int)$facts[$fine]['run']['id'] === $last && $facts[$set['new'][1]] === ['spent' => 0, 'sites' => [], 'run' => null],
        'the facts of a page: spent since the start of the term, projects, the last run');

    // The page of the list itself: columns, statuses, the tone classes.
    $section = $open('cmsAiService/admin-ai-unit-account', ['findex' => ['q' => 'Василёк-раздел']]);
    $section->action = $section->createAction('index');
    $html = (string)$section->action->run();
    foreach (['Раздел хватает', 'Василёк-раздел', 'Не начислены', 'Долг 500', 'из 10 тыс.', 'Не привязаны', 'sx-collection-item--danger', 'sx-collection-item--warning', 'sx-collection-item--disabled'] as $text) {
        $ok(strpos($html, $text) !== false, "the page of the list shows «{$text}»");
    }
    $ok(strpos($html, 'Ромашки') === false, 'the search of the page is applied');

    // The windows of a row are those of the service card: the same scenario, the same service, no copies.
    $section = $open('cmsAiService/admin-ai-unit-account', ['pk' => (string)$fine]);
    $actions = $section->actions();
    $ok(!isset($actions['update']) && !isset($actions['delete']) && !isset($actions['delete-multi']) && isset($actions['create'], $actions['journal'], $actions['service']), 'an account is not edited or deleted');
    $card = UnitCrmActions::actionsMap();
    foreach ([UnitForm::GRANT => 'Начислить', UnitForm::TOPUP => 'Докупить', UnitForm::ADJUST => 'Корректировка'] as $scenario => $name) {
        $action = $section->createAction($scenario);
        $ok($action->name === $name && $action->isVisible && $action->isAllow && $card[UnitCrmActions::WINDOWS[$scenario]]['class'] === get_class($action), "«{$name}» is an action of the row");
        $action->trigger('initFormModels', new yii\base\Event(['sender' => $action]));
        $ok($action->formModels['units'] instanceof UnitForm && $action->formModels['units']->scenario === $scenario && (int)$action->formModels['units']->deal->id === $set['fine'][0],
            "«{$name}» works on the service of the account");
    }
    $ok(array_keys($section->modelActions) === ['service', 'grant', 'topup', 'adjust'], 'the menu of a row: ' . implode(', ', array_keys($section->modelActions)));
    foreach ([AiUnitAccount::findOne($fine), AiUnitEntry::find()->one()] as $record) {
        $refused = 0;
        foreach (['save', 'delete'] as $method) {
            try {
                $method === 'save' ? $record->save(false) : $record->delete();
            } catch (yii\base\NotSupportedException $e) {
                $refused++;
            }
        }
        $ok($refused === 2, get_class($record) . ' is only read');
    }

    // ---- the journal: one list in two places
    [, $accountDebt] = $set['debt'];
    $journal = $open('cmsAiService/admin-ai-unit-entry');
    $mine = array_merge([$accountA], array_column($set, 1));
    $ids = static fn($query) => array_map('intval', (clone $query)->andWhere(['account_id' => $mine])->orderBy(['cms_ai_unit_entry.id' => SORT_ASC])->select('cms_ai_unit_entry.id')->column());
    $raw = static fn(array $where) => array_map('intval', (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $mine])->andWhere($where)->orderBy('id')->select('id')->column());
    $ok($ids($listQuery($journal, AiUnitEntry::class)) === $raw([]) && count($raw([])) > 10, 'the common journal has the entries of every service');
    $check = static function (string $field, $value, array $where, string $what) use ($filtered, $journal, $ids, $raw, $ok) {
        $found = $ids($filtered($journal, AiUnitEntry::class, $field, $value));
        $ok($found === $raw($where) && $found !== [], "the filter $what: " . count($found));
    };
    $check('deal', (string)$set['fine'][0], ['account_id' => $fine], '«Услуга»');
    $check('company', (string)$companyB, ['account_id' => array_column($set, 1)], '«Компания»');
    $check('kind', ['debit', 'burn'], ['kind' => ['debit', 'burn']], '«Запись», several kinds');
    $check('project', (string)$site, ['ai_project_id' => $site], '«Проект»');
    $hidden = (new Query())->from(\skeeks\cms\ai\service\Projects::TABLE)->where(['<>', 'kind', 'project'])->select('id');
    $check('project', 'none', ['and', ['or', ['ai_project_id' => null], ['ai_project_id' => $hidden]], ['kind' => ['debit', 'refund']]], '«Чаты без проекта» without grants');
    $check('person', '1', ['or', ['user_id' => 1], ['user_id' => null, 'created_by' => 1]], '«Человек»');
    $ok($ids($filtered($journal, AiUnitEntry::class, 'client', '1')) === [], 'the filter «Клиент»: nobody\'s services');
    $period = UnitAccount::format('d.m.Y', $now - 5 * $day);
    $range = AdminAiUnitEntryController::period("$period - $period");
    $ok(UnitAccount::format('d.m.Y H:i:s', $range[0]) === "$period 00:00:00" && UnitAccount::format('d.m.Y H:i:s', $range[1]) === "$period 23:59:59" && AdminAiUnitEntryController::period('чушь') === null,
        'the period is whole days of the CRM');
    $check('period', "$period - $period", ['between', 'created_at', $range[0], $range[1]], '«Период»');
    $ok($ids($listQuery($journal, AiUnitEntry::class)->search('Василёк-раздел')) === $raw(['account_id' => array_column($set, 1)]), 'the search of the journal by the client');

    $deal = CmsDeal::findOne($set['fine'][0]);
    $controller = $open('cms/admin-cms-deal', ['pk' => (string)$deal->id]);
    $controller->action = $controller->createAction('ai-units');
    $html = (string)$controller->action->run();
    foreach (['Юниты SkeekS AI', 'Остаток 8 тыс. юнитов', 'По проектам', 'Из чего посчитано', 'Вернуть', 'поручение №' . $last] as $text) {
        $ok(strpos($html, $text) !== false, "the tab of the service shows «{$text}»");
    }
    $forms = static function (string $html): array {
        preg_match_all('~<form[^>]+action="([^"]+)"~', $html, $m);
        return array_map(static fn(string $url) => urldecode(html_entity_decode($url)), $m[1]);
    };
    $filterForms = array_filter($forms($html), static fn(string $url) => strpos($url, 'ai-units') !== false && strpos($url, 'pk=' . $deal->id) !== false);
    $ok($filterForms !== [] && !array_filter($forms($html), static fn(string $url) => strpos($url, 'admin-ai-unit-entry') !== false), 'the filters of the tab stay in the tab of this service');
    $ok(strpos($html, 'Раздел долг') === false && strpos($html, 'sx-preview-card__related') === false, 'the tab of the service has only its journal and no column of the service');
    $section = $open('cmsAiService/admin-ai-unit-account');
    $section->action = $section->createAction('journal');
    $html = (string)$section->action->run();
    $ok(strpos($html, 'Раздел долг') !== false && strpos($html, 'Раздел хватает') !== false && strpos($html, 'Василёк-раздел') !== false, 'the tab «Журнал юнитов» shows entries of different services with their clients');
    $ok((bool)array_filter($forms($html), static fn(string $url) => strpos($url, 'admin-ai-unit-account/journal') !== false)
        && !array_filter($forms($html), static fn(string $url) => strpos($url, 'admin-ai-unit-entry') !== false), 'and its filters stay in the tab');

    // ---- rights: an employee sees only the services available to them
    $worker = null;
    foreach (CmsUser::find()->andWhere(['is_worker' => 1, 'is_active' => 1])->andWhere(['!=', 'id', 1])->all() as $user) {
        $auth = Yii::$app->authManager;
        if (!$auth->checkAccess($user->id, skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS) && $auth->checkAccess($user->id, skeeks\cms\rbac\CmsManager::PERMISSION_ADMIN_ACCESS)
            && $auth->checkAccess($user->id, UnitCrm::SERVICES_PERMISSION) && !CmsDeal::find()->forManager($user)->andWhere([CmsDeal::tableName() . '.id' => array_column($set, 0)])->exists()) {
            $worker = $user;
            break;
        }
    }
    $ok($worker !== null, 'the stand has an employee with the services section who does not see the services of the test');
    $seen = static fn($user) => array_map('intval', AiUnitAccount::find()->forManager($user)->select('cms_ai_account.id')->column());
    $signIn($worker);
    $section = $open('cmsAiService/admin-ai-unit-account');
    $ok((bool)$section->isAllow, 'the section is open to an employee with the services section');
    $ok(!array_intersect($seen($worker), $mine) && $names($listQuery($section, AiUnitAccount::class)) === [], 'the list: none of the services that are not available');
    $journal = $open('cmsAiService/admin-ai-unit-entry');
    $ok($ids($listQuery($journal, AiUnitEntry::class)) === [] && $ids($filtered($journal, AiUnitEntry::class, 'deal', (string)$set['fine'][0])) === [],
        'the journal: no entries of them, also when the service is named in the filter');
    $items = $journal->actions()['index']['filters']['filtersModel']['fields'];
    $ok(!isset($items['person']['items']()[1]) || AiUnitEntry::find()->forManager()->person(1)->exists(), 'the filter «Человек» names nobody from the services that are not available');
    foreach (['cmsAiService/admin-ai-unit-account'] as $route) {
        $refused = false;
        try {
            $open($route, ['pk' => (string)$fine])->getModel();
        } catch (yii\web\NotFoundHttpException $e) {
            $refused = true;
        }
        $ok($refused, 'a window of an account that is not available: 404');
    }
    $bad = $create(['form_key' => UnitAccount::formKey(), 'cms_company_id' => (string)$companyA, 'name' => 'x']);
    $ok($bad->hasErrors('cms_company_id') && strpos($bad->getFirstError('cms_company_id'), 'недоступна') !== false, 'a service is not created for a company that is not available');
    $bad = $create(['form_key' => $key, 'cms_company_id' => (string)$companyA, 'name' => 'x']);
    $ok($bad->hasErrors() && $bad->deal === null, 'the key of another person opens nothing');

    // One company becomes theirs: exactly its services appear, in the list and in the journal.
    $db->createCommand()->insert('{{%cms_company2manager}}', array_intersect_key(['cms_company_id' => $companyA, 'cms_user_id' => (int)$worker->id, 'created_by' => 1, 'created_at' => $now],
        $db->getTableSchema('{{%cms_company2manager}}')->columns))->execute();
    UnitAccount::adjust($accountA, 5000, UnitAccount::formKey(), 'Виден сотруднику', 1);
    $signIn(CmsUser::findOne((int)$worker->id));
    $visible = array_values(array_intersect($seen($worker), $mine));
    $ok($visible === [$accountA] && CmsDeal::find()->forManager($worker)->andWhere([CmsDeal::tableName() . '.id' => $dealA->id])->exists(), 'a company of the employee: its service and only it');
    $journal = $open('cmsAiService/admin-ai-unit-entry');
    $ok($ids($listQuery($journal, AiUnitEntry::class)) === $raw(['account_id' => $accountA]), 'the journal: the entries of this service only');
    $section = $open('cmsAiService/admin-ai-unit-account', ['pk' => (string)$accountA]);
    $ok((bool)$section->createAction('grant')->isAllow, 'and its windows are open');
    $own = $create(['form_key' => UnitAccount::formKey(), 'cms_company_id' => (string)$companyA, 'name' => 'Своя услуга']);
    $ok(!$own->hasErrors() && (int)$own->deal->created_by === (int)$worker->id && in_array($own->accountId, $seen($worker), true), 'the employee adds a service for their client and sees it');
    Yii::$app->set('user', ['class' => get_class(Yii::$app->user), 'identityClass' => CmsUser::class, 'enableSession' => false]);
    $ok($listQuery($open('cmsAiService/admin-ai-unit-account'), AiUnitAccount::class)->count() == 0 && !AiUnitEntry::find()->forManager()->exists(), 'nobody signed in sees nothing');
    $signIn($admin);

    // ---- the resource that does not move
    $resource = current(array_filter(Yii::$app->get('dealAccess')->resources($deal), static fn($r) => $r->type === UnitCrm::RESOURCE));
    $controller = $open('cms/admin-cms-deal', ['pk' => (string)$deal->id, 'type' => UnitCrm::RESOURCE, 'id' => (string)$resource->id]);
    $view = $controller->renderPartial('@skeeks/cms/views/admin-cms-deal/_client-access', ['model' => $deal]);
    $ok(strpos($view, 'Счёт юнитов №' . $fine) !== false, 'the account is among the resources of the card');
    if (!$oldCore) {
        $ok($resource->isMovable === false && strpos($view, 'move-resource') === false && $controller->movedResource() === null && !$controller->createAction('move-resource')->isAllow,
            'the account says it does not move: no button «Перенести в другую услугу», its window is closed');
    }
    $refused = '';
    try {
        Yii::$app->get('dealAccess')->moveResource(UnitCrm::RESOURCE, $fine, CmsDeal::findOne($set['new'][0]));
    } catch (yii\base\UserException $e) {
        $refused = $e->getMessage();
    }
    $ok(strpos($refused, 'не переносится') !== false, 'a move is refused by the service too');

    // ---- the column of the services list
    $grid = $open('cms/admin-cms-deal')->actions()['index']['grid'];
    $ok(isset($grid['columns']['aiUnits']) && !in_array('aiUnits', $grid['visibleColumns'], true) && $grid['visibleColumns'][2] === 'customName',
        'the column «SkeekS AI» exists and is off by default, the section keeps its own columns');

    // ---- the ready tabs, and the section without params
    $key = 'cmsAiService/admin-ai-unit-account/index';
    $tabs = (new Query())->from('{{%backend_showing}}')->where(['key' => $key, 'cms_site_id' => (int)Yii::$app->skeeks->site->id, 'cms_user_id' => null])->orderBy('priority')->all();
    $states = [];
    foreach ($tabs as $tab) {
        $states[$tab['name']] = yii\helpers\Json::decode($tab['config_jsoned'])['skeeks\cms\backend\widgets\FiltersWidget'][$key]['filterValues']['state'];
    }
    $ok($states === ['Все' => ''] + array_flip(AiUnitAccountQuery::states()), 'the ready tabs are the states of the list: ' . implode(', ', array_keys($states)));
    unset(Yii::$app->params['cmsAi']['units']);
    foreach (['cmsAiService/admin-ai-unit-account', 'cmsAiService/admin-ai-unit-entry'] as $route) {
        $missing = false;
        try {
            $controller = $open($route);
            $controller->beforeAction($controller->createAction('index'));
        } catch (yii\web\NotFoundHttpException $e) {
            $missing = true;
        }
        $ok($missing, "$route without cmsAi.units: 404");
    }
    $ok(UnitAccount::reconcile() === [], 'the journals add up');
} catch (Throwable $e) {
    $exit = 1;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    $transaction->rollBack();
}

if ($exit === 0) {
    echo "OK: $checks checks — the menu item, the type by its code, «Добавить» in one operation and sent twice, states, tones, order, search, "
        . "windows of a row, the journal in two places with its filters, rights, the resource without a move, the column off by default.\n";
}
exit($exit);
