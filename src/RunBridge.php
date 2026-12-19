<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\models\CmsJobRun;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * Operations of the executor for one run. The caller has authenticated the run's
 * REST token and holds the chat row lock; every call presents the run's lease, the one
 * of its latest delivery (RunJobHandler): an older delivery is refused (403) and stops.
 * Every accepted call renews the executor's contact (contact_at) that the observer reads.
 */
final class RunBridge
{
    public const OPS = ['agentStart', 'agentEvent', 'agentHeartbeat', 'agentClaimWrite', 'agentWriteResult', 'agentRelease', 'agentFinish'];
    /** Size of a saved checkpoint of a released run (JSON). */
    private const CHECKPOINT_BYTES = 200000;

    /** Messages sent during the run, handed to the executor once; marks them delivered. */
    private static function notes(array $run, array &$state): array
    {
        $notes = ChatApi::undelivered($run);
        if ($notes) {
            $state['delivered'] = (int)end($notes)['id'];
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
        [$usd, $source] = ModelCatalog::estimate($model, $input, $cached, $output, $engineCost);
        Yii::$app->db->createCommand()->update(ChatApi::RUN, [
            'model' => $model !== '' ? $model : null,
            'tokens_input' => $input, 'tokens_cached' => $cached, 'tokens_output' => $output,
            'model_calls' => $int($usage['calls'] ?? 0), 'tool_calls' => $int($usage['tools'] ?? 0),
            'cost_usd' => $usd, 'cost_source' => $source,
            'context' => self::context($usage['context'] ?? null),
        ], ['id' => $run['id']])->execute();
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
        return json_encode(['lastInput' => max(0, (int)($context['lastInput'] ?? 0)),
            'lastCached' => max(0, (int)($context['lastCached'] ?? 0)), 'parts' => $parts], JSON_THROW_ON_ERROR);
    }

    public static function handle(string $op, array $chat, array $data): array
    {
        $run = (new Query())->from(ChatApi::RUN)->where(['id' => (int)($data['run'] ?? 0), 'chat_id' => $chat['id']])->one();
        $job = $run && $run['job_run_id'] ? CmsJobRun::findOne((int)$run['job_run_id']) : null;
        if (!$run || !$job || $job->job_type !== ChatApi::JOB_TYPE
            || (int)$run['created_by'] !== (int)$chat['owner_id'] || (int)$run['created_by'] !== (int)Yii::$app->user->id) {
            throw new ForbiddenHttpException();
        }
        // A closed run tells any delivery of it to stop; an active one talks only to its latest delivery.
        if (!in_array($run['status'], ChatApi::ACTIVE, true) || $job->getIsFinished()) {
            return ['done' => true];
        }
        if (!is_string($run['lease'] ?? null) || $run['lease'] === '' || !hash_equals($run['lease'], (string)($data['lease'] ?? ''))) {
            throw new ForbiddenHttpException();
        }
        $db = Yii::$app->db;
        $db->createCommand()->update(ChatApi::RUN, ['contact_at' => time()], ['id' => $run['id']])->execute();
        $state = json_decode($run['state'], true) ?: [];
        $cancel = (bool)$run['cancel_requested_at'];
        switch ($op) {
            case 'agentStart':
                if ($run['status'] === 'queued') {
                    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running', 'updated_at' => time()], ['id' => $run['id']])->execute();
                    ChatApi::event($run, 'started', 'Начинаю работу.');
                } elseif ((int)$run['deliveries'] > 1) {
                    ChatApi::event($run, 'step', 'Продолжаю после перезапуска исполнителя');
                }
                $message = (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat['id'], 'id' => $run['message_id']])->select('text')->scalar();
                return [
                    'message' => $message, 'messageId' => (int)$run['message_id'],
                    'confirmed' => json_decode($run['confirmation'] ?? 'null', true), 'state' => (object)$state, 'cancel' => $cancel,
                    'model' => $run['model'] ?? null, 'effort' => $run['effort'] ?? null,
                    // A repeated delivery of a run the executor already started (after a crash or a restart).
                    'redelivered' => $run['status'] === 'running' && (int)$run['deliveries'] > 1,
                    'knowledge' => ProjectRulesStore::forRun((int)$chat['site_id']),
                ];
            case 'agentHeartbeat':
                return ['cancel' => $cancel, 'notes' => empty($data['acceptsNotes']) ? [] : self::notes($run, $state)];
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
                ChatApi::event($run, $type, $text);
                // Only an executor that declares it reads the notes gets them; otherwise they start a follow-up run.
                return ['cancel' => $cancel, 'notes' => empty($data['acceptsNotes']) ? [] : self::notes($run, $state)];
            case 'agentClaimWrite':
                if ($cancel) {
                    return ['claimed' => false, 'cancel' => true];
                }
                if (!empty($state['claimed'])) {
                    return ['claimed' => false];
                }
                $state['claimed'] = true;
                break;
            case 'agentWriteResult':
                $state['outcome'] = $data['outcome'] ?? null;
                break;
            case 'agentFinish':
                $screenshots = [];
                $files = $data['screenshots'] ?? [];
                if (!is_array($files) || count($files) > 4) {
                    throw new BadRequestHttpException();
                }
                foreach ($files as $file) {
                    $bytes = base64_decode((string)($file['base64'] ?? ''), true);
                    if (!$bytes || strlen($bytes) > 1000000 || substr($bytes, 0, 3) !== "\xff\xd8\xff"
                        || !preg_match('/^preview-[0-9]+-(phone|desktop)\.jpg$/D', (string)($file['name'] ?? ''))) {
                        throw new BadRequestHttpException();
                    }
                    $screenshots[] = ['name' => $file['name'], 'bytes' => $bytes];
                }
                $pending = isset($data['pending']) && is_array($data['pending']) ? $data['pending'] : null;
                $status = !empty($data['canceled']) ? 'canceled' : (!empty($data['failed']) || !empty($data['expired']) ? 'failed' : 'succeeded');
                $text = mb_substr((string)($data['text'] ?? ''), 0, 6000) ?: 'Готово.';
                $record = $data['record'] ?? null;
                if (is_array($record) && ($link = ChatApi::recordLink((string)($record['tool'] ?? ''), (int)($record['id'] ?? 0)))
                    && !str_contains($text, $link['url'])) {
                    $text .= "\n\n[" . $link['label'] . '](' . $link['url'] . ')';
                }
                self::saveUsage($run, $data['usage'] ?? null);
                ChatApi::finish($run, $status, $text, $pending, $screenshots);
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
