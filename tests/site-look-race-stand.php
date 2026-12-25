<?php
/**
 * Sites of one installation made at the same moment (SiteLook::choose): real processes against committed rows, so it runs on a throwaway copy of the
 * database only (SKEEKS_AI_RACE=copy). Six processes choose at once, each inside a transaction that stays open for a while, as an operation of the
 * bridge does: nobody misses what another has chosen. What it made is removed after it.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_RACE=copy php /shared-vendor/skeeks/cms-ai-service/tests/site-look-race-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\SiteLook;
use yii\db\Query;

if (getenv('SKEEKS_AI_RACE') !== 'copy') {
    throw new RuntimeException('Set SKEEKS_AI_RACE=copy: this suite commits, a copy of the database only.');
}
require __DIR__ . '/support/clients.php';
$site = 987654;
$for = ['kind' => 'venue', 'photos' => true, 'moods' => ['warm']];
if (($argv[1] ?? '') === 'choose') {
    while (microtime(true) < (float)$argv[3]) {
        usleep(200);
    }
    $db->transaction(static function () use ($db, $site, $for, $argv): void {
        // The snapshot of the transaction is older than the wait for the row.
        (new Query())->from(SiteLook::TABLE)->all();
        echo json_encode(SiteLook::choose($site, (int)$argv[2], $for, []));
        usleep(60000);
    });
    exit;
}
$exit = 0;
$rounds = 5;
try {
    for ($round = 1; $round <= $rounds; $round++) {
        $db->createCommand()->delete(SiteLook::TABLE, ['site_id' => $site])->execute();
        $start = microtime(true) + 1.5;
        $going = [];
        for ($i = 1; $i <= 6; $i++) {
            $process = proc_open(['php', __FILE__, 'choose', (string)$i, (string)$start], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $going[] = [$process, $pipes[1]];
        }
        $looks = [];
        foreach ($going as [$process, $pipe]) {
            $looks[] = json_decode((string)stream_get_contents($pipe), true) ?: throw new RuntimeException("FAILED: round $round: a process has chosen nothing");
            proc_close($process);
        }
        $kept = json_decode((string)(new Query())->from(SiteLook::TABLE)->where(['site_id' => $site])->select('recent')->scalar(), true);
        $worst = 0;
        foreach ($looks as $i => $a) {
            foreach (array_slice($looks, 0, $i) as $b) {
                $worst = max($worst, count(array_intersect_assoc($a, $b)));
            }
        }
        if (count($kept) !== 6 || $worst > 2 || count(array_unique(array_column($looks, 'fonts'))) !== 6) {
            throw new RuntimeException("FAILED: round $round: kept " . count($kept) . ", the most in common $worst");
        }
    }
    echo "OK: $rounds rounds of six sites at once: every choice is kept, no two have more than two of six in common, no fonts twice\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exit = 1;
} finally {
    $db->createCommand()->delete(SiteLook::TABLE, ['site_id' => $site])->execute();
}
exit($exit);
