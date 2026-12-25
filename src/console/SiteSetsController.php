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
    /** The sets, the one of the project and what its runs have worked with. */
    public function actionShow(int $project): int
    {
        if (!Projects::row($project)) {
            $this->stderr("Нет проекта №$project.\n");
            return ExitCode::USAGE;
        }
        $now = SiteSets::of($project);
        foreach (SiteSets::titles() as $set => $title) {
            $this->stdout(($set === $now ? '* ' : '  ') . str_pad($set, 7) . $title . "\n");
        }
        $runs = (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')->where(['c.ai_project_id' => $project])->andWhere(['not', ['r.site_set' => null]])
            ->select(['r.id', 'r.site_set', 'r.status'])->orderBy('r.id')->all();
        foreach ($runs as $run) {
            $this->stdout("Поручение №{$run['id']}: {$run['site_set']}, {$run['status']}\n");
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
