<?php
/**
 * Fixtures of clients of SkeekS AI for the stand suites: the stand's application with the door open, people, companies, services.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ClientView;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;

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

$db = Yii::$app->db;
$params = &Yii::$app->params['cmsAi'];
$params['limits'] = [];
$params['engines'] = ['codex', 'claude'];
$params['models'] = [
    'secret-fast' => ['title' => 'Vendor Fast', 'engine' => 'codex', 'efforts' => ['low', 'high'], 'input' => 2, 'cached' => 0.1, 'output' => 10],
    'secret-strong' => ['title' => 'Vendor Strong', 'engine' => 'claude', 'input' => 4, 'cached' => 0.2, 'output' => 20],
];
$params['engineModels'] = ['codex' => 'secret-fast', 'claude' => 'secret-strong'];
$params['units'] = ['enabled' => true, 'runEstimate' => 1000];
$params['client'] = ['enabled' => true, 'users' => [], 'defaultModel' => 'standard', 'models' => [
    'fast' => ['title' => 'Быстрая', 'engine' => 'codex', 'model' => 'secret-fast', 'effort' => 'low'],
    'standard' => ['title' => 'Стандартная', 'engine' => 'codex', 'model' => 'secret-fast', 'effort' => 'high'],
    'strong' => ['title' => 'Сильная', 'engine' => 'claude', 'model' => 'secret-strong'],
    'gone' => ['title' => 'Прежняя', 'engine' => 'codex', 'model' => 'no-such-model'],
]];
// What the package's own config adds when the project has the door on: the area of dealAccess, the kind of the notification, the right.
$package = (static function (array $params): array {
    return require dirname(__DIR__, 2) . '/src/config/common.php';
})(['cmsAi' => $params]);
Yii::$app->dealAccess->areas = $package['components']['dealAccess']['areas'] + Yii::$app->dealAccess->areas;
Yii::$app->notifications->kinds = $package['components']['notifications']['kinds'] + (array)Yii::$app->notifications->kinds;

$as = static function (int $user, ?int $space = null): void {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne($user));
    Space::enter(null);
    if ($space !== null) {
        Clients::open((string)$space);
    }
};
$n = 0;
$person = static function (string $name, bool $worker = false) use ($db, &$n): int {
    $db->createCommand()->insert('{{%cms_user}}', ['username' => 'ai-client-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '-' . ++$n, 'auth_key' => bin2hex(random_bytes(8)), 'password_hash' => '!',
        'first_name' => $name, 'last_name' => 'Проверка', 'is_active' => 1, 'is_worker' => (int)$worker, 'cms_site_id' => Yii::$app->skeeks->site->id, 'created_at' => time(), 'updated_at' => time()])->execute();
    return (int)$db->lastInsertID;
};
$phone = static function (int $user, string $value, bool $approved = true) use ($db): void {
    $db->createCommand()->insert('{{%cms_user_phone}}', ['cms_user_id' => $user, 'cms_site_id' => Yii::$app->skeeks->site->id, 'value' => $value, 'is_approved' => (int)$approved, 'created_at' => time(), 'updated_at' => time()])->execute();
};
/** Access of a person to a service or, with a company instead, to all its services: the area of SkeekS AI, [area => level] or 'full'. */
$allow = static function (int $user, ?int $deal, ?int $company = null, $what = null): skeeks\cms\models\CmsClientAccess {
    $grant = new skeeks\cms\models\CmsClientAccess(['cms_user_id' => $user, 'cms_deal_id' => $deal, 'cms_company_id' => $company, 'is_full' => $what === 'full' ? 1 : 0]);
    $what === 'full' || $grant->setLevels($what ?? [Clients::AREA => Clients::LEVEL]);
    if (!$grant->save()) {
        throw new RuntimeException(implode(' ', $grant->getFirstErrors()));
    }
    return $grant;
};
/** A company whose contacts may use its SkeekS AI services; $access false — they are only contacts. */
$company = static function (string $name, array $contacts, bool $access = true) use ($db, $allow): int {
    $db->createCommand()->insert('{{%cms_company}}', ['name' => $name, 'created_by' => 1, 'created_at' => time()])->execute();
    $id = (int)$db->lastInsertID;
    foreach ($contacts as $user) {
        $link = new skeeks\cms\models\CmsCompany2user(['cms_company_id' => $id, 'cms_user_id' => $user, 'is_root' => 0]);
        if (!$link->save()) {
            throw new RuntimeException(implode(' ', $link->getFirstErrors()));
        }
        $access && $allow($user, null, $id);
    }
    return $id;
};
/** A service SkeekS AI with units for a month. */
$service = static function (?int $company, ?int $user, string $name, int $units = 1000000) use ($db): int {
    $db->createCommand()->insert('{{%cms_deal}}', ['cms_deal_type_id' => UnitCrm::dealTypeId(true), 'cms_company_id' => $company, 'cms_user_id' => $user, 'name' => $name, 'is_active' => 1, 'is_periodic' => 1,
        'period' => 'month', 'amount' => 0, 'description' => '', 'start_at' => time(), 'created_by' => 1, 'created_at' => time()])->execute();
    $id = (int)$db->lastInsertID;
    $account = UnitAccount::open($id, 1);
    $units && UnitAccount::grant($account, $units, UnitAccount::formKey(), ['termEnd' => time() + 30 * 86400, 'userId' => 1]);
    return $id;
};
$openType = static function (bool $open = true): void {
    $access = Yii::$app->dealAccess;
    $access->saveTypeOpenLevels((int)UnitCrm::dealTypeId(true), $open ? [Clients::AREA => Clients::LEVEL, 'tasks' => 30, 'billing' => 10] : null);
};
