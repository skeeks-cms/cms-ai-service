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
 * A record is written as `<kind>:<number>`, for example `quick_site:5`.
 */
final class ProjectTargets
{
    public const TABLE = '{{%cms_ai_project_target}}';
    public const NO_RIGHT = 'Сайт этого проекта вам недоступен: он удалён или у вас нет права на него в CRM.';
    private const UNKNOWN = 'Состояние сайта сейчас узнать не удалось. Повторите позже.';

    /** Kinds of this installation: params `cmsAiTargets.kinds`. @return array<string,TargetKind> */
    public static function kinds(): array
    {
        return ProjectLinks::registry('cmsAiTargets', TargetKind::class);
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
            RunTargets::withdrawProject($project);
        });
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
            return ['closed' => $state['closed'], 'canRemove' => $admin];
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
        if (!$kind) {
            return $result + ['closed' => self::NO_RIGHT];
        }
        $result['title'] = $kind->title;
        try {
            $info = $kind->describe((int)$row['record_id'], $user);
            $info = $info === null ? null : self::info($info);
        } catch (\Throwable $e) {
            Yii::error('SkeekS AI: the target ' . $row['kind'] . ':' . $row['record_id'] . ' was not described: ' . $e->getMessage(), self::class);
            return $result + ['closed' => self::UNKNOWN];
        }
        if ($info === null) {
            return $result + ['closed' => self::NO_RIGHT];
        }
        return ['info' => $info] + $result + ['closed' => $info['state'] === TargetKind::READY ? null
            : ((string)($info['reason'] ?? '') !== '' ? (string)$info['reason'] : 'Сайт сейчас закрыт.')];
    }

    /** A record the employee names, open to him: [kind, number]; anything else is 404. */
    public static function resolve($record): array
    {
        [$kind, $id] = self::parse($record);
        $found = self::kinds()[$kind] ?? null;
        if (!$found || $found->describe($id, (int)Yii::$app->user->id) === null) {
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
     * brought back, it has no site. The caller is inside exclusive() of the record.
     */
    public static function claim(int $project, string $kind, int $id): bool
    {
        $db = Yii::$app->db;
        // Read first, removed by its number: a DELETE by a missing record would lock the gap and stop the neighbours.
        $trashed = (new Query())->from(['t' => self::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = t.ai_project_id')
            ->where(['t.kind' => $kind, 't.record_id' => $id, 'p.state' => Projects::DELETED])->select('t.id')->scalar();
        if ($trashed) {
            $db->createCommand()->delete(self::TABLE, ['id' => $trashed])->execute();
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

    private static function takenText(string $kind, int $id): string
    {
        $holder = self::holder($kind, $id);
        $project = $holder !== null ? Projects::row($holder) : null;
        if (!$project) {
            return 'Этот сайт уже есть у другого проекта.';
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
