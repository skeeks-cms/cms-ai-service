<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\console;

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\SiteSets;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;
use yii\web\HttpException;

/** The set of skills a project's site is made with (docs/site-sets.md): for the studio only. */
class SiteSetsController extends Controller
{
    /** The sets, the one of the project and what its runs have worked with and cost; without a number — the last projects. */
    public function actionShow(?int $project = null): int
    {
        if ($project === null) {
            foreach ((new Query())->from(Projects::TABLE)->where(['kind' => Projects::PROJECT])->select(['id', 'name', 'site_set'])->orderBy(['id' => SORT_DESC])->limit(20)->all() as $row) {
                $this->stdout(str_pad((string)$row['id'], 7) . ' ' . str_pad(SiteSets::known($row['site_set']), 7) . $row['name'] . "\n");
            }
            return ExitCode::OK;
        }
        if (!Projects::row($project)) {
            $this->stderr("Нет проекта №$project.\n");
            return ExitCode::USAGE;
        }
        $now = SiteSets::of($project);
        foreach (SiteSets::titles() as $set => $title) {
            $this->stdout(($set === $now ? '* ' : '  ') . str_pad($set, 7) . $title . "\n");
        }
        $runs = (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')->where(['c.ai_project_id' => $project])
            ->select(['r.id', 'r.site_set', 'r.status', 'r.units', 'r.images', 'r.model', 'r.effort'])->orderBy('r.id')->all();
        foreach ($runs as $run) {
            $this->stdout("Поручение №{$run['id']}: " . ($run['site_set'] ?? 'набор не записан') . ", {$run['status']}, модель " . ($run['model'] ?: 'по умолчанию') . ($run['effort'] ? ' (' . $run['effort'] . ')' : '') . ', юнитов ' . ($run['units'] ?? 'нет') . ', картинок ' . (int)$run['images'] . "\n");
        }
        return ExitCode::OK;
    }

    /** Chooses the set, while the site is not begun. */
    public function actionChoose(int $project, string $set): int
    {
        if (!Projects::row($project)) {
            $this->stderr("Нет проекта №$project.\n");
            return ExitCode::USAGE;
        }
        try {
            SiteSets::choose($project, $set);
        } catch (HttpException $e) {
            $this->stderr($e->getMessage() . "\n");
            return ExitCode::DATAERR;
        }
        return $this->actionShow($project);
    }
}
