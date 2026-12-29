<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;

/**
 * Projects of SkeekS AI (platform-plan crm/ai-projects.md; step П1): the records, their API for the window and other
 * packages, and — the one place for every entry point — the rights on them.
 *
 * Kinds: `project` — an ordinary one; `personal` — the hidden folder of an employee's chats without a project, one per
 * employee and site; `common` — the hidden former project of a site. The hidden ones only hold chats: they are in no
 * list, have no memory, members or files of their own, and answer 404 as projects to everybody.
 *
 * Rights (section 4). A member sees the project, its files and memory and changes them (VIEW, EDIT); the author and an
 * administrator (`PERMISSION_ROLE_ADMIN_ACCESS`) also manage it (MANAGE): name, members, archive, trash. Anybody else gets
 * 404, as for another employee's chat. A chat belongs to its owner alone, an administrator included; what lies in the
 * chat's project — its draft, attachments, new runs, the executor's calls — also needs the owner to be in the project now
 * (ofChat). An archived project is read only, one in the trash is seen only by those who may bring it back.
 *
 * Spaces (platform-plan crm/ai-client.md; Space). A project belongs to the studio or to one SkeekS AI service of a client, for
 * good. It is found only from its own space: anywhere else it is 404 and in no list, for an administrator too — he has no role
 * in a client's project. In a client's space the author and the members are people of the service (Clients::uses) and lose the
 * project with it; while the service is stopped its projects are read only.
 *
 * Every entry point calls require() for a project number and ofChat() for a chat; nothing else decides.
 */
final class Projects
{
    public const TABLE = '{{%cms_ai_project}}';
    public const MEMBER = '{{%cms_ai_project_member}}';
    public const LINK = '{{%cms_ai_project_link}}';

    public const PROJECT = 'project';
    public const PERSONAL = 'personal';
    public const COMMON = 'common';

    public const ACTIVE = 'active';
    public const ARCHIVED = 'archived';
    public const DELETED = 'deleted';

    public const VIEW = 'view';
    public const EDIT = 'edit';
    public const MANAGE = 'manage';

    public const NAME_LENGTH = 120;
    public const DESCRIPTION_LENGTH = 2000;
    public const MAX_MEMBERS = 200;
    /** Reason of a trash entry made by deleting the project itself (not only its files). */
    public const TRASH_REASON = 'project_deleted';
    /** Source keys of projects made from a card: `card:<kind>:<number>:<the last project of the record before it>` (ProjectLinks). */
    public const CARD_KEY = 'card';

    private const LOST = 'Вы больше не участник проекта этого чата. Переписка сохранена, но файлы и новые поручения недоступны — попросите автора проекта добавить вас.';

    // ---------- rights ----------

    public static function row(int $id): ?array
    {
        return (new Query())->from(self::TABLE)->where(['id' => $id])->one() ?: null;
    }

    /** An administrator of the installation; $user null — the signed-in one. In a client's space there are none: he is a client there. */
    public static function isAdmin(?int $user = null): bool
    {
        if (Space::isClient()) {
            return false;
        }
        if ($user === null || (Yii::$app->has('user') && !Yii::$app->user->isGuest && (int)Yii::$app->user->id === $user)) {
            return Yii::$app->has('user') && !Yii::$app->user->isGuest && Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
        }
        return Yii::$app->authManager->checkAccess($user, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
    }

    /** Who the employee is in an ordinary project: owner, admin, member; null — nobody (and always in a hidden one). */
    public static function role(array $project, ?int $user = null): ?string
    {
        $user ??= self::user();
        if ($project['kind'] !== self::PROJECT || $user <= 0) {
            return null;
        }
        if ((int)$project['owner_id'] === $user) {
            return 'owner';
        }
        if (Space::of($project) === null && self::isAdmin($user)) {
            return 'admin';
        }
        return (new Query())->from(self::MEMBER)->where(['ai_project_id' => (int)$project['id'], 'user_id' => $user])->exists() ? 'member' : null;
    }

    private static function manages(array $project): bool
    {
        return in_array(self::role($project), ['owner', 'admin'], true);
    }

    /**
     * An ordinary project of this site for the signed-in employee with the right asked for: 404 when he is not in it (or
     * there is none), 403 without the right, 409 when the project is archived or in the trash. With $lock its row is held
     * (shared) until the caller's transaction ends, so an archive or a deletion waits for what is being written.
     */
    public static function require(int $id, string $need = self::VIEW, bool $lock = false): array
    {
        AiAccess::ensure();
        $project = $lock ? self::shared($id) : self::row($id);
        $role = $project && (int)$project['site_id'] === self::site() && Space::of($project) === Space::current() ? self::role($project) : null;
        $manages = in_array($role, ['owner', 'admin'], true);
        if ($role === null || ($project['state'] === self::DELETED && !$manages)) {
            throw new NotFoundHttpException('Проект не найден.');
        }
        if ($need === self::MANAGE && !$manages) {
            throw new ForbiddenHttpException('Управлять проектом может его автор или администратор.');
        }
        if ($need === self::EDIT) {
            self::ensureWorking($project);
        }
        return $project;
    }

    /**
     * The project of the employee's own chat (the caller found the chat by its owner). VIEW — its files and attachments,
     * EDIT — new runs and changes of the draft. A hidden project holds the chat without any further right.
     */
    public static function ofChat(array $chat, string $need = self::VIEW, bool $lock = false): array
    {
        $project = $lock ? self::shared((int)$chat['ai_project_id']) : self::row((int)$chat['ai_project_id']);
        $refusal = self::refusal($project, $chat);
        if ($refusal !== null) {
            throw new ForbiddenHttpException($refusal);
        }
        if ($need === self::EDIT) {
            self::ensureWorking($project);
        }
        return $project;
    }

    /** Why the chat's owner may not work in the chat's project now, or null; also without a signed-in user (the observer). */
    public static function chatRefusal(array $chat): ?string
    {
        return self::refusal(self::row((int)$chat['ai_project_id']), $chat);
    }

    private static function refusal(?array $project, array $chat): ?string
    {
        $user = (int)$chat['owner_id'];
        $space = Space::of($chat);
        if ($project === null || Space::of($project) !== $space) {
            return 'Проект этого чата не найден.';
        }
        if ($space !== null && !Clients::uses($space, $user)) {
            return 'Доступ к этой услуге SkeekS AI закрыт.';
        }
        switch ($project['kind']) {
            case self::PERSONAL:
                return (int)$project['owner_id'] === $user ? null : self::LOST;
            case self::COMMON:
                return null;
        }
        return self::role($project, $user) === null ? self::LOST : null;
    }

    /** The project may be changed now; a client's one — while his service is working. */
    private static function ensureWorking(array $project): void
    {
        self::ensureActive($project);
        self::ensureService(Space::of($project));
    }

    private static function ensureService(?int $space): void
    {
        if ($space !== null && ($stopped = Clients::stopped($space)) !== null) {
            throw new ConflictHttpException($stopped);
        }
    }

    private static function ensureActive(array $project): void
    {
        if ($project['state'] === self::ARCHIVED) {
            throw new ConflictHttpException('Проект в архиве — он открыт только для чтения. Верните его из архива, чтобы продолжить работу.');
        }
        if ($project['state'] === self::DELETED) {
            throw new ConflictHttpException('Проект в корзине. Верните его, чтобы продолжить работу.');
        }
    }

    private static function shared(int $id): ?array
    {
        return Yii::$app->db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE id = :id LOCK IN SHARE MODE', [':id' => $id])->queryOne() ?: null;
    }

    /** Holds the row of the project until the caller's transaction ends; who may do what is still asked of require(). */
    public static function hold(int $id): void
    {
        Yii::$app->db->createCommand('SELECT id FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
    }

    private static function user(): int
    {
        return Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int)Yii::$app->user->id : 0;
    }

    private static function site(): int
    {
        return (int)Yii::$app->skeeks->site->id;
    }

    // ---------- hidden projects and the former project of a site ----------

    /** The hidden project of the employee's chats without a project; made with the first of them. A client has one in each service ($space). */
    public static function personal(int $site, int $user, ?int $space = null): int
    {
        $key = 'personal:' . $site . ':' . $user . ($space !== null ? ':' . $space : '');
        $find = static fn() => (new Query())->from(self::TABLE)->where(['source_key' => $key])->select('id')->scalar();
        if ($id = $find()) {
            return (int)$id;
        }
        // The time limit the administrator set for the former common project goes on for its successors.
        $minutes = $space !== null ? null : (new Query())->from(self::TABLE)->where(['id' => $site, 'kind' => self::COMMON])->select('run_minutes')->scalar();
        self::insert(['space_deal_id' => $space, 'site_id' => $site, 'kind' => self::PERSONAL, 'name' => 'Чаты без проекта', 'owner_id' => $user, 'source_key' => $key, 'run_minutes' => $minutes ?: null]);
        return (int)$find();
    }

    /**
     * The former project of the current site (its number is the site's), when it became an ordinary one and the employee is
     * in it: the project of a call that names none. Null otherwise.
     */
    public static function siteProject(): ?array
    {
        $project = Space::isClient() ? null : self::row(self::site());
        return $project && $project['state'] !== self::DELETED && self::role($project) !== null ? $project : null;
    }

    /** Writes a project unless its source_key exists already (then nothing is written): true — this call has made it. */
    private static function insert(array $fields): bool
    {
        if (!empty($fields['space_deal_id']) && Servers::many()) {
            // The server of a service is changed only while it has no project (Servers::set): one of the two comes first.
            return Yii::$app->db->transaction(static function () use ($fields): bool {
                $account = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $fields['space_deal_id']])->select('id')->scalar();
                $account && UnitAccount::lock((int)$account);
                return self::write($fields);
            });
        }
        return self::write($fields);
    }

    private static function write(array $fields): bool
    {
        $row = $fields + ['instructions' => '', 'skills' => '', 'revision' => 0, 'state' => self::ACTIVE, 'created_at' => time()];
        $columns = array_keys($row);
        $params = [];
        foreach ($columns as $i => $column) {
            $params[':v' . $i] = $row[$column];
        }
        return Yii::$app->db->createCommand('INSERT INTO ' . self::TABLE . ' (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_keys($params))
            . ') ON DUPLICATE KEY UPDATE id = id', $params)->execute() === 1;
    }

    // ---------- API ----------

    /**
     * Projects the employee sees, by name: active (the default), archived, or those in the trash he may bring back.
     * `chats` — his own chats in it. An administrator sees every project of the site, never other people's chats.
     */
    public static function list(string $state = self::ACTIVE): array
    {
        AiAccess::ensure();
        if (!in_array($state, [self::ACTIVE, self::ARCHIVED, self::DELETED], true)) {
            throw new BadRequestHttpException('Неизвестное состояние проекта.');
        }
        $projects = self::seen([$state]);
        $trash = $state === self::DELETED ? self::trashEntries(array_map('intval', array_column($projects, 'id'))) : [];
        $chats = (new Query())->from(ChatApi::CHAT)->where(['owner_id' => self::user(), 'site_id' => self::site(), 'space_deal_id' => Space::current()])
            ->select(['n' => 'COUNT(*)', 'ai_project_id'])->groupBy('ai_project_id')->indexBy('ai_project_id')->column();
        $result = [];
        foreach ($projects as $project) {
            $entry = $trash[(int)$project['id']] ?? null;
            // Its files are gone for good: there is nothing to bring back.
            if ($entry === null || $entry['state'] !== 'purged') {
                $result[] = self::info($project, $project['role'], $entry ?? []) + ['chats' => (int)($chats[$project['id']] ?? 0)];
            }
        }
        return $result;
    }

    /**
     * Every project the employee may open, in any state: [number => [id, name, state, role, canEdit, canManage, createdAt]].
     * For lists that have to tell many projects apart at once (ChatList); one query, no counters and no descriptions.
     */
    public static function visible(): array
    {
        AiAccess::ensure();
        $result = $deleted = [];
        foreach (self::seen([self::ACTIVE, self::ARCHIVED, self::DELETED]) as $project) {
            $id = (int)$project['id'];
            $result[$id] = array_intersect_key(self::info($project, $project['role'], []), array_flip(['id', 'name', 'state', 'role', 'canEdit', 'canManage', 'createdAt']));
            if ($project['state'] === self::DELETED) {
                $deleted[] = $id;
            }
        }
        foreach (self::trashEntries($deleted) as $id => $entry) {
            if ($entry['state'] === 'purged') {
                unset($result[$id]);
            }
        }
        return $result;
    }

    /** Rows of the ordinary projects of this space open to the signed-in employee, by name, each with his `role` in it. */
    private static function seen(array $states): array
    {
        $user = self::user();
        $admin = self::isAdmin();
        $query = (new Query())->from(['p' => self::TABLE])->where(['p.site_id' => self::site(), 'p.space_deal_id' => Space::current(), 'p.kind' => self::PROJECT, 'p.state' => $states])
            ->select(['p.id', 'p.site_id', 'p.kind', 'p.name', 'p.description', 'p.state', 'p.state_at', 'p.owner_id', 'p.created_at']);
        if (!$admin) {
            $mine = (new Query())->from(self::MEMBER)->where(['user_id' => $user])->select('ai_project_id');
            // One in the trash is seen only by its author.
            $query->andWhere(['or', ['p.owner_id' => $user], ['and', ['p.id' => $mine], ['<>', 'p.state', self::DELETED]]]);
        }
        return array_map(static fn(array $p) => $p + ['role' => (int)$p['owner_id'] === $user ? 'owner' : ($admin ? 'admin' : 'member')],
            $query->orderBy(['p.name' => SORT_ASC, 'p.id' => SORT_ASC])->all());
    }

    /**
     * Projects linked to a record, for its card (ProjectLinks::card): `projects` — active ones the employee is in, `archived`
     * — his ones in the archive, `others` — names of the authors of active ones closed to him. One query.
     */
    public static function linked(string $kind, int $record): array
    {
        $user = self::user();
        $admin = self::isAdmin();
        $rows = (new Query())->from(['l' => self::LINK])->innerJoin(['p' => self::TABLE], 'p.id = l.ai_project_id')
            ->leftJoin(['m' => self::MEMBER], ['and', 'm.ai_project_id = p.id', ['m.user_id' => $user]])->leftJoin(['u' => '{{%cms_user}}'], 'u.id = p.owner_id')
            ->where(['l.kind' => $kind, 'l.record_id' => $record, 'p.site_id' => self::site(), 'p.space_deal_id' => Space::current(), 'p.kind' => self::PROJECT, 'p.state' => [self::ACTIVE, self::ARCHIVED]])
            ->select(['p.id', 'p.name', 'p.state', 'p.owner_id', 'member' => 'm.id', 'owner' => self::NAME])->orderBy(['p.name' => SORT_ASC, 'p.id' => SORT_ASC])->all();
        $result = ['projects' => [], 'archived' => [], 'others' => []];
        foreach ($rows as $row) {
            if ($admin || (int)$row['owner_id'] === $user || $row['member'] !== null) {
                $result[$row['state'] === self::ACTIVE ? 'projects' : 'archived'][] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
            } elseif ($row['state'] === self::ACTIVE) {
                $result['others'][] = $row['owner'] !== null ? (string)$row['owner'] : 'другой сотрудник';
            }
        }
        $result['others'] = array_values(array_unique($result['others']));
        return $result;
    }

    /** The last project linked to the record or made from its card, in any state; 0 — there was none. */
    public static function lastOf(string $kind, int $record): int
    {
        $db = Yii::$app->db;
        return max((int)(new Query())->from(self::LINK)->where(['kind' => $kind, 'record_id' => $record])->max('ai_project_id', $db),
            (int)(new Query())->from(self::TABLE)->where(['like', 'source_key', addcslashes(self::CARD_KEY . ':' . $kind . ':' . $record . ':', '_') . '%', false])->max('id', $db));
    }

    /** The project's page: what list() gives, members, the time limit of a run, who pays, links and what can be linked; isAdmin — may hand the project over. */
    public static function get(int $id): array
    {
        $project = self::require($id);
        return self::info($project) + ['members' => self::members($id), 'runMinutes' => ProjectRulesStore::runMinutes($id),
            'account' => self::accountInfo($project), 'target' => ProjectTargets::view($id), 'targetKinds' => ProjectTargets::choice(), 'links' => ProjectLinks::rows($id), 'linkKinds' => ProjectLinks::choice(), 'isAdmin' => self::isAdmin()];
    }

    /**
     * What the window shows of a project everywhere: no counters, no members; $role and $trash (its trash entry, empty —
     * none) — when the caller knows them already. `stateAt` — since when it is in this state.
     */
    public static function info(array $project, ?string $role = null, ?array $trash = null): array
    {
        $role ??= self::role($project);
        $trash ??= $project['state'] === self::DELETED ? self::trashEntry((int)$project['id']) : null;
        return ['id' => (int)$project['id'], 'name' => (string)$project['name'], 'description' => (string)$project['description'], 'state' => (string)$project['state'],
            'role' => $role, 'canEdit' => $role !== null && $project['state'] === self::ACTIVE, 'canManage' => in_array($role, ['owner', 'admin'], true),
            'owner' => $project['owner_id'] !== null ? (int)$project['owner_id'] : null, 'createdAt' => (int)$project['created_at'],
            'stateAt' => (int)($project['state_at'] ?? 0)]
            + ($trash && $trash['state'] === 'trashed' ? ['until' => (int)$trash['purge_at']] : []);
    }

    /**
     * A new project; its author is the signed-in employee. `name`; `description`, `members` (user numbers), `key` — the
     * window's key of this creation: a repeat returns the project made the first time. `links` — records it is about,
     * `['cms_deal:15', 'cms_company:3']`, each open to the employee (else 404 and no project); written together with the
     * project, so there is never one without them. A repeat adds none.
     *
     * `target` — the site the project manages, `quick_site:5` (ProjectTargets), open to the employee. A site has one working
     * project, so it is a key of its own: when there is one already, that project is the answer, whichever key was given.
     *
     * Another package (a project made from a CRM record) passes $sourceKey, `<kind>:<number>` of its own record: one
     * record has one project whoever creates it. A project that exists but is closed to the employee answers 409 with its
     * author's name — so nobody makes a second one.
     *
     * A client's project belongs to the service he works in now; before his first message there is none to make it in (Gifts).
     */
    public static function create(array $data, ?string $sourceKey = null): array
    {
        AiAccess::ensure();
        $space = Space::current();
        if ($space === Space::PERSONAL) {
            throw new ConflictHttpException('Сначала напишите первое сообщение: с ним появятся бесплатные юниты и можно будет создавать проекты.');
        }
        self::ensureService($space);
        $user = self::user();
        $fields = self::fields($data + ['name' => '']);
        $key = $sourceKey;
        if ($key !== null) {
            if (!preg_match('/^[a-z][a-z0-9_-]{1,30}:[A-Za-z0-9:_-]{1,60}$/D', $key) || preg_match('/^(personal|user|cms_project):/', $key)) {
                throw new \InvalidArgumentException('Bad source key of a project.');
            }
        } elseif (($data['key'] ?? '') !== '') {
            if (!is_string($data['key']) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $data['key'])) {
                throw new BadRequestHttpException('Некорректный ключ создания проекта.');
            }
            // The employee's own space of keys: another person's project is never found by a key of the window.
            $key = 'user:' . $user . ':' . ($space !== null ? $space . ':' : '') . $data['key'];
        }
        $members = array_diff(self::ids($data['members'] ?? []), [$user]);
        $db = Yii::$app->db;
        $prior = static fn() => $key === null ? null : (new Query())->from(self::TABLE)->where(['source_key' => $key])->select('id')->scalar();
        $links = empty($data['links']) || $prior() ? [] : ProjectLinks::resolve($data['links']);
        $target = empty($data['target']) || $prior() ? null : ProjectTargets::resolve($data['target']);
        // Null comes back when another project took the site at the same moment: nothing of this one is written.
        $write = static fn(): ?int => $db->transaction(static function ($db) use ($fields, $key, $user, $members, $links, $target, $prior, $space): ?int {
            if ($found = $prior()) {
                return (int)$found;
            }
            $made = self::insert($fields + ['site_id' => self::site(), 'space_deal_id' => $space, 'kind' => self::PROJECT, 'owner_id' => $user, 'source_key' => $key]);
            // A repeat at the same moment waited for the first one's row and wrote nothing.
            $id = $key !== null ? (int)$db->createCommand('SELECT id FROM ' . self::TABLE . ' WHERE source_key = :k LOCK IN SHARE MODE', [':k' => $key])->queryScalar()
                : (int)$db->getLastInsertID();
            if (!$made) {
                return $id;
            }
            if ($target && !ProjectTargets::claim($id, ...$target)) {
                $db->getTransaction()->rollBack();
                return null;
            }
            foreach ($members as $member) {
                self::join($id, $member, $user, $space);
            }
            ProjectLinks::write($id, $links);
            return $id;
        });
        $id = $target ? ProjectTargets::exclusive($target[0], $target[1], static fn(): ?int => ProjectTargets::holder(...$target) ?? $write()) : $write();
        $project = self::row($id ?? (int)ProjectTargets::holder(...$target));
        if (!$project) {
            throw new ConflictHttpException('Проект для этого сайта сейчас создаётся. Повторите через минуту.');
        }
        $id = (int)$project['id'];
        if (Space::of($project) !== $space) {
            // Whose it is on the other side is nobody's business here.
            throw new ConflictHttpException($space !== null ? 'С этим сайтом уже работает другой проект.' : 'Проект уже есть, его ведёт клиент.');
        }
        if ((int)$project['site_id'] !== self::site() || self::role($project) === null) {
            throw new ConflictHttpException('Проект уже есть, его ведёт ' . self::ownerName($project) . '.');
        }
        return self::get($id);
    }

    /**
     * Changes of the project: `name`, `description`, `runMinutes` — the author or an administrator; `account` (the unit
     * account that pays, null — the installation's) — also only one whose service the employee manages; `owner` — an
     * administrator hands the project over. A client changes the name and the description only: he pays with his own service, the
     * time limit is the studio's.
     */
    public static function update(int $id, array $data): array
    {
        $project = self::require($id, self::MANAGE);
        if (Space::isClient() && array_diff_key($data, ['name' => 1, 'description' => 1])) {
            throw new ForbiddenHttpException('Изменить можно только название и описание проекта.');
        }
        if ($project['state'] === self::DELETED) {
            self::ensureActive($project);
        }
        $changes = self::fields(array_intersect_key($data, ['name' => 1, 'description' => 1]));
        if (array_key_exists('owner', $data) && (int)$data['owner'] !== (int)$project['owner_id']) {
            if (!self::isAdmin()) {
                throw new ForbiddenHttpException('Передать проект другому может администратор.');
            }
            $changes['owner_id'] = self::eligible((int)$data['owner'], Space::of($project));
        }
        if (array_key_exists('account', $data)) {
            $account = $data['account'] === null || $data['account'] === '' ? null : (int)$data['account'];
            $was = $project['account_id'] === null ? null : (int)$project['account_id'];
            if ($account !== $was && (($account !== null && !self::paysFor($account)) || ($was !== null && !self::isAdmin() && !self::paysFor($was)))) {
                throw new ForbiddenHttpException('Выбрать можно только услугу SkeekS AI, которой вы управляете.');
            }
            // Every next run asks the project for its payer (UnitGate::accountFor); the runs going now keep theirs.
            $changes['account_id'] = $account;
        }
        Yii::$app->db->transaction(static function () use ($id, $project, $changes, $data) {
            $db = Yii::$app->db;
            if ($changes) {
                $db->createCommand()->update(self::TABLE, $changes, ['id' => $id])->execute();
            }
            if (isset($changes['owner_id'])) {
                // The former author stays in the project as a member.
                $db->createCommand()->delete(self::MEMBER, ['ai_project_id' => $id, 'user_id' => $changes['owner_id']])->execute();
                if ($project['owner_id'] !== null) {
                    self::join($id, (int)$project['owner_id'], self::user(), Space::of($project), false);
                }
            }
            if (array_key_exists('runMinutes', $data)) {
                ProjectRulesStore::saveRunMinutes($id, $data['runMinutes']);
            }
        });
        return self::get($id);
    }

    /** To the archive: the project is read only, nobody loses anything; the runs going now finish. */
    public static function archive(int $id): array
    {
        $project = self::require($id, self::MANAGE);
        if ($project['state'] === self::DELETED) {
            self::ensureActive($project);
        }
        self::state($id, self::ARCHIVED, [self::ACTIVE, self::ARCHIVED]);
        return self::get($id);
    }

    public static function unarchive(int $id): array
    {
        $project = self::require($id, self::MANAGE);
        if ($project['state'] === self::DELETED) {
            self::ensureActive($project);
        }
        self::state($id, self::ACTIVE, [self::ACTIVE, self::ARCHIVED]);
        return self::get($id);
    }

    /**
     * The project to the trash: its files wait at the executor for their term (30 days), its chats stay as history and take
     * no new runs. $confirm — the project's name typed by the employee. Refused while a run of any of its chats is going.
     */
    public static function delete(int $id, string $confirm): array
    {
        $project = self::require($id, self::MANAGE);
        if ($project['state'] === self::DELETED) {
            return self::info($project);
        }
        self::confirmed($project, $confirm);
        Workspace::ensureIdle($id);
        // The state goes first, under the row's lock: an order being written now is waited for and seen, a later one refused.
        Yii::$app->db->transaction(static function () use ($id) {
            Yii::$app->db->createCommand('SELECT id FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
            if (Workspace::activeRuns($id)) {
                throw new ConflictHttpException(Workspace::BUSY);
            }
            self::state($id, self::DELETED, [self::ACTIVE, self::ARCHIVED]);
        });
        try {
            Workspace::moveToTrash($id, self::TRASH_REASON, self::user());
        } catch (\Throwable $e) {
            self::state($id, (string)$project['state'], [self::DELETED]);
            throw $e;
        }
        return self::info(self::row($id));
    }

    /** Back from the trash with its files, while their term is not over. */
    public static function restore(int $id): array
    {
        $project = self::require($id, self::MANAGE);
        if ($project['state'] !== self::DELETED) {
            return self::get($id);
        }
        Workspace::syncTrash($id);
        $entry = self::trashEntry($id);
        if ($entry && $entry['state'] === 'purged') {
            throw new HttpException(410, 'Срок хранения в корзине истёк — файлы проекта удалены окончательно.');
        }
        if ($entry && $entry['state'] === 'trashed') {
            Workspace::restoreEntry($entry, self::user());
        }
        self::state($id, self::ACTIVE, [self::DELETED]);
        return self::get($id);
    }

    /** The last trash entry made by deleting the project itself. */
    public static function trashEntry(int $id): ?array
    {
        return (new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $id, 'reason' => self::TRASH_REASON])->orderBy(['id' => SORT_DESC])->one() ?: null;
    }

    /** The same for many projects at once: [project => entry]. */
    private static function trashEntries(array $ids): array
    {
        return $ids ? (new Query())->from(Workspace::TRASH)->where(['id' => (new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $ids, 'reason' => self::TRASH_REASON])
            ->groupBy('ai_project_id')->select('MAX(id)')])->indexBy('ai_project_id')->all() : [];
    }

    private static function state(int $id, string $state, array $from): void
    {
        Yii::$app->db->createCommand()->update(self::TABLE, ['state' => $state, 'state_at' => time()], ['and', ['id' => $id, 'state' => $from], ['<>', 'state', $state]])->execute();
    }

    /** The deletion is confirmed by the project's name typed by the employee. */
    public static function confirmed(array $project, string $confirm): void
    {
        if (mb_strtolower(trim($confirm)) !== mb_strtolower(trim((string)$project['name']))) {
            throw new BadRequestHttpException('Для подтверждения введите название проекта: «' . $project['name'] . '».');
        }
    }

    // ---------- members ----------

    /** Everybody in the project, the author first: [id, name, role, active, me] — active: may use SkeekS AI now, me — the one asking. */
    public static function members(int $id): array
    {
        $project = self::require($id);
        $ids = array_map('intval', (new Query())->from(self::MEMBER)->where(['ai_project_id' => $id])->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])->select('user_id')->column());
        $owner = $project['owner_id'] !== null ? (int)$project['owner_id'] : null;
        $ids = array_values(array_unique(array_merge($owner !== null ? [$owner] : [], $ids)));
        $names = self::names($ids);
        return array_map(static fn(int $user) => ['id' => $user, 'name' => $names[$user] ?? 'Сотрудник №' . $user, 'role' => $user === $owner ? 'owner' : 'member',
            'active' => self::usesAi($user, Space::of($project)), 'me' => $user === self::user()], $ids);
    }

    /** Only somebody with the SkeekS AI right can be a member; a repeated call changes nothing. */
    public static function addMember(int $id, int $user): array
    {
        $project = self::require($id, self::MANAGE);
        self::ensureWorking($project);
        self::eligible($user, Space::of($project));
        if ((int)$project['owner_id'] !== $user) {
            if ((int)(new Query())->from(self::MEMBER)->where(['ai_project_id' => $id])->count() >= self::MAX_MEMBERS) {
                throw new ConflictHttpException('В проекте не больше ' . self::MAX_MEMBERS . ' участников.');
            }
            self::join($id, $user, self::user(), Space::of($project));
        }
        return self::members($id);
    }

    /**
     * The member leaves (removed by the author or an administrator, or by himself). His chats stay his own history: their
     * files and new runs are closed, a run going now is stopped by the observer and the bridge.
     */
    public static function removeMember(int $id, int $user): array
    {
        $project = self::require($id, $user === self::user() ? self::VIEW : self::MANAGE);
        if ((int)$project['owner_id'] === $user) {
            throw new ConflictHttpException('Автора нельзя убрать из проекта — сначала администратор передаёт проект другому сотруднику.');
        }
        Yii::$app->db->createCommand()->delete(self::MEMBER, ['ai_project_id' => $id, 'user_id' => $user])->execute();
        return self::role($project) === null ? [] : self::members($id);
    }

    /** Employees who can be added to the project: with the SkeekS AI right, not in it yet; $q — a part of the name. */
    public static function candidates(int $id, string $q = '', int $limit = 20): array
    {
        $space = Space::of(self::require($id, self::MANAGE));
        $in = array_column(self::members($id), 'id');
        $query = (new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andFilterWhere(['not in', 'id', $in])
            ->select(['id', 'name' => self::NAME])->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC]);
        if (($q = trim(mb_substr($q, 0, 100))) !== '') {
            $query->andWhere(['or', ['like', 'first_name', $q], ['like', 'last_name', $q], ['like', 'username', $q]]);
        }
        // Whom the right was given to directly or by a role; clients of the CRM are never looked through one by one.
        $query->andWhere(['id' => $space !== null ? Clients::people($space) : self::aiUsers()]);
        return array_map(static fn(array $r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $query->limit(max(1, min(50, $limit)))->all());
    }

    private const NAME = "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', last_name, first_name)), ''), username)";

    /** @return int[] users whose roles or own permissions give the SkeekS AI right */
    private static function aiUsers(): array
    {
        $auth = Yii::$app->authManager;
        $items = [AiAccess::PERMISSION];
        for ($new = $items; $new;) {
            $parents = (new Query())->from($auth->itemChildTable)->where(['child' => $new])->select('parent')->distinct()->column();
            $new = array_values(array_diff($parents, $items));
            $items = array_merge($items, $new);
        }
        $users = (new Query())->from($auth->assignmentTable)->where(['item_name' => $items])->select('cms_user_id')->distinct()->column();
        return array_values(array_filter(array_map('intval', $users), [self::class, 'usesAi']));
    }

    private static function usesAi(int $user, ?int $space = null): bool
    {
        if ($space !== null) {
            return Clients::uses($space, $user);
        }
        return $user > 0 && Yii::$app->authManager->checkAccess($user, AiAccess::PERMISSION)
            && (new Query())->from('{{%cms_user}}')->where(['id' => $user, 'is_active' => 1])->exists();
    }

    private static function eligible(int $user, ?int $space): int
    {
        if (!self::usesAi($user, $space)) {
            throw new BadRequestHttpException($space !== null ? 'Добавить можно только человека, который пользуется этой услугой SkeekS AI.' : 'Добавить можно только сотрудника с доступом к SkeekS AI.');
        }
        return $user;
    }

    private static function join(int $id, int $user, int $by, ?int $space, bool $check = true): void
    {
        $check && self::eligible($user, $space);
        Yii::$app->db->createCommand('INSERT INTO ' . self::MEMBER . ' (ai_project_id, user_id, role, added_by, created_at) VALUES (:p, :u, :r, :b, :t) ON DUPLICATE KEY UPDATE id = id',
            [':p' => $id, ':u' => $user, ':r' => 'member', ':b' => $by, ':t' => time()])->execute();
    }

    // ---------- memory: rules, skills, the time limit of a run ----------

    /** Rules and skills of the project; without a number — of the site's former project, or nothing. */
    public static function settings(?int $id): array
    {
        AiAccess::ensure();
        $project = $id !== null ? self::require($id) : self::siteProject();
        if (!$project) {
            return ['project' => null, 'canEdit' => false, 'canManage' => false] + ProjectRulesStore::blank();
        }
        return ['project' => (int)$project['id'], 'canEdit' => $project['state'] === self::ACTIVE, 'canManage' => self::manages($project)] + (Space::isClient() ? [] : RunWork::get()->settings((int)$project['id'])) + ProjectRulesStore::get((int)$project['id']);
    }

    /** A member saves the rules and skills over $data['revision']; the time limit of a run — the author or an administrator. */
    public static function saveSettings(?int $id, array $data): array
    {
        AiAccess::ensure();
        $id ??= (int)(self::siteProject()['id'] ?? 0);
        self::require($id, self::EDIT);
        if (array_key_exists('runMinutes', $data) && (!is_numeric($data['runMinutes']) || (int)$data['runMinutes'] !== ProjectRulesStore::runMinutes($id))) {
            self::require($id, self::MANAGE);
            if (Space::isClient()) {
                throw new ForbiddenHttpException('Срок поручения изменить нельзя.');
            }
            ProjectRulesStore::saveRunMinutes($id, $data['runMinutes']);
        }
        $own = RunWork::get()->saveSettings($id, $data);
        Yii::$app->db->transaction(static function () use ($id, $data, $own): void {
            $own === null || $own();
            ProjectRulesStore::save($id, self::user(), (int)($data['revision'] ?? 0), $data['instructions'] ?? null, $data['skills'] ?? null);
        });
        return self::settings($id);
    }

    // ---------- who pays ----------

    /**
     * Accounts of SkeekS AI services the employee manages, for the choice of the project's payer: [id, name]; none while
     * accounting is off. Goes through every account — asked for only when the settings of a project are opened.
     */
    public static function payers(): array
    {
        AiAccess::ensure();
        if (!UnitGate::enabled() || Space::isClient()) {
            return [];
        }
        $result = [];
        foreach ((new Query())->from(UnitAccount::ACCOUNT)->select(['cms_deal_id', 'id'])->indexBy('id')->column() as $account => $deal) {
            $model = CmsDeal::findOne((int)$deal);
            if ($model && UnitCrm::canManage($model)) {
                $result[] = ['id' => (int)$account, 'name' => (string)$model->name];
            }
        }
        return $result;
    }

    private static function paysFor(int $account): bool
    {
        $deal = (new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $account])->select('cms_deal_id')->scalar();
        $model = $deal ? CmsDeal::findOne((int)$deal) : null;
        return $model !== null && (self::isAdmin() || UnitCrm::canManage($model));
    }

    /** The project's own payer; its service is named only to somebody who manages it. */
    private static function accountInfo(array $project): ?array
    {
        if ($project['account_id'] === null) {
            return null;
        }
        $deal = (new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $project['account_id']])->select('cms_deal_id')->scalar();
        $model = $deal ? CmsDeal::findOne((int)$deal) : null;
        return ['id' => (int)$project['account_id'], 'name' => $model && UnitCrm::canManage($model) ? (string)$model->name : null];
    }

    // ---------- names for other people's reports ----------

    /**
     * Names of projects for spending reports and the unit journal, which are read by people who may not be in them: a
     * project closed to the reader or of another space is «Проект №N», a hidden one (chats without a project) is null.
     *
     * @return array<int,?string>
     */
    public static function labels(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $result = array_fill_keys($ids, null);
        foreach ((new Query())->from(self::TABLE)->where(['id' => $ids])->all() as $project) {
            if ($project['kind'] === self::PROJECT) {
                $result[(int)$project['id']] = Space::of($project) === Space::current() && self::role($project) !== null ? (string)$project['name'] : 'Проект №' . $project['id'];
            }
        }
        return $result;
    }

    // ---------- helpers ----------

    private static function fields(array $data): array
    {
        $fields = [];
        if (array_key_exists('name', $data)) {
            $name = is_string($data['name']) ? trim((string)preg_replace('/[\s\p{Cc}]+/u', ' ', $data['name'])) : '';
            if ($name === '' || mb_strlen($name) > self::NAME_LENGTH) {
                throw new BadRequestHttpException('Название проекта — от 1 до ' . self::NAME_LENGTH . ' символов.');
            }
            $fields['name'] = $name;
        }
        if (array_key_exists('description', $data)) {
            $text = is_string($data['description']) ? trim($data['description']) : ($data['description'] === null ? '' : false);
            if ($text === false || mb_strlen($text) > self::DESCRIPTION_LENGTH) {
                throw new BadRequestHttpException('Описание проекта — до ' . self::DESCRIPTION_LENGTH . ' символов.');
            }
            $fields['description'] = $text;
        }
        return $fields;
    }

    /** @return int[] */
    private static function ids($value): array
    {
        if (!is_array($value) || count($value) > self::MAX_MEMBERS) {
            throw new BadRequestHttpException('Некорректный список участников.');
        }
        return array_values(array_unique(array_map('intval', $value)));
    }

    /** Who leads the project, for those who are not in it. */
    public static function ownerName(array $project): string
    {
        return self::names([(int)$project['owner_id']])[(int)$project['owner_id']] ?? 'другой сотрудник';
    }

    private static function names(array $ids): array
    {
        return (new Query())->from('{{%cms_user}}')->where(['id' => $ids])->select(['name' => self::NAME, 'id'])->indexBy('id')->column();
    }
}
