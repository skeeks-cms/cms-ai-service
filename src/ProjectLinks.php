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
 * Links of projects to records of the CRM and of other packages (platform-plan crm/ai-projects.md; step П3). A link is a
 * hint to the assistant and a line in the record's card. It gives nobody access to the record or to the project and does
 * not change who pays.
 *
 * Two rights meet here and neither replaces the other: the project — Projects::require(), the record — its kind
 * (LinkKind) for the signed-in employee. The name of a record leaves this class only for an employee who sees the record:
 * to anybody else, and when it is deleted, the link is `closed` without its kind and number. An employee who may use none
 * of the kinds (no CRM, or no rights to it) gets no links at all.
 *
 * A record is written as `<kind>:<number>`, for example `cms_deal:15`.
 */
final class ProjectLinks
{
    /** Links of one project. */
    public const MAX = 50;
    public const FOUND = 20;
    private const NOT_FOUND = 'Запись не найдена или вам недоступна.';

    // ---------- kinds ----------

    /** Kinds of this installation: params `cmsAiLinks.kinds`, code => class or config. @return array<string,LinkKind> */
    public static function kinds(): array
    {
        return self::registry('cmsAiLinks', LinkKind::class);
    }

    /**
     * A registry of kinds in params `<name>.kinds`: code => class or config, a false one is left out. Links and targets
     * (ProjectTargets) are listed the same way.
     *
     * @template T of \yii\base\BaseObject
     * @param class-string<T> $base
     * @return array<string,T>
     */
    public static function registry(string $name, string $base): array
    {
        $result = [];
        foreach ((array)(Yii::$app->params[$name]['kinds'] ?? []) as $code => $config) {
            if (!$config) {
                continue;
            }
            $code = (string)$code;
            if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $code)) {
                throw new \InvalidArgumentException('Bad code of a kind in ' . $name . ': ' . $code);
            }
            $kind = Yii::createObject((is_array($config) ? $config : ['class' => $config]) + ['code' => $code]);
            if (!$kind instanceof $base) {
                throw new \InvalidArgumentException('A kind in ' . $name . ' must extend ' . $base . ': ' . $code);
            }
            $result[$code] = $kind;
        }
        return $result;
    }

    /** Kinds the signed-in employee may use; a client has no records of the CRM here, even when he is an employee too. @return array<string,LinkKind> */
    public static function allowed(): array
    {
        return Space::isClient() ? [] : array_filter(self::kinds(), static fn(LinkKind $kind): bool => $kind->allowed());
    }

    /** The choice of a kind for a new link: [code, title]; empty — the employee has no records to link. */
    public static function choice(): array
    {
        return array_values(array_map(static fn(LinkKind $kind): array => ['code' => $kind->code, 'title' => $kind->title],
            array_filter(self::allowed(), static fn(LinkKind $kind): bool => $kind->offered)));
    }

    // ---------- API ----------

    /** Links of the project as the employee may see them. */
    public static function list(int $project): array
    {
        return self::rows((int)Projects::require($project)['id']);
    }

    /** Links a record to the project; one that is there already changes nothing. */
    public static function add(int $project, string $record): array
    {
        Projects::require($project, Projects::EDIT);
        [$found] = self::resolve([$record]);
        Yii::$app->db->transaction(static function () use ($project, $found): void {
            // The row of the project is held to the end: an archive waits for the link, a second link — for the count.
            Projects::hold($project);
            Projects::require($project, Projects::EDIT);
            $links = (new Query())->from(Projects::LINK)->where(['ai_project_id' => $project])->select(['kind', 'record_id'])->all();
            if (!in_array(['kind' => $found[0], 'record_id' => (string)$found[1]], array_map(static fn(array $l): array => array_map('strval', $l), $links), true)) {
                if (count($links) >= self::MAX) {
                    throw new ConflictHttpException('В проекте не больше ' . self::MAX . ' связей.');
                }
                self::write($project, [$found]);
            }
        });
        return self::rows($project);
    }

    /**
     * Takes a link away by its own number; one that is gone already changes nothing. A link closed to the employee is
     * taken away by an administrator only: nobody else can tell what it is.
     */
    public static function remove(int $project, int $link): array
    {
        Projects::require($project, Projects::EDIT);
        foreach (self::rows($project) as $row) {
            if ($row['id'] === $link) {
                if (!$row['canRemove']) {
                    throw new ForbiddenHttpException('Запись этой связи вам недоступна. Снять её может администратор.');
                }
                Yii::$app->db->transaction(static function () use ($project, $link): void {
                    Projects::require($project, Projects::EDIT, true);
                    Yii::$app->db->createCommand()->delete(Projects::LINK, ['id' => $link, 'ai_project_id' => $project])->execute();
                });
            }
        }
        return self::rows($project);
    }

    /** Records of a kind to choose from: [record, id, name]. */
    public static function search(string $kind, string $q = ''): array
    {
        AiAccess::ensure();
        $kinds = self::allowed();
        if (!isset($kinds[$kind]) || !$kinds[$kind]->offered) {
            throw new NotFoundHttpException('Записей этого вида нет.');
        }
        $result = [];
        foreach ($kinds[$kind]->search(trim(mb_substr($q, 0, 100)), self::FOUND) as $id => $name) {
            $result[] = ['record' => $kind . ':' . $id, 'id' => $id, 'name' => $name];
        }
        return $result;
    }

    // ---------- the card of a record ----------

    /**
     * What the block of a card shows: `projects` — active ones of this record the employee is in, `archived` — his ones in
     * the archive, `others` — who leads the active projects closed to him (names of employees, nothing of the projects).
     * The card has checked the record itself; here only the section. Null — no block. One query.
     */
    public static function card(string $record): ?array
    {
        [$code, $id] = self::parse($record);
        if (!AiAccess::allowed() || !isset(self::allowed()[$code])) {
            return null;
        }
        return Projects::linked($code, $id);
    }

    /** The kind and number of a card's record, `cms_deal:15`; null — links know nothing of such records. */
    public static function ofModel(object $model): ?string
    {
        foreach (self::kinds() as $code => $kind) {
            if ($kind->offered && ($id = $kind->numberOf($model)) !== null) {
                return $code . ':' . $id;
            }
        }
        return null;
    }

    /**
     * For the buttons of the card, asked for when one is pressed: the record, what card() gives, the `name` suggested for a
     * new project, `links` it will have (the record and those it belongs to) and `after` — the last project made for this
     * record, which makes the key of the next one (create).
     */
    public static function prepare(string $record): array
    {
        AiAccess::ensure();
        [$found] = self::resolve([$record]);
        $links = self::describe(array_map(static fn(array $l): array => ['kind' => $l[0], 'record_id' => $l[1]], self::withRelated($found)));
        return ['record' => $links[0], 'name' => mb_substr($links[0]['name'], 0, Projects::NAME_LENGTH), 'links' => $links,
            'after' => Projects::lastOf($found[0], $found[1])] + Projects::linked($found[0], $found[1]);
    }

    /**
     * «Создать проект» of a card: the project linked to the record and to those it belongs to. `after` — from prepare():
     * everybody who pressed the button before a project appeared makes the same one (a second press too), and whoever is not
     * in it gets 409 with the name of its author. Later, when the record has a project already, a new one can be made.
     */
    public static function create(string $record, array $data): array
    {
        AiAccess::ensure();
        [$found] = self::resolve([$record]);
        $after = array_key_exists('after', $data) ? $data['after'] : Projects::lastOf($found[0], $found[1]);
        if (!is_int($after) || $after < 0) {
            throw new BadRequestHttpException('Некорректный ключ создания проекта.');
        }
        return Projects::create(array_intersect_key($data, ['name' => 1, 'description' => 1])
            + ['links' => array_map(static fn(array $l): string => $l[0] . ':' . $l[1], self::withRelated($found))], Projects::CARD_KEY . ':' . $record . ':' . $after);
    }

    // ---------- the assistant ----------

    /**
     * Links as data for the engine: [kind, title, id, name], a closed one — only `closed`. $refs — rows with `kind` and
     * `record_id`; the employee is the signed-in one, so are his rights.
     */
    public static function forRun(array $refs): array
    {
        return array_map(static fn(array $l): array => $l['closed'] ? ['closed' => true] : array_intersect_key($l, ['kind' => 1, 'title' => 1, 'record' => 1, 'name' => 1]),
            self::describe($refs));
    }

    // ---------- for this package ----------

    /** Rows of links of one project, the oldest first. */
    public static function refs(int $project): array
    {
        return (new Query())->from(Projects::LINK)->where(['ai_project_id' => $project])->select(['id', 'kind', 'record_id'])->orderBy(['id' => SORT_ASC])->all();
    }

    /** The same for the window; the caller has checked the project. */
    public static function rows(int $project): array
    {
        return self::describe(self::refs($project));
    }

    /**
     * What the employee may see of the links: `id` of the link, `kind`, `title` of the kind, `record` — the number, `name`,
     * `url`, `closed`, `canRemove`. The only place names come from; a query or two for a kind, not for a link.
     */
    public static function describe(array $refs): array
    {
        $kinds = $refs ? self::allowed() : [];
        if (!$kinds) {
            return [];
        }
        $numbers = $names = [];
        foreach ($refs as $ref) {
            $numbers[$ref['kind']][] = (int)$ref['record_id'];
        }
        foreach (array_intersect_key($numbers, $kinds) as $code => $ids) {
            $names[$code] = $kinds[$code]->find($ids);
        }
        $admin = Projects::isAdmin();
        return array_map(static function (array $ref) use ($kinds, $names, $admin): array {
            $id = (int)$ref['record_id'];
            $name = $names[$ref['kind']][$id] ?? null;
            $link = isset($ref['id']) ? ['id' => (int)$ref['id']] : [];
            return $link + ($name === null ? ['closed' => true, 'canRemove' => $admin]
                : ['closed' => false, 'canRemove' => true, 'kind' => $ref['kind'], 'title' => $kinds[$ref['kind']]->title, 'record' => $id, 'name' => $name, 'url' => $kinds[$ref['kind']]->url($id)]);
        }, array_values($refs));
    }

    /** Records the employee names, all of them open to him: [[kind, number], …]; anything else is 404. */
    public static function resolve($records): array
    {
        if (!is_array($records) || count($records) > self::MAX) {
            throw new BadRequestHttpException('Некорректный список связей.');
        }
        $refs = array_values(array_unique(array_map([self::class, 'parse'], $records), SORT_REGULAR));
        $rows = self::describe(array_map(static fn(array $r): array => ['kind' => $r[0], 'record_id' => $r[1]], $refs));
        if (count($rows) !== count($refs) || in_array(true, array_column($rows, 'closed'), true)) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }
        return $refs;
    }

    /**
     * Of the records given by a package, those open to the employee, each with the ones it belongs to: `['cms_deal:15', 'cms_company:3']`.
     *
     * @param array<int,array{0:string,1:int}> $records
     * @return string[]
     */
    public static function open(array $records): array
    {
        $kinds = self::allowed();
        $records = array_values(array_filter($records, static fn(array $r): bool => isset($kinds[$r[0]])));
        $result = [];
        foreach (self::describe(array_map(static fn(array $r): array => ['kind' => $r[0], 'record_id' => $r[1]], $records)) as $i => $row) {
            foreach ($row['closed'] ? [] : self::withRelated($records[$i]) as [$kind, $id]) {
                $result[$kind . ':' . $id] = $kind . ':' . $id;
            }
        }
        return array_values($result);
    }

    /** @param array<int,array{0:string,1:int}> $records */
    public static function write(int $project, array $records): void
    {
        $user = Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int)Yii::$app->user->id : null;
        foreach ($records as [$kind, $id]) {
            Yii::$app->db->createCommand('INSERT INTO ' . Projects::LINK . ' (ai_project_id, kind, record_id, created_by, created_at) VALUES (:p, :k, :r, :u, :t) ON DUPLICATE KEY UPDATE id = id',
                [':p' => $project, ':k' => $kind, ':r' => $id, ':u' => $user, ':t' => time()])->execute();
        }
    }

    /** `cms_deal:15` → ['cms_deal', 15]. */
    private static function parse($record): array
    {
        if (!is_string($record) || !preg_match('/^([a-z][a-z0-9_]{1,31}):([1-9][0-9]{0,8})$/D', $record, $m)) {
            throw new BadRequestHttpException('Некорректная запись.');
        }
        return [$m[1], (int)$m[2]];
    }

    /** The record and those it belongs to, without the ones closed to the employee. */
    private static function withRelated(array $found): array
    {
        $related = self::kinds()[$found[0]]->related($found[1]);
        $rows = self::describe(array_map(static fn(array $r): array => ['kind' => $r[0], 'record_id' => $r[1]], $related));
        return array_merge([$found], array_values(array_filter($related, static fn(int $i): bool => isset($rows[$i]) && !$rows[$i]['closed'], ARRAY_FILTER_USE_KEY)));
    }
}
