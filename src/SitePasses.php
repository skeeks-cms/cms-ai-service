<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * The first site of a project is made in passes: plan, first screen, sections, another pair of eyes, polish, a blind choice (the owner, 26.12.2026). The order is kept
 * by the executor (skeeks-ai-runner, README «Сборка в заходах»); here is what only the service can say: whether it is on, how long such a run may take, how many of
 * them work at once, and what may still be written after the person has stopped it.
 *
 *     'cmsAi' => ['sitePasses' => true]                    // or ['minutes' => 90, 'parallel' => 1]; without it a site is made in one go, as before
 *
 * An order in the chat may turn into a build in the middle of its run, so its time is given beforehand to every run of a project whose site is not made yet.
 */
final class SitePasses
{
    private const DEFAULTS = ['minutes' => 90, 'parallel' => 1];
    /** A build waits for another one this long: they are the longest work there is. */
    public const QUEUE = 7200;

    /** @return array{minutes:int,parallel:int}|null null — off */
    public static function config(): ?array
    {
        $given = Yii::$app->params['cmsAi']['sitePasses'] ?? false;
        if ($given !== true && !is_array($given)) {
            return null;
        }
        $result = self::DEFAULTS;
        foreach ($result as $key => $default) {
            $value = is_array($given) ? $given[$key] ?? null : null;
            $result[$key] = is_numeric($value) && (int)$value > 0 ? (int)$value : $default;
        }
        // The contract of the executor ends at two hours; less than half an hour is no time for passes.
        $result['minutes'] = max(30, min(120, $result['minutes']));
        return $result;
    }

    /** May a run of this chat make the site in passes: the first site by the brief, changes confirmed for the person. $going — a site already made counts too: its last pass may have been cut off. */
    public static function on(array $chat, bool $auto, bool $going = false): bool
    {
        if (!$auto || self::config() === null || !SiteBrief::byBrief($chat)) {
            return false;
        }
        $brief = SiteBrief::get((int)$chat['ai_project_id']);
        // «Быстро» of an employee is one go; a site shown and waiting for him goes on though it is made.
        return ($going || empty($brief['built']) || !empty($brief['paused'])) && (Space::of($chat) !== null || SiteLevel::of($brief)['level'] !== SiteLevel::QUICK);
    }

    /** Seconds a run of this chat may take, 0 — nothing special. $build — by the button of the card. */
    public static function seconds(array $chat, bool $auto, bool $build): int
    {
        if (!self::on($chat, $auto)) {
            return $build ? SiteBuild::SECONDS : 0;
        }
        // A brief without a kind is not begun: an ordinary order of a new project keeps its ordinary time.
        $brief = SiteBrief::get((int)$chat['ai_project_id']);
        return $build || $brief['kind'] !== null ? (Space::of($chat) === null ? SiteLevel::minutes($brief) : self::config()['minutes']) * 60 : 0;
    }

    /** A build by the button waits until another one is over: it holds a place of the machine for most of an hour, and edits need the rest. */
    public static function place(array $run): bool
    {
        $config = self::config();
        if ($config === null || !self::builds($run)) {
            return true;
        }
        $others = (new Query())->from(ChatApi::RUN)->where(['status' => ChatApi::ACTIVE])->andWhere(['>', 'deliveries', 0])->andWhere(['<>', 'id', $run['id']])->select(['state'])->column();
        return count(array_filter($others, static fn($state): bool => self::builds(['state' => $state]))) < $config['parallel'];
    }

    /** By the button, or an order of the chat that has turned into a build (SiteBrief::report). */
    public static function builds(array $run): bool
    {
        $state = json_decode((string)$run['state'], true) ?: [];
        return ($state['brief'] ?? null) === 'auto' || !empty($state['building']);
    }

    /** $level — how strong, for «Расход»: known already for a build by the button. */
    public static function mark(int $run, ?string $level = null): void
    {
        $row = ChatApi::findRun($run);
        $state = json_decode((string)$row['state'], true) ?: [];
        $level !== null && $state += ['level' => $level];
        if (empty($state['building'])) {
            Yii::$app->db->createCommand()->update(ChatApi::RUN, ['state' => json_encode(['building' => true] + $state, JSON_THROW_ON_ERROR)], ['id' => $run])->execute();
        }
    }

    /**
     * After a stop nothing is written, but for one thing: a polish cut off in the middle goes back to the last good state. Only by the run whose site is made already, and only in
     * a record it has written itself.
     */
    public static function closing(array $run, array $chat, string $tool, array $args): bool
    {
        if (self::config() === null || !Approval::ofRun($run) || !preg_match('/^cms_(tree|content_element|theme)_update$/D', $tool, $m) || !is_numeric($args['id'] ?? null)
            || SiteBrief::get((int)$chat['ai_project_id'])['state'] !== 'made' || !self::builds($run)) {
            return false;
        }
        return (new Query())->from(RunActions::TABLE)->where(['run_id' => $run['id'], 'object_id' => (int)$args['id'], 'state' => 'done', 'tool' => ['cms_' . $m[1] . '_update', 'cms_' . $m[1] . '_create']])->exists();
    }
}
