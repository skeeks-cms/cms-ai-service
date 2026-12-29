<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\console;

use skeeks\cms\ai\service\ClientModels;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\deal\DealAccess;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/** SkeekS AI for clients: the service type opened to them and what the door looks like now. */
class ClientsController extends Controller
{
    /** Write the change; without it the command only tells what it would do. */
    public bool $apply = false;
    /** Address the sign-in server returns people to, several — through a comma. */
    public ?string $redirect = null;
    /** Make another secret; the former one stops at once. */
    public bool $newSecret = false;
    /** Which of our sites: a number of ClientSite::apps(). */
    public string $client = ClientSite::CLIENT_ID;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['open-type' => ['apply'], 'site' => ['redirect', 'newSecret', 'client']][$actionID] ?? []);
    }

    /**
     * Opens the area «SkeekS AI» in the service type «SkeekS AI»; the same can be done in the type's form, «Что можно открыть
     * клиенту». The other areas keep the level they have now, also when the type had no settings at all.
     */
    public function actionOpenType(): int
    {
        $access = Yii::$app->get('dealAccess');
        $type = UnitCrm::dealTypeId();
        if ($type === null || !$access->hasArea(Clients::AREA)) {
            $this->stderr("Нет типа услуги «SkeekS AI» (cms-ai-units/deal-type) или не включён параметр cmsAi.client.enabled.\n");
            return ExitCode::CONFIG;
        }
        $levels = $access->typeOpenLevels($type) ?? array_map(static fn(array $area): int => $area['openByDefault'] ? $area['max'] : DealAccess::LEVEL_NONE, $access->getAreaList());
        if (($levels[Clients::AREA] ?? 0) >= Clients::LEVEL) {
            $this->stdout("Область «SkeekS AI» уже открыта в типе услуги №$type.\n");
            return ExitCode::OK;
        }
        if (!$this->apply) {
            $this->stdout("Область «SkeekS AI» в типе услуги №$type закрыта. Открыть — с ключом --apply.\n");
            return ExitCode::OK;
        }
        $access->saveTypeOpenLevels($type, [Clients::AREA => Clients::LEVEL] + $levels);
        $this->stdout("Область «SkeekS AI» открыта в типе услуги №$type.\n");
        return ExitCode::OK;
    }

    /**
     * The site with the chat as a client of the sign-in server: made the first time with --redirect=https://…, changed later. The secret is
     * shown once, when it is made (--new-secret makes another); the CRM keeps only its hash. Without options — what is there.
     */
    public function actionSite(): int
    {
        try {
            $client = ClientSite::client($this->client);
            $uris = $this->redirect === null ? null : array_values(array_filter(array_map('trim', explode(',', $this->redirect))));
            $secret = $uris !== null || $this->newSecret || !$client ? ClientSite::save($uris, $this->newSecret, $this->client) : null;
        } catch (\yii\base\InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");
            return ExitCode::USAGE;
        }
        $client = ClientSite::client($this->client);
        $this->stdout('Клиент: ' . $client->client_id . ((int)$client->is_active ? '' : ' (выключен)') . "\nПраво: " . implode(' ', $client->getScopes()) . "\nАдреса возврата: " . implode(', ', $client->getRedirectUris()) . "\n");
        if ($secret !== null) {
            $this->stdout("Секрет (показывается один раз, сохраните в настройках сайта): $secret\n");
        }
        return ExitCode::OK;
    }

    /** Executors of the installation: asks each now and shows what it says. */
    public function actionServers(): int
    {
        $words = ['ok' => 'готов', 'busy' => 'отвечает, занят или не принимает поручений', 'silent' => 'не отвечает', 'key' => 'не принимает наш ключ', 'off' => 'нет адреса или ключа в настройках'];
        $result = \skeeks\cms\ai\service\ServerCheck::run();
        $counts = \skeeks\cms\ai\service\Servers::services();
        foreach ($result as $code => $state) {
            $facts = \skeeks\cms\ai\service\Servers::states()[$code]['facts'];
            $this->stdout($code . ' «' . \skeeks\cms\ai\service\Servers::name($code) . '»: ' . ($words[$state] ?? $state) . ', версия ' . (($facts['version'] ?? '') ?: '?') . ', диск ' . ($facts['disk'] ?? '?') . ' % из ' . ($facts['diskLimit'] ?? '?')
                . ' %, картинки ' . (!empty($facts['images']) ? 'есть' : 'нет') . ', услуг ' . ($counts[$code] ?? 0) . "\n");
        }
        return array_diff($result, ['ok', 'busy']) ? ExitCode::UNAVAILABLE : ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $client = Clients::params();
        $type = UnitCrm::dealTypeId();
        $open = $type !== null && Yii::$app->get('dealAccess')->hasArea(Clients::AREA) && (Yii::$app->get('dealAccess')->typeOpenLevels($type)[Clients::AREA] ?? 0) >= Clients::LEVEL;
        $this->stdout('Вход клиентов: ' . (!Clients::enabled() ? 'выключен' : (($client['everyone'] ?? false) === true ? 'открыт всем' : 'людям с доступом к услуге SkeekS AI и перечисленным в настройках, учётных записей: ' . count((array)($client['users'] ?? [])))) . "\n"
            . 'Область в типе услуги: ' . ($open ? 'открыта' : 'закрыта') . "\n" . 'Модели: ' . (implode(', ', array_map(static fn(array $m): string => $m['title'] . ($m['site'] ? '' : ' (не для проектов с сайтом)'), ClientModels::all())) ?: 'не заданы') . "\n");
        // Numbers only: who comes in through each service, and how many people of the company were given no access to it.
        $deals = $type === null ? [] : (new Query())->from(['d' => '{{%cms_deal}}'])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.cms_deal_id = d.id')->where(['d.cms_deal_type_id' => $type])
            ->select(['d.id', 'd.cms_company_id', 'd.is_active', 'd.end_at'])->orderBy('d.id')->all();
        $this->stdout('Услуги SkeekS AI: ' . count($deals) . "\n");
        foreach ($deals as $deal) {
            $people = Clients::people((int)$deal['id']);
            $line = '  №' . $deal['id'] . ($deal['cms_company_id'] ? ' (компания)' : ' (личная)') . (!(int)$deal['is_active'] ? ', выключена' : ($deal['end_at'] && (int)$deal['end_at'] < time() ? ', закончилась' : '')) . ': с доступом ' . count($people);
            if ($deal['cms_company_id']) {
                $line .= ', контактов компании без доступа ' . (new Query())->from(['cu' => '{{%cms_company2user}}'])->innerJoin(['u' => '{{%cms_user}}'], 'u.id = cu.cms_user_id')
                    ->where(['cu.cms_company_id' => $deal['cms_company_id'], 'u.is_active' => 1])->andWhere(['not in', 'u.id', $people])->count('DISTINCT u.id');
            }
            $this->stdout($line . "\n");
        }
        return ExitCode::OK;
    }
}
