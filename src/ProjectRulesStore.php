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
     * run works with: its skills (knowledge/targets/<kind>) come only to such runs, their files are asked for one by one (skillFile).
     * A client's project gets the client's own rules (knowledge/client) and the words for a client (Skills): nothing of the studio's
     * rules, the CRM or its people. $mode — skills and lines of a special work (RunWork::start), empty — the ordinary ones.
     */
    public static function forRun(int $project, ?string $target = null, array $mode = []): array
    {
        $row = Projects::row($project);
        $client = Space::of($row) !== null;
        $own = ($row['kind'] ?? null) === Projects::PROJECT ? self::get($project) : self::blank();
        return ['globalRules' => self::rules($client, $client ? Servers::ofProject($project) : Servers::MAIN), 'skills' => Skills::forRun($client, $target, $project, $mode),
            'projectRules' => $own['instructions'], 'projectSkills' => $own['skills']];
    }

    /** $server — where the files of the reader are: a client who asks is told the truth about his own (Servers::place). */
    private static function rules(bool $client, string $server): string
    {
        $file = dirname(__DIR__) . '/knowledge' . ($client ? '/client' : '') . '/AGENTS.md';
        return is_file($file) ? str_replace('{{место хранения}}', Servers::place($server), (string)file_get_contents($file)) : '';
    }

    /** SkeekS rules and the names of the shared skills (files of this package), with those of the project's site. */
    public static function shared(?string $target = null): array
    {
        $client = Space::isClient();
        return ['rules' => self::rules($client, $client ? Servers::ofDeal(Space::current()) : Servers::MAIN), 'skills' => array_map(static fn(string $name) => 'skeeks/' . $name, Skills::names($client, $target, RunWork::get()->listed($target)))];
    }

    /** A file of a skill for a run of the project (bridge agentSkillFile): only of the skills the run has. */
    public static function skillFile(int $project, ?string $target, $skill, $file, array $mode = []): ?string
    {
        return Skills::file(Space::of(Projects::row($project)) !== null, $target, $skill, $file, $mode);
    }
}
