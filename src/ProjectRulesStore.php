<?php

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * Rules and skills in the central service. SkeekS rules and shared skills are files of this
 * package (knowledge/); the rules and skills of a project are stored by project (cms_ai_project) with
 * every edition kept. A save with a stale revision is a conflict. Rights are checked by the caller
 * (Projects). A hidden project (chats without one) has no rules: nothing is given to its runs.
 */
final class ProjectRulesStore
{
    public const MAX_LENGTH = 12000;
    /** How the skills of a project begin. */
    public const SKILLS = '/^## [^\r\n]+\R.+/su';
    /** Time limit of a run: 60 minutes unless the project sets its own, never more than 120. */
    public const RUN_MINUTES = 60;
    public const RUN_MINUTES_MIN = 10;
    public const RUN_MINUTES_MAX = 120;

    /** No rules: a chat without a project. */
    public static function blank(): array
    {
        return ['instructions' => '', 'skills' => '', 'revision' => 0, 'updated_at' => 0, 'runMinutes' => self::RUN_MINUTES];
    }

    /** Current edition of the project rules and skills. */
    public static function get(int $project): array
    {
        $row = (new Query())->from('{{%cms_ai_project}}')->where(['id' => $project])
            ->select(['instructions', 'skills', 'revision', 'updated_at', 'run_minutes'])->one();
        return $row ? ['instructions' => (string)$row['instructions'], 'skills' => (string)$row['skills'],
            'revision' => (int)$row['revision'], 'updated_at' => (int)$row['updated_at'], 'runMinutes' => self::minutes($row['run_minutes'])]
            : self::blank();
    }

    private static function minutes($value): int
    {
        $value = (int)$value;
        return $value >= self::RUN_MINUTES_MIN && $value <= self::RUN_MINUTES_MAX ? $value : self::RUN_MINUTES;
    }

    /** Time limit of a run of the project, in minutes. */
    public static function runMinutes(int $project): int
    {
        return self::minutes((new Query())->from('{{%cms_ai_project}}')->where(['id' => $project])->select('run_minutes')->scalar());
    }

    /** Sets the project's time limit of a run (rights are checked by the caller). */
    public static function saveRunMinutes(int $project, $minutes): int
    {
        if (!is_numeric($minutes) || (int)$minutes != $minutes || $minutes < self::RUN_MINUTES_MIN || $minutes > self::RUN_MINUTES_MAX) {
            throw new BadRequestHttpException('Срок поручения — от ' . self::RUN_MINUTES_MIN . ' до ' . self::RUN_MINUTES_MAX . ' минут.');
        }
        $db = Yii::$app->db;
        $db->createCommand()->update('{{%cms_ai_project}}', ['run_minutes' => (int)$minutes], ['id' => $project])->execute();
        return (int)$minutes;
    }

    /** Saves a new edition over $revision; returns the current edition. $chat — the chat whose proposal it is (MemoryProposal). */
    public static function save(int $project, ?int $user, int $revision, $instructions, $skills, ?int $chat = null): array
    {
        $values = [];
        foreach (['instructions' => $instructions, 'skills' => $skills] as $field => $value) {
            if (!is_string($value) || mb_strlen($value) > self::MAX_LENGTH) {
                throw new BadRequestHttpException('Превышен размер настроек.');
            }
            $values[$field] = trim($value);
        }
        if ($values['skills'] !== '' && !preg_match(self::SKILLS, $values['skills'])) {
            throw new BadRequestHttpException('Начните навык строкой «## Название», ниже запишите инструкции.');
        }
        $db = Yii::$app->db;
        $db->transaction(static function () use ($db, $project, $user, $revision, $values, $chat) {
            $table = '{{%cms_ai_project}}';
            $now = time();
            if (!$db->createCommand()->update($table, $values + ['revision' => $revision + 1, 'updated_by' => $user, 'updated_at' => $now],
                ['id' => $project, 'kind' => Projects::PROJECT, 'revision' => $revision])->execute()) {
                throw new ConflictHttpException('Настройки изменились. Откройте их заново.');
            }
            $db->createCommand()->insert('{{%cms_ai_project_rules_edition}}', $values + [
                'ai_project_id' => $project, 'site_id' => (int)Projects::row($project)['site_id'], 'revision' => $revision + 1, 'user_id' => $user, 'created_at' => $now,
            ] + ($chat === null ? [] : ['chat_id' => $chat]))->execute();
        });
        return self::get($project);
    }

    /** Recent editions, newest first: revision, author, time and the chat it was saved from, null — in the settings (without the texts). */
    public static function editions(int $project, int $limit = 20): array
    {
        return array_map(static fn(array $r) => ['revision' => (int)$r['revision'], 'user_id' => $r['user_id'] === null ? null : (int)$r['user_id'],
            'created_at' => (int)$r['created_at'], 'chat_id' => $r['chat_id'] === null ? null : (int)$r['chat_id']],
            (new Query())->from('{{%cms_ai_project_rules_edition}}')->where(['ai_project_id' => $project])
                ->select(['revision', 'user_id', 'created_at', 'chat_id'])->orderBy(['revision' => SORT_DESC])->limit($limit)->all());
    }

    /**
     * What a run needs from the rules (agentStart): SkeekS rules and shared skills with their texts (files of
     * this package, never copied to the executor) and the project's current rules and skills. $target — the kind of the site the
     * run works with: its own skill (knowledge/targets/<kind>) comes only to such runs. A client's project gets the client's own set
     * (knowledge/client): nothing of the studio's rules, the CRM or its people.
     */
    public static function forRun(int $project, ?string $target = null): array
    {
        $row = Projects::row($project);
        $root = self::root(Space::of($row) !== null);
        $skills = [];
        foreach (self::files($root, $target) as $file) {
            $body = (string)file_get_contents($file);
            $skills[] = ['name' => basename(dirname($file)), 'description' => preg_match('/^description:\s*(.+)$/m', $body, $m) ? trim($m[1]) : basename(dirname($file)),
                'body' => $body];
        }
        $own = ($row['kind'] ?? null) === Projects::PROJECT ? self::get($project) : self::blank();
        return ['globalRules' => is_file($root . '/AGENTS.md') ? (string)file_get_contents($root . '/AGENTS.md') : '', 'skills' => $skills,
            'projectRules' => $own['instructions'], 'projectSkills' => $own['skills']];
    }

    private static function root(bool $client): string
    {
        return dirname(__DIR__) . '/knowledge' . ($client ? '/client' : '');
    }

    /** Files of the shared skills and of the skill of a kind of targets. @return string[] */
    private static function files(string $root, ?string $target): array
    {
        $own = $target !== null && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $target) ? $root . '/targets/' . $target . '/SKILL.md' : '';
        return array_merge(glob($root . '/skills/*/SKILL.md') ?: [], is_file($own) ? [$own] : []);
    }

    /** SkeekS rules and the names of the shared skills (files of this package), with the one of the project's site. */
    public static function shared(?string $target = null): array
    {
        $root = self::root(Space::isClient());
        $skills = [];
        foreach (self::files($root, $target) as $file) {
            $skills[] = 'skeeks/' . basename(dirname($file));
        }
        return ['rules' => is_file($root . '/AGENTS.md') ? (string)file_get_contents($root . '/AGENTS.md') : '', 'skills' => $skills];
    }
}
