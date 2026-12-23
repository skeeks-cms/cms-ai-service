<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * The target of a project: the site its assistant manages (platform-plan crm/ai-quick-sites.md, section 3; step З7-1). A
 * project has one, a record is the target of one working project (one in the trash does not count).
 *
 * Two rights meet here, as with links, and neither replaces the other: the project — Projects::require(), the record — its
 * kind (TargetKind::describe). Both are asked on every order, again before a confirmed write (RunTargets). A member without
 * the right to the site works with the files of the project; the site's name and address never reach him.
 *
 * In a client's project the right to the record is not an employee's: the studio has opened the site to the service, the site is the
 * same client's, the person uses the service and it is working (describe() below — the one place).
 *
 * A record is written as `<kind>:<number>`, for example `quick_site:5`.
 */
final class ProjectTargets
{
    public const TABLE = '{{%cms_ai_project_target}}';
    public const FOUND = 20;
    public const NO_RIGHT = 'Сайт этого проекта вам недоступен: он удалён или у вас нет права на него в CRM.';
    public const GONE = 'Сайт этого проекта удалён. Проект, чаты и файлы остались: снимите удалённый сайт в настройках проекта, чтобы подключить другой.';
    private const CLIENT_CLOSED = 'Сайт этого проекта сейчас недоступен. Напишите нам, если он нужен.';
    private const UNKNOWN = 'Состояние сайта сейчас узнать не удалось. Повторите позже.';

    /** Kinds of this installation: params `cmsAiTargets.kinds`. @return array<string,TargetKind> */
    public static function kinds(): array
    {
        return ProjectLinks::registry('cmsAiTargets', TargetKind::class);
    }

    /** The record for the person now, by the rules of the space the project is in; null — none or no right (TargetKind::describe). */
    private static function describe(TargetKind $kind, int $id, int $user, ?int $space): ?array
    {
        if ($space === null) {
            return $kind->describe($id, $user);
        }
        if (Clients::siteSpace($kind->code, $id) !== $space || !Clients::uses($space, $user) || ($info = $kind->describeFor($id, $space)) === null) {
            return null;
        }
        $stopped = Clients::stopped($space);
        $reason = $stopped ?? (is_string($info['reason'] ?? null) ? ClientText::plain($info['reason'], self::CLIENT_CLOSED) : null);
        return ['card' => null, 'reason' => $reason] + ($stopped !== null ? ['state' => TargetKind::CLOSED, 'status' => 'Закрыт'] : []) + $info;
    }

    // ---------- API ----------

    /**
     * The target as the employee may see it, null — the project has none. `closed` — why he cannot work with the site now, null
     * — he can. Without a right to it only `closed` and `canRemove`; otherwise also `kind`, `title` of the kind, `record`,
     * `name`, `url`, `card`, `status`.
     */
    public static function get(int $project): ?array
    {
        return self::view((int)Projects::require($project)['id']);
    }

    /** Gives the project its site; the same one again changes nothing. */
    public static function set(int $project, string $record): array
    {
        Projects::require($project, Projects::EDIT);
        [$kind, $id] = self::resolve($record);
        self::exclusive($kind, $id, static fn() => Yii::$app->db->transaction(static function () use ($project, $kind, $id, $record): void {
            Projects::hold($project);
            Projects::require($project, Projects::EDIT);
            $now = self::row($project);
            if ($now) {
                if ($now['kind'] . ':' . $now['record_id'] !== $record) {
                    throw new ConflictHttpException('У проекта уже есть сайт. Сначала снимите его.');
                }
                return;
            }
            if (!self::claim($project, $kind, $id)) {
                throw new ConflictHttpException(self::takenText($kind, $id));
            }
        }));
        return self::view($project);
    }

    /**
     * Takes the site away: the project, its chats and files stay, keys of the runs going now are withdrawn. One closed to the
     * employee is taken away by an administrator only: nobody else can tell what it is.
     */
    public static function remove(int $project): void
    {
        Projects::require($project, Projects::EDIT);
        $view = self::view($project);
        if ($view === null) {
            return;
        }
        if (!$view['canRemove']) {
            throw new ForbiddenHttpException('Сайт этого проекта вам недоступен. Снять его может администратор.');
        }
        Yii::$app->db->transaction(static function () use ($project): void {
            Projects::hold($project);
            Projects::require($project, Projects::EDIT);
            Yii::$app->db->createCommand()->delete(self::TABLE, ['ai_project_id' => $project])->execute();
            Approval::dropProject($project);
            RunTargets::withdrawProject($project);
        });
    }

    /** Kinds the signed-in employee may choose a site of: [code, title]; empty — the window offers no choice. */
    public static function choice(): array
    {
        $user = (int)Yii::$app->user->id;
        $space = Space::current();
        return array_values(array_map(static fn(TargetKind $kind): array => ['code' => $kind->code, 'title' => $kind->title],
            array_filter(self::kinds(), static fn(TargetKind $kind): bool => $space === null ? $kind->offered($user) : Clients::siteNumbers($space, $kind->code) !== [])));
    }

    /** Sites open to the employee that no working project has: [record, id, name, title of the kind]. */
    public static function search(string $q = ''): array
    {
        AiAccess::ensure();
        $user = (int)Yii::$app->user->id;
        $result = [];
        foreach (self::kinds() as $code => $kind) {
            if (!Space::isClient() && !$kind->offered($user)) {
                continue;
            }
            $taken = (new Query())->from(['t' => self::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = t.ai_project_id')
                ->where(['t.kind' => $code])->andWhere(['<>', 'p.state', Projects::DELETED])->select('t.record_id')->column();
            $q = trim(mb_substr($q, 0, 100));
            $taken = array_map('intval', $taken);
            foreach (Space::isClient() ? self::opened($kind, $q, $user, $taken) : $kind->search($q, self::FOUND, $user, $taken) as $id => $name) {
                $result[] = ['record' => $code . ':' . $id, 'id' => $id, 'name' => $name, 'title' => $kind->title];
            }
        }
        return array_slice($result, 0, self::FOUND);
    }

    /** Sites the studio has opened to the client's service, for search(). @return array<int,string> */
    private static function opened(TargetKind $kind, string $q, int $user, array $except): array
    {
        $result = [];
        foreach (array_diff(Clients::siteNumbers((int)Space::current(), $kind->code), $except) as $id) {
            $name = self::describe($kind, $id, $user, Space::current())['name'] ?? null;
            if ($name !== null && ($q === '' || mb_stripos($name, $q) !== false)) {
                $result[$id] = $name;
            }
        }
        return $result;
    }

    /** The employee's active projects without a site: for «Подключить к существующему проекту» of a card. */
    public static function freeProjects(): array
    {
        $projects = array_filter(Projects::visible(), static fn(array $p): bool => $p['canEdit']);
        $taken = $projects ? (new Query())->from(self::TABLE)->where(['ai_project_id' => array_keys($projects)])->select('ai_project_id')->indexBy('ai_project_id')->column() : [];
        return array_values(array_map(static fn(array $p): array => ['id' => $p['id'], 'name' => $p['name']], array_diff_key($projects, $taken)));
    }

    // ---------- the card of a record ----------

    /** Is it a record of targets, `quick_site:5`: cards of the CRM ask the same of ProjectLinks. */
    public static function knows(string $record): bool
    {
        return isset(self::kinds()[self::parse($record)[0]]);
    }

    /** The kind and number of a card's record; null — targets know nothing of such records. */
    public static function ofModel(object $model): ?string
    {
        foreach (self::kinds() as $code => $kind) {
            if (($id = $kind->numberOf($model)) !== null) {
                return $code . ':' . $id;
            }
        }
        return null;
    }

    /**
     * What the block of the card shows: `project` — [id, name, state] of the site's project when the employee is in it, `other` —
     * who leads it when he is not (nothing of the project), `canUse` — he has the right to the site: may make or attach a
     * project; `closed` — why the site cannot be worked with now. The card has checked that he may see the record. Null — no block.
     */
    public static function card(string $record): ?array
    {
        [$code, $id] = self::parse($record);
        $kind = self::kinds()[$code] ?? null;
        if (!$kind || Space::isClient() || !AiAccess::allowed()) {
            return null;
        }
        $holder = self::holder($code, $id);
        $project = $holder !== null ? Projects::row($holder) : null;
        $mine = $project && Projects::role($project) !== null;
        $info = $kind->describe($id, (int)Yii::$app->user->id);
        if ($info === null && !$project) {
            return null;
        }
        return ['project' => $mine ? ['id' => (int)$project['id'], 'name' => (string)$project['name'], 'state' => (string)$project['state']] : null,
            'other' => $project && !$mine ? Projects::ownerName($project) : null, 'canUse' => $info !== null,
            'closed' => $info !== null && $info['state'] !== TargetKind::READY ? (string)($info['reason'] ?? '') : null];
    }

    /** For «Создать проект» of a card, when it is pressed; the form of ProjectLinks::prepare(), `site` tells them apart. */
    public static function prepare(string $record): array
    {
        AiAccess::ensure();
        [$code, $id] = self::resolve($record);
        $kind = self::kinds()[$code];
        $info = self::describe($kind, $id, (int)Yii::$app->user->id, Space::current()) ?? throw new NotFoundHttpException('Сайт не найден или вам недоступен.');
        return ['record' => ['closed' => false, 'kind' => $code, 'title' => $kind->title, 'record' => $id, 'name' => $info['name'], 'url' => $info['card']],
            'name' => mb_substr($info['name'], 0, Projects::NAME_LENGTH), 'links' => ProjectLinks::describe(self::refs(ProjectLinks::open($kind->links($id)))),
            'site' => true, 'after' => 0, 'projects' => [], 'archived' => [], 'others' => []];
    }

    /**
     * The project of a site: with the site itself, links to what it belongs to and, without a `name`, its name. The site is a key
     * of its own: a repeat, another employee's press and the package that makes a project with every site all get one project;
     * one closed to the employee is 409 with the name of its author. A site still being made is no obstacle: it is closed until ready.
     */
    public static function create(string $record, array $data = []): array
    {
        AiAccess::ensure();
        [$code, $id] = self::resolve($record);
        $data = array_intersect_key($data, ['name' => 1, 'description' => 1]);
        if (!isset($data['name'])) {
            $data['name'] = mb_substr((string)(self::describe(self::kinds()[$code], $id, (int)Yii::$app->user->id, Space::current())['name'] ?? ''), 0, Projects::NAME_LENGTH);
        }
        return Projects::create($data + ['target' => $record, 'links' => ProjectLinks::open(self::kinds()[$code]->links($id))]);
    }

    /**
     * The record is deleted: whoever had it as a site has none now and may take another one; the project, its chats and files stay.
     * For the package of the record, after the deletion; checks no right.
     */
    public static function release(string $record): void
    {
        [$kind, $id] = self::parse($record);
        // Read first, removed by number (claim() tells why).
        foreach ((new Query())->from(self::TABLE)->where(['kind' => $kind, 'record_id' => $id])->all() as $row) {
            Yii::$app->db->transaction(static function () use ($row): void {
                Yii::$app->db->createCommand()->delete(self::TABLE, ['id' => $row['id']])->execute();
                Approval::dropProject((int)$row['ai_project_id']);
                RunTargets::withdrawProject((int)$row['ai_project_id']);
            });
        }
    }

    /** The daily check: targets whose record is gone without release(). @return int targets */
    public static function sweep(): int
    {
        $gone = 0;
        foreach ((new Query())->from(self::TABLE)->select(['kind', 'record_id'])->distinct()->all() as $row) {
            if (self::gone(self::kinds()[$row['kind']] ?? null, (int)$row['record_id'])) {
                self::release($row['kind'] . ':' . $row['record_id']);
                $gone++;
            }
        }
        return $gone;
    }

    /** The working project of a record, whoever leads it: for the package of the record (its card, creation); null — none. */
    public static function projectOf(string $record): ?int
    {
        [$kind, $id] = self::parse($record);
        return self::holder($kind, $id);
    }

    // ---------- for this package ----------

    public static function row(int $project): ?array
    {
        return (new Query())->from(self::TABLE)->where(['ai_project_id' => $project])->one() ?: null;
    }

    /** get() for the caller who has checked the project. */
    public static function view(int $project): ?array
    {
        $state = self::state($project, (int)Yii::$app->user->id);
        if ($state === null) {
            return null;
        }
        $admin = Projects::isAdmin();
        if ($state['info'] === null) {
            // A deleted site hides nothing any more: whoever works in the project may take it away.
            return ['closed' => $state['closed'], 'canRemove' => $admin || $state['closed'] === self::GONE];
        }
        return ['closed' => $state['closed'], 'canRemove' => true, 'kind' => $state['kind'], 'title' => $state['title'], 'record' => $state['record_id'],
            'name' => $state['info']['name'], 'url' => $state['info']['url'], 'card' => $state['info']['card'], 'status' => $state['info']['status']];
    }

    /**
     * The project's target for the employee now: [kind, record_id, title, info — of the kind or null, closed — why he cannot
     * work with it or null]; null — the project has no target. Never fails: a kind that breaks is a closed site.
     */
    public static function state(int $project, int $user): ?array
    {
        $row = self::row($project);
        if (!$row) {
            return null;
        }
        $result = ['kind' => (string)$row['kind'], 'record_id' => (int)$row['record_id'], 'title' => '', 'info' => null];
        $kind = self::kinds()[$row['kind']] ?? null;
        $space = Space::of(Projects::row($project));
        $noRight = $space !== null ? self::CLIENT_CLOSED : self::NO_RIGHT;
        if (!$kind) {
            return $result + ['closed' => $noRight];
        }
        $result['title'] = $kind->title;
        try {
            $info = self::describe($kind, (int)$row['record_id'], $user, $space);
            $info = $info === null ? null : self::info($info);
        } catch (\Throwable $e) {
            Yii::error('SkeekS AI: the target ' . $row['kind'] . ':' . $row['record_id'] . ' was not described: ' . $e->getMessage(), self::class);
            return $result + ['closed' => self::UNKNOWN];
        }
        if ($info === null) {
            return $result + ['closed' => self::gone($kind, (int)$row['record_id']) ? self::GONE : $noRight];
        }
        return ['info' => $info] + $result + ['closed' => $info['state'] === TargetKind::READY ? null
            : ((string)($info['reason'] ?? '') !== '' ? (string)$info['reason'] : 'Сайт сейчас закрыт.')];
    }

    /** A record the employee names, open to him: [kind, number]; anything else is 404. */
    public static function resolve($record): array
    {
        [$kind, $id] = self::parse($record);
        $found = self::kinds()[$kind] ?? null;
        if (!$found || self::describe($found, $id, (int)Yii::$app->user->id, Space::current()) === null) {
            throw new NotFoundHttpException('Сайт не найден или вам недоступен.');
        }
        return [$kind, $id];
    }

    /** The number of the project that has the record; a project in the trash does not count. */
    public static function holder(string $kind, int $id): ?int
    {
        $found = (new Query())->from(['t' => self::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = t.ai_project_id')
            ->where(['t.kind' => $kind, 't.record_id' => $id])->andWhere(['<>', 'p.state', Projects::DELETED])->select('p.id')->scalar();
        return $found ? (int)$found : null;
    }

    /**
     * Writes the record as the project's target; false — another project has it. A project in the trash gives the record up:
     * brought back, it has no site. The caller is inside exclusive() of the record. A site opened to a client's service is given to a
     * project of that service only (Clients::openSite is exclusive() too).
     */
    public static function claim(int $project, string $kind, int $id): bool
    {
        $db = Yii::$app->db;
        if (Clients::siteSpace($kind, $id) !== Space::of(Projects::row($project))) {
            return false;
        }
        // Read first, removed by its number: a DELETE by a missing record would lock the gap and stop the neighbours.
        $trashed = (new Query())->from(['t' => self::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = t.ai_project_id')
            ->where(['t.kind' => $kind, 't.record_id' => $id, 'p.state' => Projects::DELETED])->select(['t.id', 't.ai_project_id'])->one();
        if ($trashed) {
            ['id' => $trashed, 'ai_project_id' => $owner] = $trashed;
            $db->createCommand()->delete(self::TABLE, ['id' => $trashed])->execute();
            Approval::dropProject((int)$owner);
        }
        try {
            $db->createCommand()->insert(self::TABLE, ['ai_project_id' => $project, 'kind' => $kind, 'record_id' => $id, 'created_by' => Yii::$app->user->id, 'created_at' => time()])->execute();
        } catch (\yii\db\IntegrityException $e) {
            return false;
        }
        return true;
    }

    /** One writer of a record's target at a time: several presses of one button wait here, not in a deadlock of the database. */
    public static function exclusive(string $kind, int $id, callable $call)
    {
        $name = 'cms-ai-target-' . $kind . '-' . $id;
        if (!(int)Yii::$app->db->createCommand('SELECT GET_LOCK(:name, 10)', [':name' => $name])->queryScalar()) {
            throw new ConflictHttpException('Проект для этого сайта сейчас создаётся. Повторите через минуту.');
        }
        try {
            return $call();
        } finally {
            Yii::$app->db->createCommand('SELECT RELEASE_LOCK(:name)', [':name' => $name])->queryScalar();
        }
    }

    private static function gone(?TargetKind $kind, int $id): bool
    {
        try {
            return $kind !== null && !$kind->exists($id);
        } catch (\Throwable $e) {
            Yii::error('SkeekS AI: not known whether ' . $kind->code . ':' . $id . ' is there: ' . $e->getMessage(), self::class);
            return false;
        }
    }

    /** `['cms_deal:15']` → rows for ProjectLinks::describe(). */
    private static function refs(array $records): array
    {
        return array_map(static fn(string $r): array => ['kind' => self::parse($r)[0], 'record_id' => self::parse($r)[1]], $records);
    }

    private static function takenText(string $kind, int $id): string
    {
        $holder = self::holder($kind, $id);
        $project = $holder !== null ? Projects::row($holder) : null;
        if (!$project) {
            return !Space::isClient() && Clients::siteSpace($kind, $id) !== null ? 'Этот сайт открыт услуге SkeekS AI клиента. Сначала закройте его там.' : 'Этот сайт уже есть у другого проекта.';
        }
        if (Space::of($project) !== Space::current()) {
            return Space::isClient() ? 'С этим сайтом уже работает другой проект.' : 'С этим сайтом работает проект клиента.';
        }
        return Projects::role($project) !== null ? 'Этот сайт уже ведёт проект «' . $project['name'] . '».' : 'Этот сайт уже ведёт другой проект, вы в нём не участвуете.';
    }

    /** What a kind says, checked: the address is an origin and nothing else. */
    private static function info(array $info): array
    {
        $info += ['name' => '', 'url' => '', 'address' => '', 'card' => null, 'state' => TargetKind::CLOSED, 'status' => '', 'reason' => null];
        $address = rtrim((string)$info['address'], '/');
        if ($info['state'] === TargetKind::READY && !preg_match('~^https?://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$~D', $address)) {
            throw new \InvalidArgumentException('Bad address of a target.');
        }
        if ($info['url'] !== '' && !preg_match('~^https?://[^\s<>"\\\\]+$~D', (string)$info['url'])) {
            throw new \InvalidArgumentException('Bad public address of a target.');
        }
        return ['address' => $address] + $info;
    }

    /** `quick_site:5` → ['quick_site', 5]. */
    private static function parse($record): array
    {
        if (!is_string($record) || !preg_match('/^([a-z][a-z0-9_]{1,31}):([1-9][0-9]{0,8})$/D', $record, $m)) {
            throw new BadRequestHttpException('Некорректная запись.');
        }
        return [$m[1], (int)$m[2]];
    }
}
