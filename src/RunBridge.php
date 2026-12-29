<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\models\CmsJobRun;
use Yii;
use yii\db\Query;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;

/**
 * Operations of the executor for one run. The caller has authenticated the run's
 * link key and holds the chat row lock; every call presents the run's lease, the one
 * of its latest delivery (RunJobHandler): an older delivery is refused (403) and stops.
 * Every accepted call renews the executor's contact (contact_at) that the observer reads.
 */
final class RunBridge
{
    public const OPS = ['agentStart', 'agentEvent', 'agentHeartbeat', 'agentClaimWrite', 'agentWriteResult', 'agentRelease', 'agentFinish', 'workspaceIndex', 'agentAct', 'agentActed', 'agentBack', 'agentBacked', 'agentSkillFile', 'agentBrief', 'agentPicture'];
    /** What a run of «Вернуть как было» (Reverts) may say; nothing else is given to it. */
    private const REVERT_OPS = ['agentStart', 'agentEvent', 'agentHeartbeat', 'agentRelease', 'agentFinish', 'agentBack', 'agentBacked'];
    /** Changed files kept per workspaceIndex report; the executor sends at most 500 and marks the rest «truncated». */
    private const INDEX_FILES = 500;
    /** Characters of an answer kept, as many as the executor sends (src/executor/answer.mjs); the bytes fit the `text` column. */
    public const ANSWER = 20000;
    /** Size of a saved checkpoint of a released run (JSON). */
    private const CHECKPOINT_BYTES = 200000;
    /**
     * Pictures of one run kept at most (agentFinish.usage.images, clamped, never refused): one picture takes the shared
     * generator about a minute and a run lasts up to two hours, so a larger number is a fault, not work.
     */
    public const MAX_IMAGES = 1000;
    /** Refusals of one run's answer (agentFinish) before the service closes the run without it. */
    public const ANSWER_REFUSALS = 3;
    /** The employee's text of a run whose answer the CRM could not save: the run is closed, never done again. */
    public const ANSWER_UNSAVED = 'CRM не смогла сохранить ответ SkeekS AI на это поручение. Заново поручение не запускалось, '
        . 'чтобы не повторять уже сделанную работу; её ход сохранён в чате. Напишите в чат, чтобы получить ответ ещё раз.';

    /** Messages sent during the run, handed to the executor once; marks them delivered. */
    private static function notes(array $run, array &$state): array
    {
        $notes = ChatApi::undelivered($run);
        if ($notes && RunWork::get()->whole($run)) {
            // Nothing is added to such an order but a line of its own: what the person has written starts his next run.
            $ours = array_map(static fn($data) => (int)(json_decode((string)$data, true)['brief'] ?? 0), (new Query())->from(ChatApi::EVENT)->where(['run_id' => $run['id'], 'type' => 'steer'])->select('data')->column());
            $notes = array_values(array_filter($notes, static fn(array $n) => in_array((int)$n['id'], $ours, true)));
            $state['given'] = array_merge($state['given'] ?? [], array_map('intval', array_column($notes, 'id')));
        } elseif ($notes) {
            $state['delivered'] = (int)end($notes)['id'];
        }
        if ($notes) {
            Yii::$app->db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR)], ['id' => $run['id']])->execute();
        }
        return array_column($notes, 'text');
    }

    /** Token usage reported by the executor for the whole run, with a reference cost. */
    private static function saveUsage(array $run, $usage): void
    {
        if (!is_array($usage)) {
            return;
        }
        $int = static fn($v) => max(0, min(PHP_INT_MAX, (int)$v));
        $input = $int($usage['input'] ?? 0);
        $cached = min($input, $int($usage['cached'] ?? 0));
        $output = $int($usage['output'] ?? 0);
        $reported = is_string($usage['model'] ?? null) ? trim($usage['model']) : '';
        $model = ModelCatalog::resolve((string)$run['engine'], $reported !== '' ? $reported : (string)($run['model'] ?? ''));
        $engineCost = !empty($usage['costKnown']) && is_numeric($usage['costUsd'] ?? null) ? (float)$usage['costUsd'] : null;
        $long = self::longCalls($usage['long'] ?? null, $model, $input, $cached, $output);
        [$usd, $source] = ModelCatalog::estimate($model, $input, $cached, $output, $engineCost, $long);
        $row = [
            'model' => $model !== '' ? $model : null,
            'tokens_input' => $input, 'tokens_cached' => $cached, 'tokens_output' => $output,
            'model_calls' => $int($usage['calls'] ?? 0), 'tool_calls' => $int($usage['tools'] ?? 0),
            'cost_usd' => $usd, 'cost_source' => $source,
            'context' => self::context($usage['context'] ?? null),
        ];
        // Pictures the executor's shared generator made for the run (skeeks-ai-runner, README «Договор с сервисом»): its
        // tokens are not the engine's, units count them by number (RunUnits). An executor that does not send the field
        // (1.0.1 and older) — 0. Code installed before its migration (m261221_220000) still saves the usage.
        if (array_key_exists('images', $run)) {
            $row['images'] = min(self::MAX_IMAGES, $int(is_numeric($usage['images'] ?? null) ? $usage['images'] : 0));
        }
        if (array_key_exists('long_calls', $run)) {
            $row += ['long_calls' => $long['calls'] ?? 0, 'long_input' => $long['input'] ?? 0, 'long_cached' => $long['cached'] ?? 0, 'long_output' => $long['output'] ?? 0];
        }
        Yii::$app->db->createCommand()->update(ChatApi::RUN, $row, ['id' => $run['id']])->execute();
    }

    /**
     * usage.long: the calls larger than agentStart.context.longFrom, a part of the run's tokens. Only by the bound of the very model that has worked: another
     * one (the engine has named not the one expected) goes by the ordinary price rather than by a wrong one.
     */
    public static function longCalls($long, string $model, int $input, int $cached, int $output): array
    {
        $price = ModelCatalog::long($model);
        if ($price === null || !is_array($long) || ($long['from'] ?? null) !== $price['from'] || !is_int($long['calls'] ?? null) || $long['calls'] < 1) {
            return [];
        }
        $part = static fn(string $key, int $most): int => max(0, min($most, (int)(is_int($long[$key] ?? null) ? $long[$key] : 0)));
        $of = $part('input', $input);
        return ['calls' => min(1000000, $long['calls']), 'input' => $of, 'cached' => min($of, $part('cached', $cached)), 'output' => $part('output', $output)];
    }

    /** Context of the last model call, kept as JSON with integer fields only. */
    private static function context($context): ?string
    {
        if (!is_array($context)) {
            return null;
        }
        $parts = [];
        foreach (['rules', 'catalog', 'skills', 'attachments', 'conversation', 'tools'] as $key) {
            $parts[$key] = max(0, (int)($context['parts'][$key] ?? 0));
        }
        // window: the size of the model's context, 0 when nobody has told it; compactAt — where the history is folded up; source — who has told (ChatContext).
        $source = in_array($context['source'] ?? null, ['engine', 'docs', 'settings'], true) ? ['source' => $context['source']] : [];
        $at = max(0, min(100000000, (int)($context['compactAt'] ?? 0)));
        return json_encode(['lastInput' => max(0, (int)($context['lastInput'] ?? 0)),
            'lastCached' => max(0, (int)($context['lastCached'] ?? 0)), 'window' => max(0, min(100000000, (int)($context['window'] ?? 0))),
            'parts' => $parts] + ($at > 0 ? ['compactAt' => $at] : []) + $source, JSON_THROW_ON_ERROR);
    }

    /**
     * A report of the executor about the chat's folder (README of skeeks-ai-runner, «Рабочие папки»): only paths
     * relative to the project, git ids and sizes — the service never learns where the folder lies. Scope
     * "draft" — the run's commit in the chat's draft, "project" — a change of the project itself.
     */
    private static function workspaceIndex(array $data): array
    {
        $sha = static fn($v): ?string => is_string($v) && preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D', $v) ? $v : null;
        $scope = $data['scope'] ?? null;
        $changes = $data['changes'] ?? [];
        if (!in_array($scope, ['draft', 'project'], true) || !is_array($changes) || count($changes) > self::INDEX_FILES) {
            throw new BadRequestHttpException();
        }
        $files = [];
        foreach ($changes as $change) {
            $path = is_array($change) ? ($change['path'] ?? null) : null;
            if (!self::validPath($path)
                || !in_array($change['op'] ?? null, ['add', 'modify', 'delete'], true)
                || !in_array($change['kind'] ?? null, ['text', 'image', 'other', 'link'], true)
                || !is_int($change['size'] ?? null) || $change['size'] < 0
                || ($change['op'] !== 'delete' && $sha($change['sha'] ?? null) === null)) {
                throw new BadRequestHttpException();
            }
            $files[] = ['path' => $path, 'op' => $change['op'], 'kind' => $change['kind'], 'size' => $change['size'],
                'sha' => $change['op'] === 'delete' ? null : $change['sha']];
        }
        $diverged = array_values(array_filter((array)($data['diverged'] ?? []), static fn($p) => is_string($p) && strlen($p) <= 1024));
        return ['scope' => $scope, 'commit' => $sha($data['commit'] ?? null), 'head' => $sha($data['head'] ?? null),
            'base' => $sha($data['base'] ?? null), 'main' => $sha($data['main'] ?? null),
            'changed' => max(0, (int)($data['changed'] ?? 0)), 'state' => ($data['state'] ?? '') === 'diverged' ? 'diverged' : 'active',
            'diverged' => array_slice($diverged, 0, 50), 'truncated' => !empty($data['truncated']), 'changes' => $files];
    }

    /** A path relative to the project, as the executor reports it. */
    private static function validPath($path): bool
    {
        return is_string($path) && $path !== '' && strlen($path) <= 1024 && !preg_match('~[\x00-\x1f\\\\]|^/|^[A-Za-z]:|(^|/)\.{1,2}(/|$)|(^|/)\.git(/|$)|//~i', $path);
    }

    /**
     * Files of the answer in the executor's store (agentFinish.attachments): screenshots and files the agent attached
     * from the draft. Only a key of the chat's project, its sha256 and a plain name are accepted.
     * A screenshot is named after its page (browser_check: preview-7-phone.jpg) or its site (web_view: web-labtile.ru-desktop.jpg): a name
     * the executor gives and this does not know costs the whole answer.
     */
    private static function answerFiles(array $chat, $files): array
    {
        if ($files === null) {
            return [];
        }
        if (!is_array($files) || count($files) > Workspace::MAX_ANSWER_FILES) {
            throw new BadRequestHttpException();
        }
        $result = [];
        foreach ($files as $file) {
            $key = is_array($file) ? (string)($file['key'] ?? '') : '';
            $name = is_array($file) ? (string)($file['name'] ?? '') : '';
            $kind = is_array($file) ? ($file['kind'] ?? null) : null;
            if (!Workspace::validKey((int)$chat['ai_project_id'], $key) || ($file['sha256'] ?? '') !== substr($key, strpos($key, '/') + 1)
                || !is_int($file['size'] ?? null) || $file['size'] < 0 || $file['size'] > Workspace::MAX_ATTACHMENT
                || !in_array($kind, ['file', 'screenshot'], true) || trim($name) === '' || mb_strlen($name) > 200 || preg_match('~[[:cntrl:]/\\\\]~', $name)
                || ($kind === 'screenshot' && !preg_match('/^(preview|web)-[a-z0-9.-]+-(phone|desktop)\.jpg$/D', $name))) {
                throw new BadRequestHttpException();
            }
            // A screenshot's expiry date comes from the executor's retention setting (screenshotDays); up to ten years.
            $expires = $file['expiresAt'] ?? null;
            if ($expires !== null && (!is_int($expires) || $kind !== 'screenshot' || $expires <= time() || $expires > time() + 3650 * 86400)) {
                throw new BadRequestHttpException();
            }
            $result[] = ['name' => $name, 'key' => $key, 'sha256' => $file['sha256'], 'size' => $file['size'], 'kind' => $kind, 'expires' => $expires];
        }
        return $result;
    }

    /**
     * The action waiting for the employee, as the executor sent it, with its place: `target` = 'site' becomes the record of the
     * project's site this run works with, so the button can only ever do it there. No field — the CRM. Null for a site the
     * run has lost meanwhile: there is nowhere to do it, the answer itself is still saved.
     */
    private static function pending(array $run, $pending): ?array
    {
        if (!is_array($pending)) {
            return null;
        }
        if (($pending['target'] ?? 'crm') === 'crm') {
            if (!RunCredentials::allowed($run)) {
                // A run without the CRM has nothing to propose there, whatever the executor says.
                return null;
            }
            return ['target' => ['kind' => 'crm']] + $pending;
        }
        $site = $pending['target'] === 'site' ? RunTargets::issued((int)$run['id']) : null;
        return $site ? ['target' => RunTargets::remember($site)] + $pending : null;
    }

    /**
     * What a confirmed action has made, as a line of the answer: a record of the CRM in its administration, or a page or a file
     * of the site — by its path only, on the site's own address.
     */
    private static function recordLink(array $run, $record): ?array
    {
        if (!is_array($record)) {
            return null;
        }
        if (($record['target'] ?? 'crm') === 'crm') {
            return Space::of($run) !== null ? null : ChatApi::recordLink((string)($record['tool'] ?? ''), (int)($record['id'] ?? 0));
        }
        $path = $record['path'] ?? null;
        $site = $record['target'] === 'site' ? RunTargets::issued((int)$run['id']) : null;
        if (!$site || !is_string($path) || !RunActions::path($path)) {
            return null;
        }
        return ['url' => rtrim($site['public_url'] ?: $site['url'], '/') . $path, 'label' => ($record['file'] ?? false) ? 'Открыть файл на сайте' : 'Открыть страницу сайта'];
    }

    /** The agent's proposal to transfer files (project_transfer_propose): paths of the project and a short note. */
    private static function proposal($proposal): ?array
    {
        if ($proposal === null) {
            return null;
        }
        $files = is_array($proposal) ? ($proposal['files'] ?? []) : null;
        if (!is_array($files) || count($files) > 200) {
            throw new BadRequestHttpException();
        }
        foreach ($files as $path) {
            if (!self::validPath($path)) {
                throw new BadRequestHttpException();
            }
        }
        return ['files' => array_values(array_unique($files)), 'note' => mb_substr(trim((string)($proposal['note'] ?? '')), 0, 500)];
    }

    /** «В черновике изменён файл site/index.html» — what the employee sees in the run's progress. */
    private static function indexText(array $index): string
    {
        $paths = array_column($index['changes'], 'path');
        $shown = implode(', ', array_slice($paths, 0, 5)) . (count($paths) > 5 ? ' и ещё ' . (count($paths) - 5) : '');
        $where = $index['scope'] === 'draft' ? 'В черновике чата' : 'В проекте';
        return $where . (count($paths) === 1 ? ' изменён файл ' : ' изменены файлы: ') . $shown
            . ($index['state'] === 'diverged' ? '. Эти файлы менялись и в проекте — при переносе будет расхождение' : '');
    }

    /**
     * The CRM could not save a run's answer (agentFinish): the run stays open and remembers the refusal
     * (`state.answerRefused`), the executor repeats the same answer (`{accepted: false}`). After ANSWER_REFUSALS the
     * run is closed with ANSWER_UNSAVED and the usage the executor reported; the observer never delivers such a run again.
     */
    private static function answerRefused(array $run, array $state, array $data, Throwable $error): array
    {
        Yii::error('SkeekS AI: the answer of run ' . $run['id'] . ' was not saved: ' . get_class($error) . ': ' . $error->getMessage(), self::class);
        $db = Yii::$app->db;
        $state['answerRefused'] = (int)($state['answerRefused'] ?? 0) + 1;
        $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => time()],
            ['id' => $run['id']])->execute();
        if ($state['answerRefused'] < self::ANSWER_REFUSALS) {
            if ($state['answerRefused'] === 1) {
                ChatApi::event($run, 'step', 'CRM не смогла сохранить ответ, исполнитель передаёт его ещё раз');
            }
            return ['accepted' => false, 'retry' => true];
        }
        try {
            $db->transaction(static fn() => self::saveUsage($run, $data['usage'] ?? null));
        } catch (Throwable $usageError) {
            Yii::error('SkeekS AI: the usage of run ' . $run['id'] . ' was not saved: ' . $usageError->getMessage(), self::class);
        }
        ChatApi::finish($run, 'failed', self::ANSWER_UNSAVED, null);
        return ['done' => true];
    }

    /**
     * What the chat is about, for the engine: `project` — name, description and links of an ordinary project (null for a chat
     * without one), `record` — the record of the CRM whose card the chat was opened from. Names of records are only those the
     * employee of the run sees now (ProjectLinks); the rest are `closed`. $closed — a run that never has the CRM: a client's one and
     * «Подтверждать за меня».
     */
    private static function chatContext(array $chat, bool $closed): array
    {
        $id = (int)$chat['ai_project_id'];
        $project = Projects::row($id);
        $ordinary = $project && $project['kind'] === Projects::PROJECT;
        if ($closed) {
            // Nothing of the CRM, not even names of records: a site open to everybody is written, or a client is answered.
            return ['project' => $ordinary ? ['id' => $id, 'name' => (string)$project['name'], 'description' => (string)$project['description'], 'links' => []] : null, 'record' => null];
        }
        $refs = $ordinary ? ProjectLinks::refs($id) : [];
        $own = ChatApi::recordRef($chat, $refs);
        $links = ProjectLinks::forRun(array_merge($own ? [$own] : [], $refs));
        $record = $own && $links ? array_shift($links) : null;
        return ['project' => $ordinary ? ['id' => $id, 'name' => (string)$project['name'], 'description' => (string)$project['description'], 'links' => $links] : null,
            'record' => $record];
    }

    public static function handle(string $op, array $chat, array $data): array
    {
        $run = (new Query())->from(ChatApi::RUN)->where(['id' => (int)($data['run'] ?? 0), 'chat_id' => $chat['id']])->one();
        $job = $run && $run['job_run_id'] ? CmsJobRun::findOne((int)$run['job_run_id']) : null;
        if (!$run || !$job || $job->job_type !== ChatApi::JOB_TYPE
            || (int)$run['created_by'] !== (int)$chat['owner_id'] || (int)$run['created_by'] !== (int)Yii::$app->user->id) {
            throw new ForbiddenHttpException();
        }
        // A change begun before the run was closed: its result is still worth knowing (the link key is this run's, `ref` — ours).
        if ($op === 'agentActed' && !in_array($run['status'], ChatApi::ACTIVE, true)) {
            RunActions::end($run, $data);
        }
        if (Reverts::is($run) ? !in_array($op, self::REVERT_OPS, true) : in_array($op, ['agentBack', 'agentBacked'], true)) {
            throw new BadRequestHttpException();
        }
        // A record begun before the run was closed: the same.
        if ($op === 'agentBacked' && !in_array($run['status'], ChatApi::ACTIVE, true)) {
            Reverts::end($run, $data);
        }
        // A closed run tells any delivery of it to stop; an active one talks only to its latest delivery.
        if (!in_array($run['status'], ChatApi::ACTIVE, true) || $job->getIsFinished()) {
            return ['done' => true];
        }
        if (!is_string($run['lease'] ?? null) || $run['lease'] === '' || !hash_equals($run['lease'], (string)($data['lease'] ?? ''))) {
            throw new ForbiddenHttpException();
        }
        // The employee left the chat's project: the executor stops at once (403), the observer closes the run with the reason.
        Projects::ofChat($chat);
        $db = Yii::$app->db;
        $db->createCommand()->update(ChatApi::RUN, ['contact_at' => time()], ['id' => $run['id']])->execute();
        $state = json_decode($run['state'], true) ?: [];
        $cancel = (bool)$run['cancel_requested_at'];
        switch ($op) {
            case 'agentStart':
                if ($run['status'] === 'queued') {
                    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running', 'updated_at' => time()], ['id' => $run['id']])->execute();
                    Reverts::is($run) || ChatApi::event($run, 'started', 'Начинаю работу.');
                    empty($state['level']) || ChatApi::event($run, 'step', 'Сборка: ' . $state['level']);
                } elseif ((int)$run['deliveries'] > 1) {
                    ChatApi::event($run, 'step', 'Продолжаю после перезапуска исполнителя');
                }
                if (Reverts::is($run)) {
                    return ['revert' => Reverts::items($run), 'cancel' => $cancel];
                }
                $site = RunTargets::issued((int)$run['id']);
                // A special work of the project (RunWork): what it is, the skills it is done with, may its pages have a script.
                ['brief' => $brief, 'mode' => $mode, 'scripts' => $scripts] = RunWork::get()->start($run, $chat, $data, $site);
                $message = (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat['id'], 'id' => $run['message_id']])->select('text')->scalar();
                return [
                    'message' => $message, 'messageId' => (int)$run['message_id'],
                    'confirmed' => json_decode($run['confirmation'] ?? 'null', true), 'state' => (object)$state, 'cancel' => $cancel,
                    // An order of a special work may run on another engine than its chat (RunWork::engine).
                    'engine' => (string)$run['engine'], 'model' => $run['model'] ?? null, 'effort' => $run['effort'] ?? null,
                    // A repeated delivery of a run the executor already started (after a crash or a restart).
                    'redelivered' => $run['status'] === 'running' && (int)$run['deliveries'] > 1,
                    'knowledge' => ProjectRulesStore::forRun((int)$chat['ai_project_id'], $site['kind'] ?? null, $mode), 'brief' => $brief, 'scripts' => $scripts,
                    // What the project is and the record the chat is about, for the engine: data written by employees, never orders
                    // (skeeks-ai-runner).
                    // The project's site: its name when the run works with it, or why it is closed.
                    'site' => $site ? ['name' => $site['name'], 'url' => $site['public_url'] ?: $site['url']]
                        : (isset($state['siteClosed']) ? ['closed' => $state['siteClosed']] : null),
                    // «Подтверждать за меня»: changes of an earlier hand-over nobody reported, and what was done on the site —
                    // the session of the other mode has not seen it (skeeks-ai-runner, README «Запись внутри поручения»).
                    'approval' => Approval::ofRun($run) ? Approval::AUTO : Approval::ASK,
                    // Nothing is asked in this run (Approval::everything): the executor does what waits for a button at once. The service
                    // looks at it again before every change.
                    'confirmAll' => $site && Approval::everything($run, $chat),
                    'openActions' => RunActions::open((int)$chat['id'], $site), 'siteDone' => RunActions::done((int)$chat['id']),
                    'siteReverted' => Reverts::toldEngine((int)$chat['id']),
                    // An action confirmed for the site goes through the journal as well (agentAct with `confirm`) and can be taken back; an
                    // executor that does not know the mark does it the former way (agentClaimWrite), without the way back.
                    'journal' => true,
                    // A record for the project's memory may be proposed here (memoryProposal of agentFinish); without it there is no such tool.
                    'memory' => MemoryProposal::offered($chat) ? ['limit' => ProjectRulesStore::MAX_LENGTH] : null,
                    // Who has written the order: the executor speaks of «сотрудник» or of the client by it (skeeks-ai-runner).
                    'audience' => Space::of($run) !== null ? 'client' : 'employee',
                    // The bound of the ordinary price of this model, for the executor to count larger calls apart; «Сжать» — for this run only.
                    'context' => ['longFrom' => ModelCatalog::long(ModelCatalog::resolve((string)$run['engine'], (string)($run['model'] ?? '')))['from'] ?? null, 'compact' => !empty($run['compact'])],
                    // Somebody else pays for it (RunWork): what such a run may do.
                    'free' => RunWork::get()->limits($run, $chat),
                    // Pictures this run of a client may make (ClientPictures): they are drawn with the studio's own connection. Null — not counted.
                    'pictures' => ClientPictures::forRun($run),
                    // The place of the client's service, for the executor to count and to stop at (ClientStorage). Null — the studio's own run.
                    'space' => ClientStorage::space(Space::of($run)),
                ] + self::chatContext($chat, !RunCredentials::allowed($run, $chat));
            case 'agentSkillFile':
                // A sample of a skill of this run (Skills); no such file — null, the assistant works without it.
                return ['text' => ProjectRulesStore::skillFile((int)$chat['ai_project_id'], $kind = RunTargets::issued((int)$run['id'])['kind'] ?? null, $data['skill'] ?? null, $data['file'] ?? null, RunWork::get()->skillsOf($run, $kind))];
            case 'agentBrief':
                return RunWork::get()->report($run, $chat, $data);
            case 'agentPicture':
                return ClientPictures::ask($run, $data);
            case 'agentAct':
                return RunActions::begin($run, $chat, $data);
            case 'agentActed':
                return RunActions::end($run, $data);
            case 'agentBack':
                return Reverts::begin($run, $chat, $data);
            case 'agentBacked':
                return Reverts::end($run, $data);
            case 'agentHeartbeat':
                return ['cancel' => $cancel, 'notes' => empty($data['acceptsNotes']) ? [] : self::notes($run, $state)] + RunWork::get()->signals($run, $chat);
            case 'agentRelease':
                // The executor stops gracefully: the next observation hands the run to a new delivery with this checkpoint.
                $checkpoint = $data['checkpoint'] ?? null;
                $json = is_array($checkpoint) ? json_encode($checkpoint, JSON_THROW_ON_ERROR) : null;
                if ($json !== null && strlen($json) <= self::CHECKPOINT_BYTES) {
                    $state['checkpoint'] = $checkpoint;
                } else {
                    unset($state['checkpoint']);
                }
                $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR), 'lease' => null, 'updated_at' => time()],
                    ['id' => $run['id']])->execute();
                ChatApi::event($run, 'step', 'Исполнитель перезапускается, продолжу после его запуска');
                return ['released' => true];
            case 'agentEvent':
                $text = (string)($data['text'] ?? '');
                $type = (string)($data['type'] ?? 'step');
                if ($text === '' || !preg_match('/^[a-z_]{1,24}$/D', $type)) {
                    throw new BadRequestHttpException();
                }
                $spent = RunWork::get()->spent($run, $data['usage'] ?? null);
                ChatApi::event($run, $type, $text . ($spent === null ? '' : '. Потрачено: ' . $spent));
                // Only an executor that declares it reads the notes gets them; otherwise they start a follow-up run.
                return ['cancel' => $cancel, 'notes' => empty($data['acceptsNotes']) ? [] : self::notes($run, $state)] + RunWork::get()->signals($run, $chat);
            case 'workspaceIndex':
                // The draft's state goes to the chat, a change of the project to the pointer; the last report stays on the run.
                $index = self::workspaceIndex($data);
                Workspace::report($run, $chat, $index);
                $state['workspace'] = array_diff_key($index, ['changes' => true]) + ['files' => count($index['changes'])];
                if ($index['changes']) {
                    ChatApi::event($run, 'step', self::indexText($index), ['workspace' => $index]);
                }
                $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => time()], ['id' => $run['id']])->execute();
                return ['saved' => true];
            case 'agentClaimWrite':
                if ($cancel) {
                    return ['claimed' => false, 'cancel' => true];
                }
                if (!empty($state['claimed']) || (new Query())->from(RunActions::TABLE)->where(['run_id' => $run['id']])->andWhere(['like', 'ref', 'confirm-%', false])->exists()) {
                    return ['claimed' => false];
                }
                // The last look before the write: the site may have been taken away or closed since the hand-over.
                $refusal = RunTargets::refusal(json_decode($run['confirmation'] ?? 'null', true), (int)$chat['ai_project_id'], (int)$run['created_by']);
                if ($refusal !== null) {
                    return ['claimed' => false, 'refused' => $refusal];
                }
                $state['claimed'] = true;
                break;
            case 'agentWriteResult':
                $state['outcome'] = $data['outcome'] ?? null;
                break;
            case 'agentFinish':
                if (Reverts::is($run)) {
                    ChatApi::finish($run, !empty($data['canceled']) ? 'canceled' : (!empty($data['failed']) ? 'failed' : 'succeeded'), is_string($data['text'] ?? null) ? $data['text'] : '', null);
                    return ['done' => true];
                }
                // Screenshots as bytes come only from an executor without a store: they are not kept (no bytes in the
                // database since step З1в-7) — the answer says so.
                $files = $data['screenshots'] ?? [];
                if (!is_array($files) || count($files) > 4) {
                    throw new BadRequestHttpException();
                }
                $lost = count($files);
                $pending = self::pending($run, $data['pending'] ?? null);
                $status = !empty($data['canceled']) ? 'canceled' : (!empty($data['failed']) || !empty($data['expired']) ? 'failed' : 'succeeded');
                $text = mb_strcut(mb_substr((string)($data['text'] ?? ''), 0, self::ANSWER), 0, 60000) ?: 'Готово.';
                if ($pending === null && !empty($data['pending'])) {
                    $text .= "\n\nДействие на сайте не предложено: за время работы сайт сняли с проекта.";
                }
                if ($lost) {
                    $text .= "\n\nСнимки экрана не сохранены: на исполнителе не настроено хранилище файлов.";
                }
                if (($link = self::recordLink($run, $data['record'] ?? null)) && !str_contains($text, $link['url'])) {
                    $text .= "\n\n[" . $link['label'] . '](' . $link['url'] . ')';
                }
                $attachments = self::answerFiles($chat, $data['attachments'] ?? null);
                $proposal = self::proposal($data['transferProposal'] ?? null);
                $memory = $status === 'succeeded' ? MemoryProposal::accept($data['memoryProposal'] ?? null, $chat) : null;
                // Limits of the connection (EngineLimits): kept after this transaction, never in its way.
                EngineLimits::accept($run, $data);
                if ($status === 'failed' && is_array($data['limitReached'] ?? null)) {
                    // What was done before the refusal is in the draft, and its usage is counted as ever.
                    if (RunWork::get()->whole($run)) {
                        $state['limited'] = true;
                        $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR)], ['id' => $run['id']])->execute();
                    }
                    $until = is_numeric($data['limitReached']['resetsAt'] ?? null) ? (int)$data['limitReached']['resetsAt'] : null;
                    $text = RunWork::get()->whole($run) ? RunWork::get()->later($until !== null && $until > time() ? $until : null) : EngineLimits::refused($run, $data) . (empty($state['workspace']['files']) ? '' : ' Сделанное до этого сохранено в черновике чата.');
                }
                // The answer is saved apart (a savepoint): when the CRM cannot save it, the refusal itself is kept and
                // the executor hands the same answer over again instead of the run being done again.
                try {
                    $db->transaction(static function () use ($run, $data, $status, $text, $pending, $attachments, $proposal, $memory) {
                        self::saveUsage($run, $data['usage'] ?? null);
                        ChatApi::finish($run, $status, $text, $pending, $attachments, $status === 'succeeded' ? $proposal : null, $memory);
                    });
                } catch (HttpException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    return self::answerRefused($run, $state, $data, $error);
                }
                // A message sent during the run that the executor never read starts the next run.
                if ($status === 'succeeded' && !$pending) {
                    ChatApi::followUp(ChatApi::findRun((int)$run['id']));
                }
                return ['done' => true];
            default:
                throw new BadRequestHttpException();
        }
        $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => time()], ['id' => $run['id']])->execute();
        return $state;
    }
}
