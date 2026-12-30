<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\exceptions\JobPermanentException;
use skeeks\cms\job\exceptions\JobTransientException;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;
use Yii;
use yii\db\Query;

/**
 * cms-ai.run: hands one run to the executor and observes it without holding a connection.
 *
 * The first delivery posts the run to the executor (POST /runs), which accepts it at once; progress and
 * the result come back through the bridge (RunBridge). The job then requeues itself every
 * `observeSeconds` (cms-job requestRequeue: no worker is held and no attempt is spent) and reads the
 * run: finished — done; stop or deadline ignored by the executor — closes the run itself; the executor
 * silent for `staleSeconds` — asks it about the run and redelivers with a new lease (the old one is fenced
 * in RunBridge) or closes the run with a reason. A released run (graceful restart of the executor) is
 * redelivered with its checkpoint. The contract with the executor: skeeks-ai-runner README.
 *
 * Before every hand-over the targets of the run are put together: the CRM with the employee's token, the project's site with a
 * key of its own (RunTargets). The executor gets a separate link key for the bridge.
 *
 * A run is handed over to the server it was made on (Servers::ofRun) and asked for only there. A server found silent is left alone for a while: the lane has one
 * worker, and waiting for a dead machine would hold the runs of the others.
 *
 * Runs of clients take no more than CLIENT_RUNS places at an executor (params cmsAi.client.parallel, `parallel` of the server), all services together: the
 * rest of it is the studio's. Whose turn it is — ClientQueue. A run without a place is not handed over; it waits here, up to CLIENT_QUEUE
 * seconds, and the person is told how long it may take.
 */
final class RunJobHandler extends AbstractJobHandler
{
    /** Timing of the observer; params cmsAi.runTiming may override any value (tests, tuning). */
    public const TIMING = [
        'observeSeconds' => 20,     // pause between two observations
        'staleSeconds' => 150,      // no call from the executor for this long: ask it (its own limit is 120)
        'downSeconds' => 300,       // executor unreachable and silent for this long: close the run
        'cancelGraceSeconds' => 60, // a stop the executor did not act on: close the run
        'expireGraceSeconds' => 120, // past the deadline the executor did not end the run: close it
        'busyWaitSeconds' => 600,   // an executor busy or restarting at the first delivery: wait this long
        'maxDeliveries' => 3,       // the first delivery and two redeliveries after a lost executor
        'connectSeconds' => 5,
        'requestSeconds' => 15,
        'slowSeconds' => 25,        // the site made its key longer than this: the hand-over goes to the next pass of the job
    ];
    /** The contract of POST /runs: 2 — a list of targets, each with its key, and a link key (skeeks-ai-runner after 1.1). */
    public const CONTRACT = 2;
    /** The contract of a run in the mode «Подтверждать за меня» only: changes of the site inside the run, agentAct (after 1.2.1). */
    public const CONTRACT_APPROVAL = 3;
    /** The contract of «Вернуть как было» only: no engine, the changes of one answer back (Reverts; after 1.2.1). */
    public const CONTRACT_REVERT = 4;
    public const CLIENT_RUNS = 1;
    public const CLIENT_QUEUE = 1800;
    /** Seconds between two looks of a waiting run at the line: a place that is free is not left so for long. */
    private const CLIENT_LOOK = 10;
    private const CLIENT_LOCK = 'cms-ai-client-runs';

    public static function timing(): array
    {
        $custom = Yii::$app->params['cmsAi']['runTiming'] ?? [];
        return array_map('intval', array_intersect_key((is_array($custom) ? $custom : []) + self::TIMING, self::TIMING));
    }

    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $job = $context->getRun();
        $runId = (int)($job->getPayload()['run'] ?? 0);
        $run = (new Query())->from(ChatApi::RUN)->where(['id' => $runId, 'job_run_id' => $job->id])->one();
        if (!$run) {
            throw new JobPermanentException('Поручение не найдено.');
        }
        if (!in_array($run['status'], ChatApi::ACTIVE, true)) {
            return;
        }
        $t = self::timing();
        $now = time();
        $reporter->setStage('agent', 'Выполнение поручения');
        if ($run['cancel_requested_at'] && $now - (int)$run['cancel_requested_at'] > $t['cancelGraceSeconds']) {
            self::close($run, 'canceled', 'Поручение остановлено. Выполненные шаги сохранены в ходе работы.');
            return;
        }
        if ($run['deadline_at'] && $now > (int)$run['deadline_at'] + $t['expireGraceSeconds']) {
            self::close($run, 'failed', self::expiredText($run));
            return;
        }
        $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->one();
        if (($refusal = Projects::chatRefusal($chat)) !== null) {
            self::close($run, 'failed', $refusal);
            return;
        }
        $token = RunCredentials::decrypt($run['credential']);
        // A run without a CRM token at all works without the CRM; one that cannot be read is lost.
        if ($token === null && $run['credential'] !== null) {
            self::close($run, 'failed', 'Доступ поручения истёк, поручение не выполнено. Отправьте его ещё раз.');
            return;
        }
        $server = Servers::ofRun($run);
        $base = Servers::base($server);
        if ($base === '') {
            self::close($run, 'failed', 'Исполнитель SkeekS AI не настроен.');
            throw new JobPermanentException('Исполнитель SkeekS AI не настроен.');
        }

        if ($run['lease'] === null) {
            // Not delivered yet, or released by an executor that stops gracefully.
            $first = (int)$run['deliveries'] === 0;
            if (Space::of($run) !== null && !Reverts::is($run) && !Clients::worksOn((string)$run['engine'])) {
                // Accepted before the list of cmsAi.client.engines was changed: it does not go out, also when an executor has given it back.
                self::close($run, 'failed', 'Поручение не выполнено: помощник обновился, пока оно ждало очереди. Отправьте его ещё раз в новом чате.');
                return;
            }
            // The connection has run out of its limit while the order waited: the executor could only refuse it. Nothing is spent.
            $spent = $first && !Reverts::is($run) ? EngineLimits::refusal($run) : null;
            if ($spent !== null) {
                self::close($run, 'failed', RunWork::get()->whole($run) ? RunWork::get()->later(EngineLimits::ban((string)$run['engine'], (string)$run['model'])['until'] ?? null) : $spent);
                return;
            }
            if ($first && Space::of($run) !== null && !ClientQueue::mayGo($runId)) {
                $this->waitForPlace($context, $reporter, $run, $t);
                return;
            }
            if ($first && Servers::silent($server)) {
                $this->waitForServer($context, $reporter, $run, $t);
                return;
            }
            if ($first && ($wait = RunWork::get()->waits($run)) !== null) {
                [$line, $longest, $refusal] = $wait;
                if ($now - (int)$run['created_at'] > $longest) {
                    self::close($run, 'failed', $refusal);
                    return;
                }
                $this->observe($context, $reporter, $t, $line);
            }
            $targets = $this->targets($context, $reporter, $run, $chat, $token);
            if ($targets === null) {
                return;
            }
            $result = $this->deliver($run, $targets, $base, $t);
            if ($result === 'accepted') {
                $this->observe($context, $reporter, $t, 'Поручение передано исполнителю');
            }
            if ($result === 'full' || ($result === 'busy' && $first && Space::of($run) !== null)) {
                // The machine is full of the studio's own runs: for a client it is the same line, with the same words.
                $this->waitForPlace($context, $reporter, $run, $t);
                return;
            }
            if ($result === 'busy') {
                if ($first && $now - (int)$run['created_at'] > $t['busyWaitSeconds']) {
                    self::close($run, 'failed', 'Исполнитель SkeekS AI занят другими поручениями. Повторите поручение позже.');
                    return;
                }
                $this->observe($context, $reporter, $t, 'Ждёт свободного исполнителя');
            }
            if (!$first) {
                // A released run waits for the restarted executor, but not forever.
                if ($now - (int)$run['contact_at'] > $t['downSeconds']) {
                    self::close($run, 'failed', 'Исполнитель SkeekS AI не вернулся после перезапуска, поручение прервано. Выполненные шаги сохранены в ходе работы.');
                    return;
                }
                $this->observe($context, $reporter, $t, 'Ждёт перезапуска исполнителя');
            }
            if (Servers::silent($server)) {
                $this->waitForServer($context, $reporter, $run, $t);
                return;
            }
            if ($job->attempt >= $job->max_attempts) {
                self::close($run, 'failed', 'Исполнитель SkeekS AI сейчас недоступен, поручение не выполнено. Повторите его позже.');
                throw new JobPermanentException('Исполнитель недоступен: ' . $result);
            }
            throw new JobTransientException('Исполнитель недоступен: ' . $result);
        }

        if ($now - (int)$run['contact_at'] <= $t['staleSeconds']) {
            $this->observe($context, $reporter, $t, 'Исполнитель работает');
        }
        // The engine's work is done and only its answer was not saved: never deliver it again (the engine would do it all
        // over), close the run with that reason.
        $answerRefused = !empty((json_decode((string)$run['state'], true) ?: [])['answerRefused']);
        if ($answerRefused) {
            self::close($run, 'failed', RunBridge::ANSWER_UNSAVED);
            return;
        }
        // The executor has been silent: ask it whether it still runs this delivery.
        $status = Servers::silent($server) ? null : $this->executorStatus($base, $runId, $t, $server);
        if ($status === null) {
            if ($now - (int)$run['contact_at'] > $t['downSeconds']) {
                self::close($run, 'failed', 'Исполнитель SkeekS AI перестал отвечать, поручение прервано. Выполненные шаги сохранены в ходе работы.');
                return;
            }
            $this->observe($context, $reporter, $t, 'Исполнитель не отвечает');
        }
        if (in_array($status['state'] ?? '', ['accepted', 'running'], true) && hash_equals((string)$run['lease'], (string)($status['lease'] ?? ''))) {
            $this->observe($context, $reporter, $t, 'Исполнитель работает');
        }
        // The executor gave up handing over the answer of this delivery (the service never took it): the same.
        if (($status['answer'] ?? null) === 'rejected' && hash_equals((string)$run['lease'], (string)($status['lease'] ?? ''))) {
            self::close($run, 'failed', RunBridge::ANSWER_UNSAVED);
            return;
        }
        // The executor lost the run (restarted, crashed, stopped without contact): fence it and hand the run again.
        if ((int)$run['deliveries'] >= $t['maxDeliveries']) {
            self::close($run, 'failed', 'Поручение прервано: исполнитель SkeekS AI несколько раз перезапускался. Выполненные шаги сохранены в ходе работы.');
            return;
        }
        if ($run['deadline_at'] && $now >= (int)$run['deadline_at']) {
            self::close($run, 'failed', self::expiredText($run));
            return;
        }
        Yii::$app->db->createCommand()->update(ChatApi::RUN, ['lease' => null], ['id' => $runId, 'lease' => $run['lease']])->execute();
        $run = ChatApi::findRun($runId);
        $targets = $this->targets($context, $reporter, $run, $chat, $token);
        if ($targets === null) {
            return;
        }
        $result = $this->deliver($run, $targets, $base, $t);
        $this->observe($context, $reporter, $t, $result === 'accepted' ? 'Поручение передано исполнителю снова' : 'Исполнитель недоступен');
    }

    /** One of several servers does not answer: its first runs wait for it a while, spending no attempt of the job, and are closed then. */
    private function waitForServer(JobContext $context, JobReporterInterface $reporter, array $run, array $t): void
    {
        if (time() - (int)$run['created_at'] > max($t['busyWaitSeconds'], (int)(Space::of($run) !== null ? Clients::params()['queueSeconds'] ?? self::CLIENT_QUEUE : 0))) {
            self::close($run, 'failed', 'Исполнитель SkeekS AI сейчас недоступен, поручение не выполнено. Юниты не потрачены, повторите его позже.');
            return;
        }
        // Not «asked just now»: in the line of clients it steps aside for nobody, its server serves none.
        $this->observe($context, $reporter, $t, 'Сервер не отвечает, поручение ждёт');
    }

    /** All places of clients are taken: the run waits for one, then is closed. */
    private function waitForPlace(JobContext $context, JobReporterInterface $reporter, array $run, array $t): void
    {
        $limit = (int)(Clients::params()['queueSeconds'] ?? self::CLIENT_QUEUE);
        if (time() - (int)$run['created_at'] > max(60, $limit)) {
            self::close($run, 'failed', 'Сейчас слишком много поручений, до вашего очередь не дошла. Юниты не потрачены, отправьте его ещё раз позже.');
            return;
        }
        // Asked just now: that keeps him in the line (ClientQueue::FRESH).
        Yii::$app->db->createCommand()->update(ChatApi::RUN, ['updated_at' => time()], ['id' => $run['id'], 'deliveries' => 0])->execute();
        self::tellWait($run);
        $this->observe($context, $reporter, ['observeSeconds' => min(self::CLIENT_LOOK, $t['observeSeconds'])] + $t, 'Ждёт свободного места для клиентов');
    }

    /** The line of the progress for one who waits; a new one only when something has changed for him. */
    private static function tellWait(array $run): void
    {
        $wait = ClientQueue::wait((int)$run['id']);
        // His turn, and the machine has no room yet: nothing to count from.
        $minutes = 'примерно ' . self::about($wait['minutes'] ?? 1) . ' мин';
        $text = $wait === null ? 'В очереди: жду свободное место' : match ($wait['reason']) {
            'site' => 'Жду, пока закончится другое поручение с этим сайтом: ' . $minutes,
            'own' => 'Жду, пока закончится другое ваше поручение: ' . $minutes,
            default => 'В очереди: ' . $minutes . ($wait['ahead'] ? '. Перед вами поручений: ' . $wait['ahead'] : ''),
        };
        $last = (new Query())->from(ChatApi::EVENT)->where(['run_id' => $run['id'], 'type' => 'step'])->select('text')->orderBy(['id' => SORT_DESC])->scalar();
        $last === $text || ChatApi::event($run, 'step', $text);
    }

    /** A guess is not told to a minute. */
    private static function about(int $minutes): int
    {
        foreach ([1, 2, 3, 5, 10, 15, 20, 30] as $step) {
            if ($minutes <= $step) {
                return $step;
            }
        }
        return (int)(ceil($minutes / 10) * 10);
    }

    /** Requeues the observer; a fresh contact is reported as remote execution for the job list. */
    private function observe(JobContext $context, JobReporterInterface $reporter, array $t, string $message): never
    {
        $reporter->setResult(['_job_execution' => ['state' => 'running', 'observed_at' => time()]]);
        $reporter->setStage('agent', $message);
        $context->requestRequeue($t['observeSeconds']);
    }

    /**
     * Where the run may work and with what keys, for the body of POST /runs; an empty list — only with its folder. Null — the
     * run was closed with a reason. The key of a site may take a while: then the job goes on in its next pass.
     */
    private function targets(JobContext $context, JobReporterInterface $reporter, array $run, array $chat, ?string $token): ?array
    {
        $started = time();
        $site = RunTargets::prepare($run, $chat, $run['deadline_at'] ? max(60, (int)$run['deadline_at'] - $started) : self::limit($run));
        if ($site['state'] === 'failed') {
            self::close($run, 'failed', $site['reason']);
            return null;
        }
        if ($site['state'] === 'wait') {
            $reporter->setStage('agent', 'Сайт проекта не ответил, спрошу ещё раз');
            $context->requestRequeue(RunTargets::PAUSE);
        }
        if (Reverts::is($run) && $site['state'] !== 'ready') {
            self::close($run, 'failed', 'Возврат не начат: ' . ($site['reason'] ?? 'у проекта больше нет сайта.'));
            return null;
        }
        if (!RunCredentials::allowed($run, $chat)) {
            // Asked anew at every hand-over, whatever the run was made with.
            $token = null;
        }
        if (Approval::ofRun($run)) {
            // This mode is the work with the site and nothing else: without it the run does not begin.
            if ($site['state'] !== 'ready') {
                self::close($run, 'failed', 'Поручение не начато: ' . ($site['reason'] ?? 'у проекта больше нет сайта.') . ' В режиме «Подтверждать за меня» помощник работает только с сайтом проекта.');
                return null;
            }
        }
        // What the engine and the employee are told about a closed site (RunBridge: agentStart).
        $state = json_decode((string)$run['state'], true) ?: [];
        $notice = $site['state'] === 'closed' ? $site['reason'] : null;
        if ($notice !== ($state['siteClosed'] ?? null)) {
            $state = ($notice === null ? [] : ['siteClosed' => $notice]) + array_diff_key($state, ['siteClosed' => 1]);
            Yii::$app->db->createCommand()->update(ChatApi::RUN, ['state' => json_encode((object)$state, JSON_THROW_ON_ERROR)], ['id' => $run['id'], 'lease' => null])->execute();
            $notice !== null && ChatApi::event($run, 'step', 'Сайт проекта закрыт: ' . $notice);
        }
        if (time() - $started > self::timing()['slowSeconds']) {
            $context->requestRequeue(1);
        }
        return array_merge($token === null ? [] : [['kind' => 'crm', 'url' => RunCredentials::resourceOrigin($token), 'key' => $token]],
            $site['state'] === 'ready' ? [['kind' => 'site', 'url' => $site['row']['url'], 'key' => $site['key']]] : []);
    }

    private static function limit(array $run): int
    {
        return max(60, (int)($run['time_limit'] ?: ProjectRulesStore::RUN_MINUTES * 60));
    }

    /**
     * Posts the run with a new lease. 'accepted' — the executor took it (or answered nothing, but may have:
     * a lost answer is settled by the next observations); 'busy' — busy or restarting; 'full' — no place for a client's run; other — refused.
     */
    private function deliver(array $run, array $targets, string $base, array $t): string
    {
        $lease = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = time();
        $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->one();
        $deadline = $run['deadline_at'] ? (int)$run['deadline_at'] : $now + self::limit($run);
        [$link, $hash] = RunCredentials::link();
        // The lease is stored before the post: the executor's first call may come before our answer.
        $store = static fn(): int => Yii::$app->db->createCommand()->update(ChatApi::RUN, [
            'lease' => $lease, 'link_hash' => $hash, 'deliveries' => (int)$run['deliveries'] + 1, 'delivered_at' => $run['delivered_at'] ?: $now,
            'deadline_at' => $deadline, 'contact_at' => $now, 'updated_at' => $now,
        ], ['id' => $run['id'], 'status' => ChatApi::ACTIVE, 'lease' => null])->execute();
        if (Space::of($run) !== null && (int)$run['deliveries'] === 0) {
            // Two jobs never take the last place together: it is counted and taken under one lock.
            $db = Yii::$app->db;
            // Places are counted by servers, so is the lock.
            $lock = self::CLIENT_LOCK . (($server = Servers::ofRun($run)) === Servers::MAIN ? '' : '-' . $server);
            if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 5)', [':n' => $lock])->queryScalar()) {
                return 'full';
            }
            try {
                if (!ClientQueue::mayGo((int)$run['id'])) {
                    return 'full';
                }
                $stored = $store();
            } finally {
                $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => $lock])->queryScalar();
            }
        } else {
            $stored = $store();
        }
        if (!$stored) {
            return 'fenced';
        }
        // The chat's project; the CRM content of the run is bounded by the chat's own site (bridge operation `get`).
        $project = (int)$chat['ai_project_id'];
        $body = [
            'version' => Reverts::is($run) ? self::CONTRACT_REVERT : (Approval::ofRun($run) ? self::CONTRACT_APPROVAL : self::CONTRACT), 'run' => (int)$run['id'], 'chat' => (int)$run['chat_id'], 'lease' => $lease,
            'project' => ['kind' => 'project', 'id' => $project],
            'workspace' => ['project' => $project, 'chat' => (int)$run['chat_id'], 'mode' => 'project'],
            'targets' => $targets,
        ] + (Reverts::is($run) ? ['action' => Reverts::KIND] : []) + (Approval::ofRun($run) ? ['approval' => Approval::AUTO] : []) + [
            'timeLimitSeconds' => max(1, min(7200, $deadline - $now)),
        ] + (!Reverts::is($run) && ($pass = Gateway::pass($run, $deadline)) !== null ? ['pass' => $pass] : [])
          + (!Reverts::is($run) && ($imagePass = Gateway::imagePass($run, $deadline)) !== null ? ['imagePass' => $imagePass] : []);
        [$status, $answer] = $this->request('POST', $base . '/runs', $t, $body, $link, Servers::ofRun($run));
        if ($status === 202 || $status === 200) {
            return 'accepted';
        }
        if ($status === 0 && $answer === 'timeout') {
            return 'accepted';
        }
        // Not taken: the delivery did not happen, the lease is withdrawn.
        Yii::$app->db->createCommand()->update(ChatApi::RUN, ['lease' => null, 'deliveries' => (int)$run['deliveries']],
            ['id' => $run['id'], 'lease' => $lease])->execute();
        if ($status === 429 || $status === 503) {
            return 'busy';
        }
        if ($status === 507) {
            // The machine's disk is above the executor's limit (quota.diskFullPercent): no new runs until it is freed.
            self::close($run, 'failed', 'Сервис SkeekS AI временно не принимает поручения: на машине исполнения заканчивается место. Повторите поручение позже или сообщите администратору.');
            throw new JobPermanentException('Исполнитель не принимает поручения: на машине мало места (507).');
        }
        if ($status >= 400 && $status < 500) {
            $reason = is_array($answer) ? (string)($answer['error'] ?? '') : '';
            if ($status === 400 && str_contains($reason, 'версия договора') && Reverts::is($run)) {
                self::close($run, 'failed', 'Исполнитель SkeekS AI ещё не умеет возвращать прежнее. На сайте ничего не изменено, сообщите администратору.');
                throw new JobPermanentException('Исполнитель не понимает договор ' . self::CONTRACT_REVERT . ': обновите skeeks-ai-runner. ' . mb_substr($reason, 0, 200));
            }
            if ($status === 400 && str_contains($reason, 'версия договора') && Approval::ofRun($run)) {
                self::close($run, 'failed', 'Исполнитель SkeekS AI ещё не умеет работать в режиме «Подтверждать за меня». Включите «Спрашивать разрешение» и повторите поручение или сообщите администратору.');
                throw new JobPermanentException('Исполнитель не понимает договор ' . self::CONTRACT_APPROVAL . ': обновите skeeks-ai-runner. ' . mb_substr($reason, 0, 200));
            }
            if ($status === 400 && str_contains($reason, 'версия договора')) {
                // An executor from before this contract (skeeks-ai-runner up to 1.1): it is updated first, the CRM after it.
                self::close($run, 'failed', 'Исполнитель SkeekS AI ещё не обновлён и не принимает поручения от этой версии CRM. Сообщите администратору.');
                throw new JobPermanentException('Исполнитель не понимает договор ' . self::CONTRACT . ': обновите skeeks-ai-runner. ' . mb_substr($reason, 0, 200));
            }
            self::close($run, 'failed', 'Исполнитель отклонил поручение' . ($reason !== '' ? ': ' . mb_substr($reason, 0, 300) : '.'));
            throw new JobPermanentException("Исполнитель отклонил поручение ($status).");
        }
        return $status === 0 ? 'unreachable' : 'http ' . $status;
    }

    /** GET /runs/{id}; null when the executor is unreachable. */
    private function executorStatus(string $base, int $runId, array $t, string $server): ?array
    {
        [$status, $answer] = $this->request('GET', $base . '/runs/' . $runId, $t, null, null, $server);
        return $status === 200 && is_array($answer) ? $answer : null;
    }

    /** @return array{0:int,1:mixed} HTTP status (0 — no answer) and the decoded body (or 'timeout'). */
    private function request(string $method, string $url, array $t, ?array $body = null, ?string $link = null, string $server = Servers::MAIN): array
    {
        $headers = ['X-Skeeks-AI-Bridge: ' . Servers::key($server)];
        if ($link !== null) {
            $headers[] = 'Authorization: Bearer ' . $link;
        }
        $curl = curl_init($url);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $t['connectSeconds'], CURLOPT_TIMEOUT => $t['requestSeconds'],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers];
        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($curl, $options);
        $text = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $timedOut = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT && $status === 0 && curl_getinfo($curl, CURLINFO_CONNECT_TIME) > 0;
        $text === false && !Servers::reached($curl) && Servers::failed($server);
        curl_close($curl);
        if ($text === false) {
            return [0, $timedOut ? 'timeout' : null];
        }
        return [$status, json_decode((string)$text, true)];
    }

    private static function expiredText(array $run): string
    {
        if (Reverts::is($run)) {
            return 'Возврат занял слишком много времени и остановлен. Нажмите ещё раз, он продолжится с того же места.';
        }
        $minutes = (int)round(max(60, (int)$run['time_limit']) / 60);
        return "Срок поручения ($minutes мин) истёк, работа остановлена. Выполненные шаги сохранены в ходе работы; напишите в чат, что делать дальше.";
    }

    /** Ends the run on the service side; the executor's next call gets done and stops. */
    public static function close(array $run, string $status, string $text): void
    {
        Yii::$app->db->transaction(static function () use ($run, $status, $text) {
            ChatApi::lock((int)$run['chat_id']);
            $current = ChatApi::findRun((int)$run['id']);
            if (!in_array($current['status'], ChatApi::ACTIVE, true)) {
                return;
            }
            Yii::$app->db->createCommand()->update(ChatApi::RUN, ['lease' => null], ['id' => $current['id']])->execute();
            ChatApi::finish($current, $status, $text, null);
        });
    }
}
