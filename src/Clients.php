<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\deal\DealAccess;
use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * SkeekS AI for clients (platform-plan crm/ai-client.md; step К1-1): the door, the profiles of a person and what the studio sets
 * on a service. A profile is a SkeekS AI service that pays: the person's own (a service without a company) or a company's he is a
 * contact of.
 *
 * Everything is off until the project's params say otherwise:
 *
 *     'cmsAi' => ['client' => [
 *         'enabled' => true,                    // false — for clients there is nothing here (404)
 *         'users' => [15, 27],                  // who may come in while the door is closed to the rest, besides those with a service
 *         'everyone' => false,                  // true — anybody
 *         'models' => ['fast' => ['title' => 'Быстрая', 'engine' => 'codex', 'model' => '…', 'effort' => 'low'], …], // ClientModels
 *         'defaultModel' => 'standard',
 *         'engines' => ['claude-deepseek'],     // connections runs of clients may use at all, whatever else is set (worksOn); none named — any
 *         'spend' => ['perDay' => 15, 'warnPercent' => 70], // dollars a day for all clients, ClientSpend
 *         'pictures' => ['perDay' => 1000, 'perService' => 5, 'engine' => 'codex', 'stopPercent' => 60], // perService — without a tariff; drawn with the studio's connection, ClientPictures
 *         'country' => 'RU',                    // where new services are kept, when servers stand in several countries (Servers)
 *         'storage' => 500,                     // megabytes for all projects of a service without a tariff, none — no bound (ClientStorage)
 *         'cleanup' => ['days' => 5, 'delete' => false, 'since' => null, 'keep' => []], // chats and files after the term, off (ClientCleanup)
 *         'gift' => ['units' => 500000, 'days' => 30, 'perDay' => 20],       // Gifts
 *         'limits' => ['parallel' => 1, 'runsPerDay' => 0, 'runsPerMonth' => 0], // of one service, UsageLimits; `parallel` — without a tariff, ClientQueue
 *         'parallel' => 1,                      // runs of all clients at the executor at once, fewer than its own `runs.maxConcurrent`: the rest is the studio's; the order — ClientQueue
 *         'queueSeconds' => 1800,               // how long a client's run waits for such a place
 *         'notify' => [],                       // employees told of the daily limit of gifts, none — the administrators
 *     ]]
 *
 * Whether a person may use a service is decided by the core's dealAccess alone, by the area AREA: full access, a role or a grant with the
 * area, on the service or on the whole company; the owner of a service without a company has it by the same rules. The type of the
 * service opens the area, the service may close it. This package adds nothing to it (owner, 24.12.2026; crm/ai-client.md, section 12):
 * access to a SkeekS AI service, also one that is over, lets the person in, the loss of it shuts him out. A person without a service
 * comes in only by `users` and `everyone`; his first message makes a personal service (Gifts).
 *
 * Who may use a service that is not his own — a company's — has no personal profile and no gift; a personal service he has already
 * stays the second profile.
 */
final class Clients
{
    /** The access area of dealAccess and its only level. */
    public const AREA = 'skeeks_ai';
    public const LEVEL = DealAccess::LEVEL_ACT;
    public const PERSONAL_KEY = 'personal';
    public const SITE = '{{%cms_ai_space_site}}';

    public const COMPANY_PAYS = 'SkeekS AI открыт вам услугой компании, отдельного личного профиля нет. Выберите профиль компании.';

    private const DEAL = '{{%cms_deal}}';
    private const SOON = 'Доступ к SkeekS AI скоро откроется. Оставьте заявку, и мы напишем, когда можно будет начать.';

    // ---------- the door ----------

    public static function params(): array
    {
        $client = Yii::$app->params['cmsAi']['client'] ?? [];
        return is_array($client) ? $client : [];
    }

    /** Clients pay by units only, so without the accounting there is no door at all. */
    public static function enabled(): bool
    {
        return (self::params()['enabled'] ?? false) === true && UnitGate::enabled() && AiAccess::configured();
    }

    /**
     * Is the door open to this account: named in the project's params, or a service open to him, working or not. One request to the
     * database: it is asked on every operation. services() never asks about the door.
     */
    public static function admits(int $user): bool
    {
        if ($user <= 0 || !self::enabled()) {
            return false;
        }
        $query = self::account($user);
        self::listed($user) || $query->andWhere(['exists', self::services($user)]);
        return $query->exists();
    }

    /**
     * May a run of a client work on this connection. A subscription is the studio's own: its rules do not let it serve other people. So the list
     * stands above the models, the engine of a chat begun before and the engine of a special work: asked when a model is offered (ClientModels),
     * when a run is written (ChatApi::createRun) and before every hand-over of it (RunJobHandler).
     */
    public static function worksOn(string $engine): bool
    {
        $list = self::params()['engines'] ?? null;
        return $list === null || (is_array($list) && in_array($engine, $list, true));
    }

    /** Named in the project's params. */
    public static function listed(int $user): bool
    {
        $client = self::params();
        return ($client['everyone'] ?? false) === true || in_array($user, array_map('intval', (array)($client['users'] ?? [])), true);
    }

    private static function account(int $user): Query
    {
        return (new Query())->from('{{%cms_user}}')->where(['id' => $user, 'is_active' => 1]);
    }

    /** For every operation in a client's space (AiAccess::ensure): the door, then the service. */
    public static function ensure(): void
    {
        if (!self::enabled()) {
            throw new NotFoundHttpException();
        }
        $user = self::user();
        if ($user <= 0) {
            throw new ForbiddenHttpException('Войдите, чтобы продолжить.');
        }
        $deal = (int)Space::current();
        if ($deal !== Space::PERSONAL && self::uses($deal, $user)) {
            return;
        }
        if (!self::admits($user)) {
            throw new DoorClosedException(self::SOON);
        }
        if ($deal !== Space::PERSONAL) {
            throw new NotFoundHttpException('Профиль не найден.');
        }
    }

    /** May the person use the service now; also without a signed-in user (the observer of runs). A service opens the door itself. */
    public static function uses(int $deal, int $user): bool
    {
        return $user > 0 && self::enabled() && self::account($user)->andWhere(['exists', self::services($user)->andWhere(['d.id' => $deal])])->exists();
    }

    /** Has the person a service of a company open to him, working or not: then he has no personal profile without a service and no gift. */
    public static function hasCompany(int $user): bool
    {
        return self::services($user)->andWhere(['not', self::owned($user)])->exists();
    }

    /** SkeekS AI services with an account open to the person by dealAccess, for one service and for the list. */
    private static function services(int $user): Query
    {
        $query = (new Query())->from(['d' => self::DEAL])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.cms_deal_id = d.id')
            ->select(['d.id', 'd.name', 'd.cms_company_id', 'd.cms_user_id', 'd.is_active', 'd.end_at', 'account' => 'a.id', 'a.balance', 'a.granted']);
        $type = UnitCrm::dealTypeId();
        $access = Yii::$app->has('dealAccess') ? Yii::$app->get('dealAccess') : null;
        if ($user <= 0 || $type === null || !$access || !$access->hasArea(self::AREA)) {
            return $query->where('0=1');
        }
        return $query->where(['d.cms_deal_type_id' => $type])->andWhere($access->dealCondition($user, self::AREA, self::LEVEL, 'd'));
    }

    /** The person's own services. One of another person he was given access to counts as a company's: somebody else pays. */
    private static function owned(int $user): array
    {
        return ['and', ['d.cms_company_id' => null], ['d.cms_user_id' => $user]];
    }

    private static function isOwn(array $service, int $user): bool
    {
        return $service['cms_company_id'] === null && (int)$service['cms_user_id'] === $user;
    }

    /**
     * Why nothing new is done in the service now — switched off or its term is over — or null. Its chats and files stay open to
     * read; orders, changes and the sites are closed (Projects, ProjectTargets, UnitGate).
     */
    public static function stopped(int $deal, ?int $now = null): ?string
    {
        $now ??= time();
        $row = (new Query())->from(self::DEAL)->where(['id' => $deal])->select(['is_active', 'end_at'])->one();
        if (!$row || !(int)$row['is_active']) {
            return UnitGate::text('suspended', [], true);
        }
        return $row['end_at'] !== null && (int)$row['end_at'] <= $now ? UnitGate::text('expired', ['end' => (int)$row['end_at'], 'now' => $now, 'until' => ClientCleanup::until($deal, (int)$row['end_at'])], true) : null;
    }

    /**
     * How the person of a request stands, for an employee: [kind, deal, name]. `company` — works at the expense of a company; `personal`
     * — has a service of his own, whatever its state; `contact` — his company has a SkeekS AI service he was given no access to; `none`.
     */
    public static function standing(int $user): array
    {
        $company = self::services($user)->andWhere(['not', self::owned($user)])->orderBy(['d.is_active' => SORT_DESC, 'd.id' => SORT_ASC])->one();
        if ($company) {
            return ['kind' => 'company', 'deal' => (int)$company['id'], 'name' => self::payer($company)];
        }
        // Without the condition of access: a service closed to the client or not connected yet must not get a second one beside it.
        $all = (new Query())->from(['d' => self::DEAL])->where(['d.cms_deal_type_id' => (int)UnitCrm::dealTypeId()]);
        if ($own = (clone $all)->andWhere(self::owned($user))->select('d.id')->orderBy(['d.is_active' => SORT_DESC, 'd.id' => SORT_DESC])->scalar()) {
            return ['kind' => 'personal', 'deal' => (int)$own, 'name' => null];
        }
        $contact = $all->innerJoin(['cu' => '{{%cms_company2user}}'], 'cu.cms_company_id = d.cms_company_id')->andWhere(['cu.cms_user_id' => $user])
            ->select(['d.id', 'd.cms_company_id', 'd.cms_user_id', 'd.name'])->orderBy(['d.is_active' => SORT_DESC, 'd.id' => SORT_ASC])->one();
        return $contact ? ['kind' => 'contact', 'deal' => (int)$contact['id'], 'name' => self::payer($contact)] : ['kind' => 'none', 'deal' => null, 'name' => null];
    }

    /** Who pays for a service that is not the person's own: the company, or the person who owns it. */
    private static function payer(array $service): string
    {
        $name = $service['cms_company_id'] !== null ? (new Query())->from('{{%cms_company}}')->where(['id' => $service['cms_company_id']])->select('name')->scalar()
            : (UnitCrm::userNames([(int)$service['cms_user_id']])[(int)$service['cms_user_id']] ?? null);
        return (string)($name ?: $service['name']);
    }

    // ---------- profiles ----------

    /**
     * Profiles of the signed-in person, company ones first: `key` for open(), `kind` personal|company, `name`, `service`, `active`,
     * `reason` — why no orders are taken, `balance`, `left` — people of ClientLeft, `termEnd`, `termEndText`, `default` — the one opened at the first visit;
     * the personal one without a service yet also has `gift` — [units, days] waiting for the first message, or null. Such a one is
     * only for a person without a service of a company (hasCompany).
     *
     * A service that is over or switched off is shown to somebody who has chats in it, to read them, as the personal profile, and when
     * no service of a company is working: then it says why nothing can be done. So the list is never empty.
     */
    public static function profiles(): array
    {
        self::door();
        $user = self::user();
        $rows = self::services($user)->all();
        $personal = self::personalOf($rows, $user);
        $chats = $rows ? array_map('intval', (new Query())->from(ChatApi::CHAT)->where(['owner_id' => $user, 'space_deal_id' => array_column($rows, 'id')])->select('space_deal_id')->distinct()->column()) : [];
        $others = array_filter($rows, static fn(array $r): bool => !self::isOwn($r, $user));
        $working = (bool)array_filter($others, static fn(array $r): bool => self::stopped((int)$r['id']) === null);
        $result = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $reason = self::stopped($id);
            if ($reason !== null && $id !== $personal && !in_array($id, $chats, true) && ($working || self::isOwn($row, $user))) {
                continue;
            }
            $own = self::isOwn($row, $user);
            $end = $row['end_at'] ? (int)$row['end_at'] : null;
            $result[] = ['key' => (string)$id, 'kind' => $own ? 'personal' : 'company', 'name' => $own ? 'Личный' : self::payer($row),
                'service' => (string)$row['name'], 'active' => $reason === null, 'reason' => $reason, 'balance' => (int)$row['balance'],
                // People without access whose chats he may delete (ClientLeft): 0 for everybody but the one who answers for the service.
                'left' => $own ? 0 : ClientLeft::count($id, $user),
                'termEnd' => $end, 'termEndText' => $end === null ? null : UnitGate::date($end)];
        }
        if ($personal === null && !$others) {
            $reason = Gifts::refusal($user);
            $result[] = ['key' => self::PERSONAL_KEY, 'kind' => 'personal', 'name' => 'Личный', 'service' => null, 'active' => $reason === null, 'reason' => $reason,
                'balance' => 0, 'termEnd' => null, 'termEndText' => null, 'gift' => $reason === null ? Gifts::size() : null];
        }
        usort($result, static fn(array $a, array $b): int => [$a['kind'] !== 'company', !$a['active'], $a['name'], (int)$a['key']] <=> [$b['kind'] !== 'company', !$b['active'], $b['name'], (int)$b['key']]);
        // The first one that works: of a company, then the personal one; none — the first of the list says why.
        $default = (array_values(array_filter($result, static fn(array $p): bool => $p['active']))[0] ?? $result[0])['key'];
        return array_map(static fn(array $p): array => $p + ['default' => $p['key'] === $default], $result);
    }

    /**
     * The entry of a client: the request works in this profile from here on. $key — from profiles(), null — the default one. A number
     * that is not the person's own is 404, the same as one that does not exist.
     */
    public static function open(?string $key = null): string
    {
        self::door();
        $key ??= array_values(array_filter(self::profiles(), static fn(array $p): bool => $p['default']))[0]['key'];
        if ($key === self::PERSONAL_KEY) {
            $deal = self::personal(self::user()) ?? Space::PERSONAL;
            if ($deal === Space::PERSONAL && self::hasCompany(self::user())) {
                // The page was opened before the company got its service: the site asks for the profiles again.
                throw new NotFoundHttpException(self::COMPANY_PAYS);
            }
        } elseif (preg_match('/^[1-9][0-9]{0,8}$/D', $key)) {
            $deal = (int)$key;
        } else {
            throw new BadRequestHttpException('Некорректный профиль.');
        }
        if ($deal !== Space::PERSONAL && !self::uses($deal, self::user())) {
            throw new NotFoundHttpException('Профиль не найден.');
        }
        Space::enter($deal);
        return $deal === Space::PERSONAL ? self::PERSONAL_KEY : (string)$deal;
    }

    /** The person's own service, null — none yet: a working one first, then the one that lasts longest. */
    public static function personal(int $user): ?int
    {
        return self::personalOf(self::services($user)->all(), $user);
    }

    private static function personalOf(array $rows, int $user): ?int
    {
        $own = array_values(array_filter($rows, static fn(array $r): bool => self::isOwn($r, $user)));
        $rank = static fn(array $r): array => [self::stopped((int)$r['id']) === null ? 1 : 0, $r['end_at'] === null ? PHP_INT_MAX : (int)$r['end_at'], (int)$r['id']];
        usort($own, static fn(array $a, array $b): int => $rank($b) <=> $rank($a));
        return $own ? (int)$own[0]['id'] : null;
    }

    /** People of the service who may use it now: for members of a project, for counting. @return int[] */
    public static function people(int $deal): array
    {
        $model = CmsDeal::findOne($deal);
        $table = \skeeks\cms\models\CmsUser::tableName();
        return $model && Yii::$app->get('dealAccess')->hasArea(self::AREA)
            ? array_map('intval', Yii::$app->get('dealAccess')->usersQuery($model, self::AREA, self::LEVEL)->andWhere([$table . '.is_active' => 1])->select($table . '.id')->column()) : [];
    }

    /** The door alone, before a profile is chosen. */
    private static function door(): void
    {
        $was = Space::current();
        Space::enter(Space::PERSONAL);
        try {
            self::ensure();
        } finally {
            Space::enter($was);
        }
    }

    /** Holds the account of the service until the caller's transaction ends: orders of one service are taken one by one. */
    public static function hold(): void
    {
        $account = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => (int)Space::current()])->select('id')->scalar();
        $account && UnitAccount::lock((int)$account);
    }

    // ---------- what the studio sets on a service ----------

    /** Sites opened to the service: [record, name — null when the site is not this client's any more]. */
    public static function sites(int $deal): array
    {
        self::managed($deal);
        return array_map(static function (array $row) use ($deal): array {
            $kind = ProjectTargets::kinds()[$row['kind']] ?? null;
            return ['record' => $row['kind'] . ':' . $row['record_id'], 'name' => $kind ? ($kind->describeFor((int)$row['record_id'], $deal)['name'] ?? null) : null];
        }, (new Query())->from(self::SITE)->where(['cms_deal_id' => $deal])->orderBy(['id' => SORT_ASC])->all());
    }

    /**
     * The studio opens a site to the service: the employee has the right to both, the site is the same client's. A site a project of
     * the studio works with is given up there first, so two assistants never lead one site.
     */
    public static function openSite(int $deal, string $record): void
    {
        $model = self::managed($deal);
        [$code, $id] = ProjectTargets::resolve($record);
        if (ProjectTargets::kinds()[$code]->describeFor($id, $deal) === null) {
            throw new ConflictHttpException('Этот сайт принадлежит другому клиенту: открыть услуге можно только сайт того же клиента.');
        }
        ProjectTargets::exclusive($code, $id, static function () use ($model, $deal, $code, $id): void {
            $now = self::siteSpace($code, $id);
            if ($now === $deal) {
                return;
            }
            if ($now !== null) {
                throw new ConflictHttpException('Этот сайт уже открыт другой услуге SkeekS AI.');
            }
            $holder = ProjectTargets::holder($code, $id);
            if ($holder !== null) {
                $project = Projects::row($holder);
                throw new ConflictHttpException('С этим сайтом работает проект студии' . (Projects::role($project) !== null ? ' «' . $project['name'] . '»' : '') . '. Сначала снимите сайт с этого проекта.');
            }
            Yii::$app->db->transaction(static function () use ($model, $deal, $code, $id): void {
                Yii::$app->db->createCommand()->insert(self::SITE, ['cms_deal_id' => $deal, 'kind' => $code, 'record_id' => $id, 'created_by' => self::user(), 'created_at' => time()])->execute();
                Yii::$app->get('dealAccess')->writeDealLog($model, 'SkeekS AI: услуге открыт сайт №' . $id . '.');
            });
        });
    }

    /** Takes the site back: the client's project stays without it, keys of the runs going now are withdrawn. */
    public static function closeSite(int $deal, string $record): void
    {
        $model = self::managed($deal);
        if (!preg_match('/^([a-z][a-z0-9_]{1,31}):([1-9][0-9]{0,8})$/D', $record, $m)) {
            throw new BadRequestHttpException('Некорректная запись.');
        }
        ProjectTargets::exclusive($m[1], (int)$m[2], static function () use ($model, $deal, $record, $m): void {
            Yii::$app->db->transaction(static function () use ($model, $deal, $record, $m): void {
                if (Yii::$app->db->createCommand()->delete(self::SITE, ['cms_deal_id' => $deal, 'kind' => $m[1], 'record_id' => (int)$m[2]])->execute()) {
                    ProjectTargets::release($record);
                    Yii::$app->get('dealAccess')->writeDealLog($model, 'SkeekS AI: сайт №' . $m[2] . ' закрыт для услуги.');
                }
            });
        });
    }

    /** The service a site is opened to, null — none. */
    public static function siteSpace(string $kind, int $id): ?int
    {
        $deal = (new Query())->from(self::SITE)->where(['kind' => $kind, 'record_id' => $id])->select('cms_deal_id')->scalar();
        return $deal ? (int)$deal : null;
    }

    /** Numbers of the sites opened to the service, by kind. @return int[] */
    public static function siteNumbers(int $deal, string $kind): array
    {
        return array_map('intval', (new Query())->from(self::SITE)->where(['cms_deal_id' => $deal, 'kind' => $kind])->select('record_id')->orderBy('id')->column());
    }

    /** The service with its account, managed by the signed-in employee (UnitCrm::canManage): 404 otherwise. Never from a client's space. */
    public static function managed(int $deal): CmsDeal
    {
        $model = Space::isClient() ? null : CmsDeal::findOne($deal);
        if (!$model || UnitCrm::account($deal) === null || !UnitCrm::isAiDeal($model) || !UnitCrm::canManage($model)) {
            throw new NotFoundHttpException('Услуга SkeekS AI не найдена.');
        }
        return $model;
    }

    private static function user(): int
    {
        return Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int)Yii::$app->user->id : 0;
    }
}
