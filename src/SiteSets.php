<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * Sets of skills a site is made with by its brief (docs/site-sets.md): one of a project, `base` unless the studio has chosen another. The skills
 * beside the ordinary ones lie apart, knowledge/targets/<kind>/sets/<set>/<skill>, so a run never meets those of another set. Who chooses the
 * look is said by the set as well: the program (SiteLook) or its skills; the brief, the words of the person and the check of the site stay
 * whoever does it.
 *
 * A run keeps the set it has really worked with (cms_ai_run.site_set). An executor that cannot give a set what it needs works with `base`, and
 * that is what is written down. A client is told nothing of it and has nowhere to change it.
 */
final class SiteSets
{
    public const BASE = 'base';
    /** brief — the ordinary skills of the way «по брифу» (Skills::WAYS) the set has; look — program or skills; files — needs an executor that lays files of a skill into the draft. */
    private const SETS = [
        self::BASE => ['title' => 'А — как сейчас', 'brief' => ['site_brief', 'frontend-design'], 'look' => 'program', 'files' => false],
        'craft' => ['title' => 'Б — с нашим навыком site_craft', 'brief' => ['site_brief', 'frontend-design'], 'look' => 'program', 'files' => false],
        'four' => ['title' => 'В — taste-skill, ui-ux-pro-max, emil-design-eng', 'brief' => ['site_brief'], 'look' => 'skills', 'files' => true],
    ];

    /** @return array<string, string> set → title, for the studio */
    public static function titles(): array
    {
        return array_map(static fn(array $set): string => $set['title'], self::SETS);
    }

    /** A name of a set as it is; anything else is `base`. */
    public static function known(?string $set): string
    {
        return isset(self::SETS[$set ?? '']) ? $set : self::BASE;
    }

    /** @return string[] the ordinary skills of the brief this set works with */
    public static function skills(string $set): array
    {
        return self::SETS[self::known($set)]['brief'];
    }

    /** Is the look chosen by the skills of the set and not by the program. */
    public static function free(string $set): bool
    {
        return self::SETS[self::known($set)]['look'] === 'skills';
    }

    public static function of(int $project): string
    {
        return self::known(Projects::row($project)['site_set'] ?? null);
    }

    /** The set of a run that makes a site by the brief, written down. $files — the executor lays files of a skill into the draft. */
    public static function forRun(array $run, int $project, bool $files): string
    {
        $set = self::of($project);
        if (self::SETS[$set]['files'] && !$files) {
            $set = self::BASE;
        }
        if (($run['site_set'] ?? null) !== $set) {
            Yii::$app->db->createCommand()->update(ChatApi::RUN, ['site_set' => $set], ['id' => (int)$run['id']])->execute();
        }
        return $set;
    }

    /** Before the site is begun only: afterwards the talk and the pages have the marks of the former set. Rights are the caller's. */
    public static function choose(int $project, string $set): void
    {
        if (!isset(self::SETS[$set])) {
            throw new BadRequestHttpException('Нет такого набора. Наборы: ' . implode(', ', array_keys(self::SETS)) . '.');
        }
        Yii::$app->db->transaction(static function () use ($project, $set): void {
            Projects::hold($project);
            if (self::of($project) === $set) {
                return;
            }
            if (SiteBrief::get($project)['kind'] !== null || (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')->where(['c.ai_project_id' => $project])->andWhere(['not', ['r.site_set' => null]])->exists()) {
                throw new ConflictHttpException('В этом проекте сайт уже начат, набор не сменить. Для другого набора создайте новый проект.');
            }
            Yii::$app->db->createCommand()->update(Projects::TABLE, ['site_set' => $set === self::BASE ? null : $set], ['id' => $project])->execute();
        });
    }

    /**
     * What stands in the place of the look when it is chosen by the skills: nothing but what the executor needs for its own rules. $pictures —
     * SiteBrief::pictures: made — the line of every request, what a picture never has; drawn — a drawing by code in whatever way, the least part of
     * the first screen it takes and so the check of its numbers and labels. $manner — the one the person has named himself: his word is above any skill.
     */
    public static function look(?string $pictures, ?string $manner = null): array
    {
        return $pictures === 'drawn' ? ['drawing' => ['code' => null, 'floor' => 8, 'say' => 'любой, какой подходит виду']] : ($pictures === 'made' ? ['manner' => $manner !== null ? SiteLook::manner($manner) : ['code' => 'own', 'photo' => false, 'say' => 'своя: выбери одну на весь сайт и начинай с неё каждый subject', 'prompt' => 'as described above, the same for every picture of the site. ' . SiteLook::NEVER]] : []);
    }
}
