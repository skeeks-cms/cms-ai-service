<?php
/**
 * First sites begun at the same moment (SiteBuild::begin): real processes against committed rows, so it runs on a throwaway copy of the database only
 * (SKEEKS_AI_RACE=copy). One owner with six sites gets one free build; of six owners on a day with three places three begin and three are told of tomorrow.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_RACE=copy php /shared-vendor/skeeks/cms-ai-service/tests/site-build-race-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteBuild;
use skeeks\cms\ai\service\TargetKind;
use skeeks\cms\ai\service\UnitAccount;
use yii\db\Query;
use yii\db\Transaction;

if (getenv('SKEEKS_AI_RACE') !== 'copy') {
    throw new RuntimeException('Set SKEEKS_AI_RACE=copy: this suite commits, a copy of the database only.');
}
require __DIR__ . '/support/clients.php';
/** Sites of the services. */
final class BuildSite extends TargetKind
{
    public static array $deals = [];

    public function describe(int $id, int $user): ?array
    {
        return isset(self::$deals[$id]) ? ['name' => "Сайт $id", 'url' => "https://s$id.example", 'address' => "https://s$id.sites.example", 'card' => null, 'state' => self::READY, 'status' => 'Работает', 'reason' => null] : null;
    }

    public function describeFor(int $id, int $deal): ?array
    {
        return (self::$deals[$id] ?? 0) === $deal ? $this->describe($id, 0) : null;
    }

    public function issue(int $id, int $seconds, string $ref): array
    {
        return ['key' => 'k', 'expires_at' => time() + $seconds];
    }

    public function revoke(int $id, string $ref): void
    {
    }
}
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => BuildSite::class]]];
$params['siteApproval'] = true;

if (($argv[1] ?? '') === 'begin') {
    [, , $project, $deal, $account, $perDay, $start] = $argv;
    $params['units']['siteBuild'] = ['account' => (int)$account, 'perDay' => (int)$perDay];
    while (microtime(true) < (float)$start) {
        usleep(200);
    }
    try {
        echo json_encode($db->transaction(static function () use ($project, $deal): ?string {
            $free = SiteBuild::begin((int)$project, (int)$deal);
            usleep(60000);
            return $free;
        }, Transaction::READ_COMMITTED));
    } catch (yii\web\HttpException $e) {
        echo json_encode((string)$e->statusCode);
    }
    exit;
}
$exit = 0;
$projects = [];
try {
    $openType();
    $who = [];
    $site = random_int(100000, 900000);
    $studio = $service($company('Студия', []), null, 'Создание сайтов', 1000);
    $account = (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $studio])->select('id')->scalar();
    $make = static function (?int $deal, ?int $user) use ($person, $company, $service, $as, &$params, &$site, &$projects): array {
        $user ??= $person('Клиент');
        $deal ??= $service($company('Компания', [$user]), null, 'SkeekS AI', 0);
        $params['client']['users'][] = $user;
        BuildSite::$deals[++$site] = $deal;
        $as(1);
        Clients::openSite($deal, "quick_site:$site");
        $as($user, $deal);
        $projects[] = $id = Projects::create(['name' => "Сайт $site", 'target' => "quick_site:$site", 'site' => "quick_site:$site"])['id'];
        return [$id, $deal, $user];
    };
    $race = static function (array $list, int $perDay) use ($account): array {
        $start = microtime(true) + 1.5;
        $going = array_map(static function (array $one) use ($account, $perDay, $start): array {
            $process = proc_open(['php', __FILE__, 'begin', (string)$one[0], (string)$one[1], (string)$account, (string)$perDay, (string)$start], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            return [$process, $pipes[1]];
        }, $list);
        $answers = array_map(static function (array $p): string {
            $answer = json_encode(json_decode((string)stream_get_contents($p[1]), true));
            proc_close($p[0]);
            return $answer;
        }, $going);
        return array_count_values($answers);
    };
    for ($round = 1; $round <= 4; $round++) {
        [$first, $deal, $user] = $make(null, null);
        $same = [[$first, $deal]];
        for ($i = 0; $i < 5; $i++) {
            $same[] = array_slice($make($deal, $user), 0, 2);
        }
        $db->createCommand()->delete(SiteBuild::TABLE, ['>', 'created_at', 0])->execute();
        $got = $race($same, 20);
        $rows = (int)(new Query())->from(SiteBuild::TABLE)->count();
        if (($got['"build"'] ?? 0) !== 1 || ($got['null'] ?? 0) !== 5 || $rows !== 1) {
            throw new RuntimeException("FAILED: round $round, one owner: " . json_encode($got) . ", rows $rows");
        }
        $db->createCommand()->delete(SiteBuild::TABLE, ['>', 'created_at', 0])->execute();
        $owners = array_map(static fn() => array_slice($make(null, null), 0, 2), range(1, 6));
        $got = $race($owners, 3);
        if (($got['"build"'] ?? 0) !== 3 || ($got['"429"'] ?? 0) !== 3) {
            throw new RuntimeException("FAILED: round $round, three places a day: " . json_encode($got));
        }
    }
    echo "OK: 4 rounds: six sites of one owner at once — one is free; six owners and three places — three begin, three are told of tomorrow\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $db->createCommand()->delete(SiteBuild::TABLE, ['ai_project_id' => $projects])->execute();
    foreach ($projects as $id) {
        SiteBrief::forget((int)Yii::$app->skeeks->site->id, $id);
    }
}
exit($exit);
