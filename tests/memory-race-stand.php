<?php
/**
 * Two people and two windows at once (MemoryProposal::save): real processes against committed rows, so it runs on a throwaway copy of the
 * database only (SKEEKS_AI_RACE=copy). Two members of a project save their proposals together — both are there; one card is pressed by four
 * processes — one record. What it made is removed after it.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_RACE=copy php /shared-vendor/skeeks/cms-ai-service/tests/memory-race-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\MemoryProposal;
use skeeks\cms\ai\service\ProjectRulesStore;
use skeeks\cms\ai\service\Projects;
use yii\db\Query;

if (getenv('SKEEKS_AI_RACE') !== 'copy') {
    throw new RuntimeException('Set SKEEKS_AI_RACE=copy: this suite commits, a copy of the database only.');
}
require __DIR__ . '/support/clients.php';

if (($argv[1] ?? '') === 'save') {
    [, , $user, $chat, $id, $at] = $argv;
    $as((int)$user);
    AiAccess::ensure();
    while (microtime(true) < (float)$at) {
        usleep(200);
    }
    try {
        echo MemoryProposal::save((int)$chat, $id)['memoryProposal']['saved'] ? 'saved' : '?';
    } catch (Throwable $e) {
        echo get_class($e), ' ', $e->getMessage();
    }
    exit;
}
$auth = Yii::$app->authManager;
$people = [$person('Иван', true), $person('Ольга', true)];
$auth->getPermission(AiAccess::PERMISSION) || $auth->add($auth->createPermission(AiAccess::PERMISSION));
foreach ($people as $user) {
    $auth->assign($auth->getPermission(AiAccess::PERMISSION), $user);
}
$auth->invalidateCache();
$as($people[0]);
$project = Projects::create(['name' => 'Гонка', 'members' => [$people[1]]])['id'];
$exit = 0;
$rounds = 12;
try {
    $chats = [];
    foreach ($people as $user) {
        $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => $user, 'site_id' => (int)Yii::$app->skeeks->site->id, 'ai_project_id' => $project, 'engine' => 'codex', 'title' => 'x', 'updated_at' => time()])->execute();
        $chats[$user] = (int)$db->lastInsertID;
    }
    for ($round = 1; $round <= $rounds; $round++) {
        $start = microtime(true) + 1.2;
        $going = [];
        foreach ($chats as $user => $chat) {
            $id = bin2hex(random_bytes(8));
            MemoryProposal::keep($chat, ['id' => $id, 'messageId' => 1, 'run' => 1, 'note' => '', 'changes' => [['section' => 'instructions', 'action' => 'add', 'text' => "$round-$user"]]]);
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open(['php', __FILE__, 'save', (string)$user, (string)$chat, $id, (string)$start], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                $going[] = [$process, $pipes[1]];
            }
        }
        foreach ($going as [$process, $pipe]) {
            $said = stream_get_contents($pipe);
            proc_close($process);
            if ($said !== 'saved') {
                throw new RuntimeException("FAILED: round $round: $said");
            }
        }
        $now = ProjectRulesStore::get($project);
        $lines = explode("\n", $now['instructions']);
        if (count($lines) !== 2 * $round || count(array_unique($lines)) !== 2 * $round || $now['revision'] !== 2 * $round) {
            throw new RuntimeException("FAILED: round $round: " . json_encode($now, JSON_UNESCAPED_UNICODE));
        }
    }
    echo "OK: $rounds rounds of four processes: two people save together and both records stay, a card pressed twice makes one\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $db->createCommand()->delete('{{%cms_ai_project_rules_edition}}', ['ai_project_id' => $project])->execute();
    $db->createCommand()->delete(ChatApi::CHAT, ['ai_project_id' => $project])->execute();
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    $db->createCommand()->delete('{{%cms_ai_project_member}}', ['ai_project_id' => $project])->execute();
    $db->createCommand()->delete('{{%cms_ai_project}}', ['id' => $project])->execute();
    $db->createCommand()->delete('{{%auth_assignment}}', ['cms_user_id' => $people])->execute();
    $db->createCommand()->delete('{{%cms_user}}', ['id' => $people])->execute();
    $auth->invalidateCache();
}
exit($exit);
