<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\job\models\CmsJobRun;
use Yii;
use yii\db\Query;
use yii\db\Transaction;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\TooManyRequestsHttpException;

/**
 * Operations of SkeekS AI API v1 for the authenticated employee of this installation.
 * The site panel calls them in process; remote clients will reach the same operations over HTTPS.
 * Nothing here waits for the engine: a message becomes a run, the client reads its events.
 *
 * The operations are one for the studio and for clients of SkeekS AI (Space, Clients): scope() finds only chats of the space the
 * request works in. What a client gets is narrower: no engines and tokens (ClientModels::state), no technical words (ClientText).
 */
final class ChatApi
{
    public const CHAT = '{{%cms_ai_chat}}';
    public const MESSAGE = '{{%cms_ai_chat_message}}';
    public const ATTACHMENT = '{{%cms_ai_attachment}}';
    public const RUN = '{{%cms_ai_run}}';
    public const EVENT = '{{%cms_ai_run_event}}';
    public const JOB_TYPE = 'cms-ai.run';
    public const ACTIVE = ['queued', 'running'];
    public const DEFAULT_TITLE = 'Новый чат';

    /** Engine profiles the employee may choose: configured ones with their permission (AiAccess). */
    public static function engines(int $userId): array
    {
        return AiAccess::engines($userId);
    }

    /**
     * A note for an administrator of the installation: engine profiles switched on in params that nobody can choose
     * because their permission was never created (AiAccess::enginesWithoutPermission). Null for everybody else.
     */
    public static function setupNotice(): ?string
    {
        if (!Projects::isAdmin()) {
            return null;
        }
        $missing = AiAccess::enginesWithoutPermission();
        if (!$missing) {
            return null;
        }
        $names = ModelCatalog::engineTitles($missing);
        $list = implode(', ', array_map(static fn(string $e) => '«' . ($names[$e] ?? $e) . '» (' . $e . ')', $missing));
        return (count($missing) > 1 ? 'Профили движков ' . $list . ' включены' : 'Профиль движка ' . $list . ' включён')
            . ' в настройках, но право на ' . (count($missing) > 1 ? 'них' : 'него') . ' ещё не создано, поэтому в окне ' . (count($missing) > 1 ? 'их' : 'его')
            . ' нет. Выполните на сайте php yii rbac/init: право получат администраторы, другим сотрудникам его выдают в правах доступа.';
    }

    /** Owner, site and space of the employee's chats; every operation of the API starts here and checks the right. */
    public static function scope(): array
    {
        AiAccess::ensure();
        return ['owner_id' => (int)Yii::$app->user->id, 'site_id' => (int)Yii::$app->skeeks->site->id, 'space_deal_id' => Space::current()];
    }

    /** Where a chat is going whose move is not finished (`id` null — out of projects), or null when it goes nowhere. */
    private static function movingTo(array $chat): ?array
    {
        $to = (int)($chat['move_project_id'] ?? 0);
        if (!$to) {
            return null;
        }
        $name = Projects::labels([$to])[$to] ?? null;
        return ['id' => $name === null ? null : $to, 'name' => $name];
    }

    private static function models(array $engines): array
    {
        $models = [];
        foreach ($engines as $engine) {
            $models[$engine] = ModelCatalog::forEngine($engine);
        }
        return $models;
    }

    /**
     * The state of a chat not started yet, in the project it is going to be opened in (null — without one): engines,
     * models, limits and the unit account of that project. The chat itself appears with its first message (send).
     * $record — `cms_deal:15`, the record whose card it is opened from.
     */
    public static function blank(?int $projectId = null, ?string $record = null): array
    {
        $scope = self::scope();
        $project = $projectId !== null ? Projects::require($projectId) : null;
        $own = self::ownRecord($record, $projectId);
        $engines = self::engines($scope['owner_id']);
        $target = $project ? ProjectTargets::view((int)$project['id']) : null;
        $engine = self::blankEngine($engines, $target !== null && $target['closed'] === null);
        $state = ['chatId' => null, 'title' => self::DEFAULT_TITLE, 'engine' => $engines[0] ?? null, 'engines' => $engines,
            'models' => self::models($engines), 'model' => null, 'effort' => null, 'engineEfforts' => self::engineEfforts($engines),
            'engineTitles' => ModelCatalog::engineTitles($engines), 'setupNotice' => self::setupNotice(),
            'limitNotice' => UsageLimits::refusal($scope['site_id'], $scope['owner_id']),
            'engineLimits' => EngineLimits::forWindow($engines) ?: null,
            // The unit account of the project (UnitGate): balance, term and the refusal known in advance; null — accounting off.
            'units' => self::unitsState($scope['site_id'], null, $engine[0], $engine[1], $projectId),
            'approval' => Approval::view(null, $projectId), 'actions' => [],
            'project' => $project ? Projects::info($project) + ['links' => ProjectLinks::rows((int)$project['id']), 'target' => $target] : null, 'projectNotice' => null, 'moving' => false, 'movingTo' => null,
            'record' => $own ? (ProjectLinks::describe([$own])[0] ?? null) : null, 'history' => [], 'files' => [], 'pending' => null, 'proposal' => null, 'memoryProposal' => null, 'brief' => null, 'run' => null, 'events' => [], 'resume' => null, 'lastEventId' => 0]
            + self::modelHints($engines, $target) + Workspace::chatState(['workspace_changed' => null, 'workspace_state' => null], $project);
        return Space::isClient() ? ClientModels::state($state, null) : $state;
    }

    /** What a new chat runs on unless another is chosen, for the balance known in advance: [engine, model]. */
    private static function blankEngine(array $engines, bool $site): array
    {
        return (Space::isClient() ? ClientModels::start($site) : null) ?? [(string)($engines[0] ?? ''), ''];
    }

    /** Models an employee is advised against while the site of the project is open to him (ClientModels::hints). */
    private static function modelHints(array $engines, ?array $target): array
    {
        return ['modelHints' => !Space::isClient() && $target !== null && ($target['closed'] ?? null) === null ? ClientModels::hints($engines) : []];
    }

    /** What going on in the chat after a break costs with each model of its engine (ChatResume). */
    private static function resume(array $chat): ?array
    {
        $engine = (string)$chat['engine'];
        $models = [];
        if (Space::isClient()) {
            foreach (ClientModels::all() as $code => $m) {
                $m['engine'] === $engine && $models[$code] = ModelCatalog::resolve($engine, $m['model']);
            }
        } else {
            foreach (array_merge([''], array_column(ModelCatalog::forEngine($engine), 'id')) as $id) {
                $models[$id] = ModelCatalog::resolve($engine, (string)$id);
            }
        }
        return ChatResume::of($chat, $models);
    }

    /**
     * The record a chat is opened from, when it says something the project's links do not: [kind, record_id] or null. It must
     * be open to the employee (else 404).
     */
    private static function ownRecord(?string $record, ?int $projectId): ?array
    {
        if ($record === null || $record === '') {
            return null;
        }
        [$found] = ProjectLinks::resolve([$record]);
        return self::recordRef(['record_kind' => $found[0], 'record_id' => $found[1]], $projectId ? ProjectLinks::refs($projectId) : []);
    }

    /** The record the chat was opened from, as a reference of ProjectLinks; null — none, or one of $links (the project's) already. */
    public static function recordRef(array $chat, array $links = []): ?array
    {
        if (empty($chat['record_kind']) || empty($chat['record_id'])) {
            return null;
        }
        foreach ($links as $link) {
            if ($link['kind'] === $chat['record_kind'] && (int)$link['record_id'] === (int)$chat['record_id']) {
                return null;
            }
        }
        return ['kind' => (string)$chat['record_kind'], 'record_id' => (int)$chat['record_id']];
    }

    /** Chat state for opening; without an ID the employee's latest chat is chosen, else a new one without a project. */
    public static function chat(?int $id): array
    {
        $scope = self::scope();
        if ($id === null) {
            $id = (new Query())->from(self::CHAT)->where($scope)
                ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])->select('id')->scalar() ?: null;
        }
        if ($id === null) {
            return self::blank();
        }
        $engines = self::engines($scope['owner_id']);
        $models = self::models($engines);
        $chat = self::find((int)$id);
        self::reconcile((int)$chat['id']);
        $chat = self::find((int)$id);
        $project = Projects::row((int)$chat['ai_project_id']);
        $refusal = Projects::chatRefusal($chat);
        // Links of the project and the record the chat was opened from, asked for at once.
        $open = $project && $project['kind'] === Projects::PROJECT && $refusal === null;
        $refs = $open ? ProjectLinks::refs((int)$project['id']) : [];
        $own = self::recordRef($chat, $refs);
        $links = ProjectLinks::describe(array_merge($own ? [$own] : [], $refs));
        $record = $own && $links ? array_shift($links) : null;
        $run = self::latestRun((int)$chat['id']);
        $events = $run && in_array($run['status'], self::ACTIVE, true) ? self::runEvents((int)$run['id']) : [];
        $runStats = [];
        // With accounting on: units of the answer for everybody (unitsEstimated — counted by time, unitsUnknown — a run
        // without units: no rate for its model); tokens, the model and the price only to those who may see them.
        $units = UnitGate::enabled();
        $tokens = self::showTokens();
        foreach ((new Query())->from(self::RUN)->where(['chat_id' => $chat['id'], 'kind' => null])->andWhere(['not in', 'status', self::ACTIVE])
            ->select(['message_id', 'tokens_input', 'tokens_cached', 'tokens_output', 'cost_usd', 'model', 'created_at', 'finished_at', 'units', 'units_basis', 'free', 'state', 'images'])->all() as $row) {
            $stat = &$runStats[$row['message_id']];
            // How strong a special work was made (RunWork): the studio's own business.
            if (!Space::isClient() && ($level = (json_decode((string)$row['state'], true) ?: [])['level'] ?? null)) {
                $stat['level'] = (string)$level;
            }
            if ($tokens) {
                $stat['tokens'] = ($stat['tokens'] ?? 0) + (int)$row['tokens_input'] + (int)$row['tokens_output'];
                $stat['cached'] = ($stat['cached'] ?? 0) + (int)$row['tokens_cached'];
            }
            $stat['seconds'] = ($stat['seconds'] ?? 0) + max(0, (int)$row['finished_at'] - (int)$row['created_at']);
            if ($tokens) {
                $stat['cost'] = $row['cost_usd'] === null ? ($stat['cost'] ?? null) : (($stat['cost'] ?? 0) + (float)$row['cost_usd']);
                $stat['model'] = $row['model'] ? ModelCatalog::title((string)$row['model']) : ($stat['model'] ?? null);
            }
            if ($units && $row['free'] !== null && !$tokens) {
                // At the expense of the studio: the person is told so, not how much it was.
                $stat += ['units' => 0];
                $stat['free'] = true;
            } elseif ($units) {
                $stat['units'] = ($stat['units'] ?? 0) + (int)$row['units'];
                $stat['unitsEstimated'] = ($stat['unitsEstimated'] ?? false) || $row['units_basis'] === 'time';
                $stat['unitsUnknown'] = ($stat['unitsUnknown'] ?? false) || $row['units'] === null;
                if ((int)$row['images'] > 0 && $row['units'] !== null) {
                    // Of these units, the pictures: the dearest part of an answer is named.
                    $stat['images'] = ($stat['images'] ?? 0) + (int)$row['images'];
                    $stat['imageUnits'] = $stat['images'] * RunUnits::config()['perImage'];
                }
            }
            unset($stat);
        }
        $steps = [];
        foreach ((new Query())->from(['e' => self::EVENT])->innerJoin(['r' => self::RUN], 'r.id = e.run_id')
            ->where(['e.chat_id' => $chat['id'], 'e.type' => ['tool', 'step']])
            ->andWhere(['not in', 'r.status', self::ACTIVE])->andWhere(['r.kind' => null])
            ->select(['r.message_id', 'r.id', 'e.text'])->orderBy('e.id')->all() as $row) {
            $steps[$row['message_id']][] = self::stepText((string)$row['text']);
        }
        $target = $open ? ProjectTargets::view((int)$project['id']) : null;
        $state = [
            'chatId' => (int)$chat['id'],
            'title' => $chat['title'],
            'engine' => $chat['engine'],
            'engines' => $engines,
            'models' => $models,
            'model' => $chat['model'] ?? null,
            'effort' => $chat['effort'] ?? null,
            'engineEfforts' => self::engineEfforts($engines),
            'engineTitles' => ModelCatalog::engineTitles([(string)$chat['engine'], ...$engines]),
            'setupNotice' => self::setupNotice(),
            'limitNotice' => UsageLimits::refusal($scope['site_id'], $scope['owner_id']),
            'engineLimits' => EngineLimits::forWindow([(string)$chat['engine']]) ?: null,
            'units' => self::unitsState($scope['site_id'], $chat, (string)$chat['engine'], (string)($chat['model'] ?? '')),
            'record' => $record,
            // How changes are confirmed (Approval), null — nothing to choose; what was done on the site, under the answers.
            'approval' => $open ? Approval::view($chat, (int)$project['id']) : null,
            'actions' => (object)RunActions::shown($chat),
            // The chat's project (null — a chat without one), why work in it is closed to the employee, a move not finished yet.
            'project' => $open ? Projects::info($project) + ['links' => $links, 'target' => $target] : null,
            'projectNotice' => $refusal, 'moving' => (bool)(int)($chat['move_project_id'] ?? 0), 'movingTo' => self::movingTo($chat),
            'history' => (new Query())->from(self::MESSAGE)->where(['chat_id' => $chat['id']])
                ->select(['id', 'role', 'text'])->orderBy('id')->all(),
            'files' => array_map(static fn(array $f) => ['id' => (int)$f['id'], 'name' => $f['name'], 'size' => (int)$f['size'], 'message_id' => (int)$f['message_id'],
                'kind' => $f['kind'] ?: 'file', 'inline' => Workspace::inline($f['mime'] ?: Workspace::mime($f['name']))] + (self::expired($f) ? ['expired' => true] : []),
                (new Query())->from(['a' => self::ATTACHMENT])->innerJoin(['m' => self::MESSAGE], 'm.id = a.message_id')
                    ->where(['m.chat_id' => $chat['id']])->select(['a.id', 'a.name', 'a.size', 'a.message_id', 'a.kind', 'a.mime', 'a.store_key', 'a.expires_at'])->orderBy('a.id')->all()),
            'pending' => self::publicPending($pending = json_decode($chat['pending'] ?? 'null', true), $pending && Approval::enabled() && ($pending['target']['kind'] ?? '') === 'site' && RunWork::get()->steps((int)($pending['messageId'] ?? 0), (int)$chat['ai_project_id'])),
            'proposal' => Workspace::publicProposal($chat),
            // A record for the project's memory waiting for «Сохранить» (MemoryProposal); nothing of it in a project closed to him.
            'memoryProposal' => $open ? MemoryProposal::view($chat) : null,
            // What is gathered for a special work of the project (RunWork), once it has been begun.
            'brief' => $open ? RunWork::get()->view($chat) : null,
            'run' => $run ? self::runSummary($run) : null,
            'events' => $events,
            'steps' => (object)$steps,
            'runStats' => (object)$runStats,
            'context' => self::contextOf((int)$chat['id'], (string)$chat['engine'], self::showTokens()),
            'lastEventId' => (int)((new Query())->from(self::EVENT)->where(['chat_id' => $chat['id']])->max('id') ?: 0),
            'resume' => self::resume($chat),
        ] + self::modelHints([(string)$chat['engine']], $target) + Workspace::chatState($chat, $project);
        return Space::isClient() ? ClientModels::state($state, $chat) : $state;
    }

    /**
     * Stores the employee's message and queues its run. A repeated clientKey returns the
     * same run; a chat is created only together with its first message.
     *
     * Attachments go to the executor's store before the message is written (Workspace::store): the database keeps
     * their name, size, fingerprint and key. Up to 4 files of 25 MB each.
     *
     * A new chat opens in the project $data['project']; without it — among the employee's chats without a project. A chat
     * keeps its project; ChatApi::move changes it. $data['record'] — `cms_deal:15`, the record a new chat is opened from: the
     * assistant is told of it, unless the project is linked to it already. $data['approval'] — `auto` or `ask` for a new chat: the mode
     * «Подтверждать за меня» from its first message (Approval); the mode of a chat that is there is changed by Approval::set.
     *
     * A client chooses $data['model'] by its plain name (ClientModels), nothing else of the engine is taken from him; one that is not for
     * this chat is refused. His first
     * message in the personal profile makes the service and its free units (Gifts), after everything that can refuse the message itself.
     *
     * $build — only of a RunWork: the order of its button, `auto` — its changes are confirmed for the person until this run ends, `each` — every one is asked for. One
     * somebody else pays for, and one the person has asked for with $strong, runs on the engine of the work (RunWork::engine), or on the very one given in $strong; the
     * chat keeps its own. $more — kept in the state of the run.
     *
     * @param array $files [['name' => string, 'bytes' => string]], or `path` — a local file instead of `bytes`
     */
    public static function send(array $data, array $files, ?string $build = null, bool|array $strong = false, array $more = []): array
    {
        $scope = self::scope();
        $work = RunWork::get();
        $text = trim((string)($data['message'] ?? ''));
        $clientKey = (string)($data['clientKey'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $clientKey)) {
            throw new BadRequestHttpException('Некорректный ключ сообщения.');
        }
        if (count($files) > Workspace::MAX_FILES) {
            throw new BadRequestHttpException('Можно прикрепить до четырёх файлов.');
        }
        foreach ($files as $file) {
            $name = (string)($file['name'] ?? '');
            if (trim($name) === '' || mb_strlen($name) > 200 || preg_match('~[[:cntrl:]/\\\\]~', $name)
                || (isset($file['path']) ? (int)@filesize($file['path']) : strlen((string)($file['bytes'] ?? ''))) > Workspace::MAX_ATTACHMENT) {
                throw new BadRequestHttpException('Некорректное вложение: до 4 файлов, каждый до 25 МБ.');
            }
        }
        if ($text === '' && $files) {
            $text = 'Изучи приложенные файлы.';
        }
        if ($text === '' || mb_strlen($text) > 1800) {
            throw new BadRequestHttpException('Введите поручение до 1800 символов.');
        }
        $requestKey = hash('sha256', 'message|' . $clientKey);
        $model = trim((string)($data['model'] ?? ''));
        $effort = trim((string)($data['effort'] ?? ''));
        // Usage limits (UsageLimits), then the unit balance (UnitGate) before the bytes go anywhere; a repeat of an
        // accepted message is never refused. Both are checked again in the transaction (the balance under its lock).
        if (Space::isClient()) {
            $chosen = ClientModels::resolve($model, empty($data['chatId']) ? null : self::find((int)$data['chatId']), isset($data['project']) ? (int)$data['project'] : null);
            $chosen = ClientModels::forFiles($chosen, empty($data['chatId']) ? null : self::find((int)$data['chatId']), $files);
            [$data['engine'], $model, $effort] = [$chosen['engine'], $chosen['model'], $chosen['effort']];
            if (Space::current() === Space::PERSONAL) {
                // Before the service and its gift appear: a day that is over must not take them for nothing.
                if (($refusal = ClientSpend::refusal()) !== null) {
                    throw new TooManyRequestsHttpException($refusal);
                }
                Gifts::start();
                $scope = self::scope();
            }
        }
        $repeat = (new Query())->from(['r' => self::RUN])->innerJoin(['c' => self::CHAT], 'c.id = r.chat_id')
            ->where(['c.owner_id' => $scope['owner_id'], 'c.site_id' => $scope['site_id'], 'c.space_deal_id' => $scope['space_deal_id'], 'r.request_key' => $requestKey])->exists();
        $known = $own = null;
        $projectId = 0;
        if (!$repeat) {
            // The chat's or the chosen project first: a closed one gets neither the order nor its attachments.
            if (!empty($data['chatId'])) {
                $known = ChatMove::settle(self::find((int)$data['chatId']));
                $projectId = (int)$known['ai_project_id'];
                self::ensureFiles($known);
                Projects::ofChat($known, Projects::EDIT);
                self::ensureApproved($known);
            } elseif (isset($data['project'])) {
                $projectId = (int)Projects::require((int)$data['project'], Projects::EDIT)['id'];
            }
            if (!$known && isset($data['record'])) {
                $own = self::ownRecord((string)$data['record'], $projectId);
            }
            Space::isClient() && ClientModels::ensure($chosen['code'], $known, $projectId ?: null);
            Space::isClient() && ClientStorage::ensure(Space::current());
            UsageLimits::ensure($scope['site_id'], $scope['owner_id']);
            $engine = (string)($known['engine'] ?? $data['engine'] ?? '');
            $covered = UnitGate::enabled() && $work->covers($projectId, Space::current(), $build !== null);
            // The model an employee has chosen for the work: checked there, refused here only when its limit is spent.
            $chosen = is_array($strong) ? $strong : null;
            $on = $chosen ?? ($build !== null && ($covered || $strong) ? $work->engine() : null);
            if ($chosen !== null) {
                EngineLimits::ensure($chosen['engine'], $chosen['model']);
                UnitGate::enabled() && ($covered ? UnitGate::ensurePriced($chosen['engine'], $chosen['model']) : UnitGate::accept($scope['site_id'], $known, $chosen['engine'], $chosen['model'], false, $projectId));
            } elseif ($on !== null) {
                // Before the try is counted: the work waits for its model, a weaker one never takes its place in silence.
                if (($delay = $work->delay($on)) !== null) {
                    throw new TooManyRequestsHttpException($delay);
                }
                $covered || !UnitGate::enabled() || UnitGate::accept($scope['site_id'], $known, $on['engine'], $on['model'], false, $projectId);
            } elseif (in_array($engine, self::engines($scope['owner_id']), true)) {
                // A spent limit of the connection next: only here — an order that slips past it is closed by its job (RunJobHandler).
                EngineLimits::ensure($engine, $model);
                // Somebody else pays (RunWork): his balance is not asked.
                if (UnitGate::enabled()) {
                    $covered ? UnitGate::ensurePriced($engine, $model) : UnitGate::accept($scope['site_id'], $known, $engine, $model, false, $projectId);
                }
            }
        }
        // A client's service gets its server before anything of it is written there; the engine is looked at when the run is made.
        !$repeat && $projectId && Servers::ensure($projectId);
        // The bytes go to the executor first (content-addressed: a repeated message stores nothing new).
        $stored = [];
        if (!$repeat && !$projectId) {
            $projectId = Projects::personal($scope['site_id'], $scope['owner_id'], $scope['space_deal_id']);
            Servers::ensure($projectId);
        }
        foreach ($repeat ? [] : $files as $file) {
            $stored[] = ['name' => (string)$file['name']] + (isset($file['path']) ? Workspace::storeFile($projectId, $file['path']) : Workspace::store($projectId, (string)$file['bytes']));
        }
        $files = $stored;
        $db = Yii::$app->db;
        [$runId, $created] = $db->transaction(function () use ($db, $data, $scope, $text, $files, $requestKey, $model, $effort, $projectId, $own, $build, $strong, $more, $work) {
            $chatId = isset($data['chatId']) ? (int)$data['chatId'] : 0;
            if ($chatId) {
                // Ownership first: a repeated key of another employee's chat reveals nothing.
                self::find($chatId);
                self::lock($chatId);
                Space::isClient() && Clients::hold();
                $prior = (new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'request_key' => $requestKey])->select('id')->scalar();
                if ($prior) {
                    return [(int)$prior, false];
                }
                $chat = self::find($chatId);
                self::ensureFiles($chat);
                ChatMove::ensureSettled($chat);
                Projects::ofChat($chat, Projects::EDIT, true);
                if ((int)$chat['ai_project_id'] !== $projectId) {
                    throw new ConflictHttpException('Чат перенесён в другой проект — отправьте сообщение ещё раз.');
                }
                self::ensureApproved($chat);
                self::ensureEngine($chat, $scope['owner_id']);
                self::reconcile($chatId);
                if ((new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'status' => self::ACTIVE])->exists()) {
                    throw new ConflictHttpException('В этом чате уже выполняется поручение.');
                }
                UsageLimits::ensure($scope['site_id'], $scope['owner_id']);
                // Locks: the chat (above), then the account. A chat created before accounting gets its project's account now.
                $free = $build !== null ? $work->begin($projectId, $scope['space_deal_id']) : $work->talk($projectId, $scope['space_deal_id']);
                $on = is_array($strong) ? $strong : ($build !== null && ($free !== null || $strong) ? $work->engine() : null);
                $account = $free !== null ? null : UnitGate::accept($scope['site_id'], $chat, $on['engine'] ?? (string)$chat['engine'], $on['model'] ?? $model, true, $projectId);
                $own = UnitGate::remembered($account, $projectId);
                if ($own !== null && (int)($chat['account_id'] ?? 0) !== $own) {
                    $db->createCommand()->update(self::CHAT, ['account_id' => $own], ['id' => $chatId])->execute();
                    $chat['account_id'] = $own;
                }
            } else {
                // A repeated first message (the client lost the answer and has no chat ID yet)
                // returns the run of the chat it created instead of a second chat.
                Space::isClient() && Clients::hold();
                $prior = (new Query())->from(['r' => self::RUN])->innerJoin(['c' => self::CHAT], 'c.id = r.chat_id')
                    ->where(['c.owner_id' => $scope['owner_id'], 'c.site_id' => $scope['site_id'], 'c.space_deal_id' => $scope['space_deal_id'], 'r.request_key' => $requestKey])
                    ->select('r.id')->scalar();
                if ($prior) {
                    return [(int)$prior, false];
                }
                $engine = (string)($data['engine'] ?? '');
                if (!in_array($engine, self::engines($scope['owner_id']), true)) {
                    throw new ForbiddenHttpException('Движок недоступен для этой учётной записи.');
                }
                if (isset($data['project'])) {
                    Projects::require($projectId, Projects::EDIT, true);
                }
                $record = ($data['approval'] ?? null) === Approval::AUTO ? Approval::allow(null, $projectId) : null;
                // The window says which of the two it is; an older one says nothing of «Спрашивать разрешение», and that is no choice.
                is_string($data['approval'] ?? null) && Approval::remember($projectId, $data['approval']);
                UsageLimits::ensure($scope['site_id'], $scope['owner_id']);
                // The new chat gets the account of its project (nobody else can lock a chat not written yet).
                $free = $work->talk($projectId, $scope['space_deal_id']);
                $account = $free !== null ? null : UnitGate::accept($scope['site_id'], null, $engine, $model, true, $projectId);
                $db->createCommand()->insert(self::CHAT, $scope + ['ai_project_id' => $projectId] + [
                    'engine' => $engine, 'title' => mb_substr($text, 0, 100), 'updated_at' => time(),
                    'approval' => $record !== null ? Approval::AUTO : null, 'approval_record' => $record,
                    'record_kind' => $own['kind'] ?? null, 'record_id' => $own['record_id'] ?? null,
                ] + (($own = UnitGate::remembered($account, $projectId)) !== null ? ['account_id' => $own] : []))->execute();
                $chatId = (int)$db->lastInsertID;
                $chat = self::find($chatId);
            }
            // The model chosen at the composer applies to this and the next runs of the chat.
            if ($model !== '' && !ModelCatalog::allowed((string)$chat['engine'], $model)) {
                throw new ForbiddenHttpException('Эта модель недоступна для аккаунта.');
            }
            if ($effort !== '' && !in_array($effort, ModelCatalog::efforts((string)$chat['engine'], $model), true)) {
                throw new BadRequestHttpException('Эта глубина рассуждений недоступна для выбранной модели.');
            }
            $db->createCommand()->update(self::CHAT, ['model' => $model !== '' ? $model : null, 'effort' => $effort !== '' ? $effort : null], ['id' => $chatId])->execute();
            $chat['model'] = $model !== '' ? $model : null;
            $chat['effort'] = $effort !== '' ? $effort : null;
            $once = $build === 'auto' && !Approval::of($chat) ? Approval::allow($chat, $projectId) : null;
            if ($once !== null) {
                $chat = ['approval' => Approval::AUTO, 'approval_record' => $once, 'approval_run' => null] + $chat;
            }
            $db->createCommand()->insert(self::MESSAGE, [
                'chat_id' => $chatId, 'role' => 'user', 'text' => $text, 'created_at' => time(), 'approval' => Approval::of($chat) ? Approval::AUTO : null,
            ])->execute();
            $messageId = (int)$db->lastInsertID;
            foreach ($files as $file) {
                $db->createCommand()->insert(self::ATTACHMENT, [
                    'message_id' => $messageId, 'name' => $file['name'], 'size' => $file['size'], 'kind' => 'file',
                    'sha256' => $file['sha256'], 'store_key' => $file['key'], 'mime' => Workspace::mime($file['name']),
                ])->execute();
            }
            $changes = ['updated_at' => time(), 'pending' => null];
            if ($chat['title'] === self::DEFAULT_TITLE) {
                $changes['title'] = mb_substr($text, 0, 100);
            }
            $db->createCommand()->update(self::CHAT, $changes, ['id' => $chatId])->execute();
            $runId = self::createRun($chat, $messageId, $requestKey, null, $free, $on ?? null);
            // «Сжать» (ChatContext::hint): for this run only, and only in a chat that has a history.
            if (!empty($data['compact']) && !empty($data['chatId']) && !Space::isClient() && ChatContext::folds((string)$chat['engine']) && array_key_exists('compact', self::findRun($runId))) {
                $db->createCommand()->update(self::RUN, ['compact' => 1], ['id' => $runId])->execute();
            }
            // In a site being made the mode stays with the chat after the build, unless the employee has chosen to be asked.
            $once !== null && (Approval::preset($projectId) === Approval::AUTO ? Approval::keep($chatId, $once) : Approval::once($chatId, $once, $runId));
            $build !== null && $db->createCommand()->update(self::RUN, ['state' => json_encode(['brief' => $build] + $more, JSON_THROW_ON_ERROR)], ['id' => $runId])->execute();
            return [$runId, true];
        // With accounting on, READ COMMITTED: the balance check, taken after the account lock, sees the runs another
        // request committed while this one waited (REPEATABLE READ would read them from a snapshot taken before).
        }, UnitGate::enabled() ? Transaction::READ_COMMITTED : null);
        if ($created) {
            self::queue($runId);
        }
        return self::runSummary(self::findRun($runId)) + ['chatId' => (int)self::findRun($runId)['chat_id']];
    }

    /** Events after the client's cursor and the state of the latest run. */
    public static function events(int $chatId, int $after): array
    {
        self::find($chatId);
        self::reconcile($chatId);
        $events = (new Query())->from(self::EVENT)->where(['chat_id' => $chatId])->andWhere(['>', 'id', $after])
            ->select(['id', 'run_id', 'type', 'text', 'created_at'])->orderBy('id')->limit(200)->all();
        $run = self::latestRun($chatId);
        return ['events' => array_map([self::class, 'castEvent'], $events), 'run' => $run ? self::runSummary($run) : null];
    }

    /** Confirmation of the action shown in the chat; the executor gets it for this exact step. */
    public static function confirm(int $chatId, string $pendingId, bool $rest = false): array
    {
        $db = Yii::$app->db;
        ChatMove::settle(self::find($chatId));
        [$runId, $created] = $db->transaction(function () use ($chatId, $pendingId, $rest, $db) {
            self::find($chatId);
            self::lock($chatId);
            $requestKey = hash('sha256', 'confirm|' . $pendingId);
            $prior = (new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'request_key' => $requestKey])->select('id')->scalar();
            if ($prior) {
                return [(int)$prior, false];
            }
            $chat = self::find($chatId);
            self::ensureFiles($chat);
            ChatMove::ensureSettled($chat);
            Projects::ofChat($chat, Projects::EDIT, true);
            self::ensureEngine($chat, (int)$chat['owner_id']);
            $pending = json_decode($chat['pending'] ?? 'null', true);
            if (!$pending || ($pending['id'] ?? null) !== $pendingId) {
                throw new ConflictHttpException('Действие уже обработано.');
            }
            if (($refusal = RunTargets::refusal($pending, (int)$chat['ai_project_id'], (int)$chat['owner_id'])) !== null) {
                throw new ConflictHttpException($refusal);
            }
            if ((new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'status' => self::ACTIVE])->exists()) {
                throw new ConflictHttpException('В этом чате уже выполняется поручение.');
            }
            // The action keeps waiting for its confirmation.
            $of = RunWork::get()->engineOf((int)($pending['messageId'] ?? 0)) ?? $chat;
            EngineLimits::ensure((string)$of['engine'], (string)($of['model'] ?? ''));
            $messageId = (int)($pending['messageId'] ?? 0);
            $message = (new Query())->from(self::MESSAGE)->where(['chat_id' => $chatId, 'role' => 'user'])
                ->andWhere($messageId ? ['id' => $messageId] : [])->orderBy(['id' => SORT_DESC])->select('id')->scalar();
            if (!$message) {
                throw new ConflictHttpException('Поручение для этого действия не найдено.');
            }
            $db->createCommand()->update(self::CHAT, ['pending' => null, 'updated_at' => time()], ['id' => $chatId])->execute();
            if (!$rest) {
                return [self::createRun($chat, (int)$message, $requestKey, $pending), true];
            }
            // «…и дальше не спрашивать»: the rest of this very build is confirmed for the person, the chat goes on asking after it.
            if (!Approval::enabled() || ($pending['target']['kind'] ?? '') !== 'site' || !RunWork::get()->steps((int)$message, (int)$chat['ai_project_id'])) {
                throw new ConflictHttpException('Не спрашивать дальше можно только во время сборки сайта. Подтвердите это действие отдельно.');
            }
            $record = (string)$pending['target']['record'];
            $id = self::createRun(['approval' => Approval::AUTO, 'approval_record' => $record, 'approval_run' => null] + $chat, (int)$message, $requestKey, $pending);
            Approval::once($chatId, $record, $id);
            return [$id, true];
        });
        if ($created) {
            self::queue($runId);
        }
        return self::runSummary(self::findRun($runId));
    }

    public static function reject(int $chatId, string $pendingId): void
    {
        Yii::$app->db->transaction(function () use ($chatId, $pendingId) {
            self::find($chatId);
            self::lock($chatId);
            $chat = self::find($chatId);
            $pending = json_decode($chat['pending'] ?? 'null', true);
            if (!$pending || ($pending['id'] ?? null) !== $pendingId) {
                throw new ConflictHttpException('Действие уже обработано.');
            }
            self::assistant($chatId, 'Действие отклонено, изменений не было.', null, Approval::of($chat) ? Approval::AUTO : null);
        });
    }

    /** Cooperative stop: a queued run is cancelled at once, a running one stops before its next step. */
    public static function cancel(int $chatId, int $runId): array
    {
        Yii::$app->db->transaction(function () use ($chatId, $runId) {
            self::find($chatId);
            self::lock($chatId);
            $run = (new Query())->from(self::RUN)->where(['id' => $runId, 'chat_id' => $chatId])->one();
            if (!$run) {
                // A run of another chat is not reported, even its status.
                throw new NotFoundHttpException();
            }
            if (!in_array($run['status'], self::ACTIVE, true)) {
                return;
            }
            Yii::$app->db->createCommand()->update(self::RUN, ['cancel_requested_at' => time(), 'updated_at' => time()], ['id' => $runId])->execute();
            self::event($run, 'cancel', 'Запрошена остановка.');
            $job = $run['job_run_id'] ? CmsJobRun::findOne((int)$run['job_run_id']) : null;
            if ($run['status'] === 'queued') {
                if ($job) {
                    Yii::$app->jobs->cancel($job, Yii::$app->user->id);
                }
                self::finish($run, 'canceled', 'Поручение остановлено.', null);
            }
        });
        return self::runSummary(self::findRun($runId));
    }

    /**
     * A message added to the working run (like a queued message sent at once in the desktop app).
     * The executor receives it with its next event; one not read before the run ends starts a new run. $ours — written by the service (a line of the brief): only such
     * ones reach a build the studio pays for (RunBridge::notes).
     */
    public static function steer(int $chatId, int $runId, string $text, bool $ours = false): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 1800) {
            throw new BadRequestHttpException('Введите сообщение до 1800 символов.');
        }
        return Yii::$app->db->transaction(function () use ($chatId, $runId, $text, $ours) {
            self::find($chatId);
            self::lock($chatId);
            $run = (new Query())->from(self::RUN)->where(['id' => $runId, 'chat_id' => $chatId])->one();
            if ($run && Reverts::is($run) && in_array($run['status'], self::ACTIVE, true)) {
                throw new ConflictHttpException('Сейчас на сайт возвращается прежнее. Отправьте сообщение, когда это закончится.');
            }
            if (!$run || !in_array($run['status'], self::ACTIVE, true) || $run['cancel_requested_at']) {
                throw new ConflictHttpException('Поручение уже завершилось. Отправьте сообщение обычным способом.');
            }
            Projects::ofChat(self::find($chatId));
            $db = Yii::$app->db;
            $db->createCommand()->insert(self::MESSAGE, [
                'chat_id' => $chatId, 'role' => 'user', 'text' => $text, 'created_at' => time(), 'approval' => $run['approval'] ?? null,
            ])->execute();
            $id = (int)$db->lastInsertID;
            $db->createCommand()->update(self::CHAT, ['updated_at' => time()], ['id' => $chatId])->execute();
            $waits = !$ours && RunWork::get()->whole($run);
            self::event($run, 'steer', $waits ? 'Отвечу на ваше сообщение после сборки сайта' : 'Учитываю ваше сообщение', $ours ? ['brief' => $id] : null);
            return self::runSummary(self::findRun($runId));
        });
    }

    /** User messages of the chat added during the run and not yet given to the executor. */
    public static function undelivered(array $run): array
    {
        $state = json_decode($run['state'], true) ?: [];
        // Lines of the brief given to a build (RunBridge::notes) are not given again to the run of its button.
        $given = array_merge([], ...array_map(static fn($json) => (array)(json_decode((string)$json, true)['given'] ?? []), (new Query())->from(self::RUN)->where(['message_id' => $run['message_id']])->select('state')->column()));
        $after = max((int)$run['message_id'], (int)($state['delivered'] ?? 0));
        return (new Query())->from(self::MESSAGE)->where(['chat_id' => $run['chat_id'], 'role' => 'user'])
            ->andWhere(['>', 'id', $after])->andFilterWhere(['not in', 'id', $given])->select(['id', 'text'])->orderBy('id')->all();
    }

    /** A follow-up run for messages the finished run never read; the caller holds the chat lock. */
    public static function followUp(array $run): void
    {
        $left = self::undelivered($run);
        if (!$left) {
            return;
        }
        $last = end($left);
        $chat = (new Query())->from(self::CHAT)->where(['id' => $run['chat_id']])->one();
        if (Space::of($chat) !== null && !Clients::worksOn((string)$chat['engine'])) {
            // Said, not thrown: this is the transaction that saves the answer of the finished run.
            self::assistant((int)$chat['id'], 'На ваше последнее сообщение ответить не могу. ' . ClientModels::GONE, null);
            return;
        }
        $free = RunWork::get()->talk((int)$chat['ai_project_id'], Space::of($chat));
        if (($run['free'] ?? null) !== null && $free === null && ($refusal = UnitGate::refusal((int)$chat['site_id'], $chat, (string)$chat['engine'], (string)($chat['model'] ?? ''))['text']) !== null) {
            // Written during a build the studio pays for: the next run is his own, and he has nothing to pay with. An ordinary follow-up is never refused.
            self::assistant((int)$chat['id'], 'Сайт собран, а на ваше сообщение ответить не могу: ' . $refusal, null);
            return;
        }
        $runId = self::createRun($chat, (int)$last['id'], hash('sha256', 'followup|' . $last['id']), null, $free);
        self::queue($runId);
    }

    /**
     * Token usage of the employee and, for administrators, of the whole installation (the SkeekS AI
     * account of this site) for the current month; the open chat over all time.
     */
    public static function usage(?int $chatId): array
    {
        $scope = self::scope();
        $since = (int)strtotime(date('Y-m-01 00:00:00'));
        $sum = ['runs' => 'COUNT(*)', 'input' => 'SUM(r.tokens_input)', 'cached' => 'SUM(r.tokens_cached)',
            'output' => 'SUM(r.tokens_output)', 'cost' => 'SUM(r.cost_usd)', 'unpriced' => 'SUM(r.cost_usd IS NULL)',
            // Units (RunUnits): of closed runs; unitsUnknown — closed runs without units (no rate for the model, or
            // closed before units were counted and not recalculated yet).
            'units' => 'SUM(r.units)', 'unitsUnknown' => "SUM(r.units IS NULL AND r.status NOT IN ('queued', 'running'))",
            'seconds' => 'SUM(GREATEST(0, COALESCE(r.finished_at, r.updated_at) - r.created_at))'];
        // With accounting on, tokens, models and the price reach only those who may see them (showTokens): the rest get
        // runs, time and units; unitsEstimated — runs counted by time.
        $units = UnitGate::enabled();
        $tokens = self::showTokens();
        if ($units) {
            $sum['unitsEstimated'] = "SUM(r.units_basis = 'time')";
        }
        if (Space::isClient()) {
            // What the studio has paid for is not his expense.
            $sum = ['units' => 'SUM(IF(r.free IS NULL, r.units, 0))'] + $sum;
        }
        $order = $units ? ['units' => SORT_DESC] : ['input' => SORT_DESC];
        $base = static fn() => (new Query())->from(['r' => self::RUN])->innerJoin(['c' => self::CHAT], 'c.id = r.chat_id')
            ->where(['c.site_id' => $scope['site_id'], 'c.space_deal_id' => $scope['space_deal_id'], 'r.kind' => null]);
        $cast = static function (array $rows) use ($units, $tokens): array {
            foreach ($rows as &$row) {
                foreach (['runs', 'input', 'cached', 'output', 'unpriced', 'seconds', 'units', 'unitsUnknown', 'unitsEstimated'] as $k) {
                    if (array_key_exists($k, $row)) {
                        $row[$k] = (int)($row[$k] ?? 0);
                    }
                }
                $row['cost'] = $row['cost'] === null ? null : round((float)$row['cost'], 4);
                if (!$tokens) {
                    unset($row['input'], $row['cached'], $row['output'], $row['cost'], $row['unpriced'], $row['model']);
                }
            }
            return $rows;
        };
        $result = ['month' => date('m.Y'), 'chat' => null];
        $project = null;
        if ($chatId) {
            $project = (int)self::find($chatId)['ai_project_id'];
            $result['chat'] = $cast([$base()->andWhere(['r.chat_id' => $chatId])->select($sum)->one()])[0];
        }
        $mine = $base()->andWhere(['r.created_by' => $scope['owner_id']])->andWhere(['>=', 'r.created_at', $since]);
        $result['mine'] = $cast([(clone $mine)->select($sum)->one()])[0];
        // Titles come before the cast: it drops the model's code for those who may not see tokens.
        $byModel = (clone $mine)->select(['model' => "COALESCE(r.model, '')"] + $sum)->groupBy('r.model')->orderBy($units ? $order : ['output' => SORT_DESC])->all();
        foreach ($byModel as &$row) {
            $row['title'] = $row['model'] !== '' ? ModelCatalog::title($row['model']) : 'Модель не указана';
        }
        unset($row);
        if (!Space::isClient()) {
            $result['mineByModel'] = $cast($byModel);
        }
        $result['mineByChat'] = $cast((clone $mine)->select(['chat' => 'c.id', 'title' => 'c.title'] + $sum)->groupBy('c.id')->orderBy($order)->limit(10)->all());
        // By projects of SkeekS AI; chats without a project (hidden ones) together, under the empty name.
        $byProject = (clone $mine)->leftJoin(['p' => Projects::TABLE], 'p.id = c.ai_project_id')
            ->select(['project' => "IF(p.kind = 'project', p.id, 0)"] + $sum)->groupBy([new \yii\db\Expression("IF(p.kind = 'project', p.id, 0)")])->orderBy($order)->all();
        $names = Projects::labels(array_column($byProject, 'project'));
        foreach ($byProject as &$row) {
            $row['project'] = (string)($names[(int)$row['project']] ?? '');
        }
        unset($row);
        $result['mineByProject'] = $cast($byProject);
        // Limits of the employee and of the project with their use (UsageLimits); an administrator also sees every
        // employee's use against the employee limits.
        $result['limits'] = UsageLimits::state($scope['site_id'], $scope['owner_id']);
        $result['storage'] = Space::isClient() ? ClientStorage::state(Space::current()) : null;
        // The unit account of the project (UnitGate::summary): balance, granted and spent in the current term, its end;
        // null with accounting off or without a service.
        $account = UnitGate::enabled() ? UnitGate::accountFor($scope['site_id'], null, $project) : null;
        $result['units'] = $account === null ? null : UnitGate::summary($account);
        if ($units) {
            // The window shows units instead of tokens; tokens (and the price) only next to them for those who may see them.
            $result['unitsEnabled'] = true;
            $result['tokens'] = $tokens;
        }
        if (Projects::isAdmin()) {
            $userLimits = UsageLimits::config()['user'] ?? [];
            if ($userLimits) {
                $names = (new Query())->from('{{%cms_user}}')->select(["COALESCE(NULLIF(TRIM(CONCAT_WS(' ', last_name, first_name)), ''), username)", 'id'])
                    ->indexBy('id')->column();
                $result['limitsByUser'] = [];
                foreach (UsageLimits::byUser($scope['site_id']) as $user => $used) {
                    $row = ['user' => $names[$user] ?? (string)$user, 'items' => []];
                    foreach ($userLimits as $key => $limit) {
                        $row['items'][] = ['key' => $key, 'used' => (int)($used[$key] ?? 0), 'limit' => $limit, 'spent' => (int)($used[$key] ?? 0) >= $limit];
                    }
                    $result['limitsByUser'][] = $row;
                }
            }
            $all = $base()->andWhere(['>=', 'r.created_at', $since]);
            $result['account'] = $cast([(clone $all)->select($sum)->one()])[0];
            $result['accountByUser'] = $cast((clone $all)->leftJoin(['u' => '{{%cms_user}}'], 'u.id = r.created_by')
                ->select(['user' => "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.last_name, u.first_name)), ''), u.username, r.created_by)"] + $sum)
                ->groupBy('r.created_by')->orderBy($order)->all());
        }
        return $result;
    }

    /** To «Закреплённые» of the list and back. */
    public static function pin(int $chatId, bool $pinned): void
    {
        self::find($chatId);
        Yii::$app->db->createCommand()->update(self::CHAT, ['is_pinned' => (int)$pinned], ['id' => $chatId])->execute();
    }

    public static function rename(int $chatId, string $title): void
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new BadRequestHttpException('Название — от 1 до 120 символов.');
        }
        self::find($chatId);
        Yii::$app->db->createCommand()->update(self::CHAT, ['title' => $title], ['id' => $chatId])->execute();
    }

    /**
     * Permanent removal (owner decision 24.11.2026): messages, attachments, runs, events
     * and engine bindings go with the chat through foreign keys. A working run is stopped first.
     *
     * Working folders (step З1в-7): the chat's draft, its engine folder and its archive leave the executor after the
     * records (kept there deletedChatDays, then removed by the executor); an unreachable executor does not keep the chat
     * — the daily reconciliation removes such drafts. Attachments nobody else refers to go with the draft; an older executor
     * leaves them to the store's cleanup: their keys are no longer listed once the rows are gone.
     */
    public static function delete(int $chatId): void
    {
        self::find($chatId);
        self::erase($chatId);
    }

    /** @internal delete() without a look at whose the chat is: the caller has checked it (ClientLeft). */
    public static function erase(int $chatId): void
    {
        $chat = Yii::$app->db->transaction(static function () use ($chatId) {
            self::lock($chatId);
            $chat = (new Query())->from(self::CHAT)->where(['id' => $chatId])->one() ?: throw new NotFoundHttpException('Чат не найден.');
            self::reconcile($chatId);
            if ((new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'status' => self::ACTIVE])->exists()) {
                throw new ConflictHttpException('В чате выполняется поручение. Остановите его и удалите чат.');
            }
            $chat['delivered'] = (new Query())->from(self::RUN)->where(['chat_id' => $chatId])->andWhere(['>', 'deliveries', 0])->exists();
            // Attachments only this chat refers to go with it, not with a cleaning some nights later: the place of the service is free at once.
            $project = (int)$chat['ai_project_id'];
            $own = array_unique(array_merge(ChatMove::objects($chatId, $project), RunActions::chatObjects($chatId, $project)));
            self::remove($chatId);
            $chat['objects'] = $own ? array_values(array_diff($own, StorageSync::liveObjects($project))) : [];
            return $chat;
        });
        if ($chat['delivered'] || $chat['objects']) {
            Workspace::forgetChat((int)$chat['ai_project_id'], (int)$chat['id'], $chat['objects']);
        }
    }

    /** The records of a chat go (no rights check: the caller checked them, or it is the reconciliation of a deleted site). */
    public static function remove(int $chatId): void
    {
        foreach ((new Query())->from(self::RUN)->where(['chat_id' => $chatId])->andWhere(['not', ['credential' => null]])
            ->select('credential')->column() as $cipher) {
            $token = RunCredentials::decrypt($cipher);
            if ($token !== null) {
                RunCredentials::revoke($token);
            }
        }
        Yii::$app->db->createCommand()->delete(self::CHAT, ['id' => $chatId])->execute();
    }

    /** A chat «without files» (its draft went with a trashed project) keeps its history but takes no new runs. */
    private static function ensureFiles(array $chat): void
    {
        if (($chat['workspace_state'] ?? null) === 'removed') {
            throw new ConflictHttpException(Workspace::removedText($chat));
        }
    }

    /**
     * A file removed by its retention term (a screenshot after screenshotDays): the daily reconciliation dropped its
     * key (StorageSync), the executor's store cleanup then removed the bytes; the row stays for the chat's history.
     */
    public static function expired(array $f): bool
    {
        return ($f['store_key'] ?? null) === null && !empty($f['expires_at']) && (int)$f['expires_at'] <= time();
    }

    /** An attachment of the employee's own chat from the executor's store: ['name', 'mime', 'inline', 'content']; with $sink the bytes go to that local file. */
    public static function file(int $chatId, int $fileId, ?string $sink = null): array
    {
        $chat = self::find($chatId);
        Projects::ofChat($chat);
        $file = (new Query())->from(['a' => self::ATTACHMENT])->innerJoin(['m' => self::MESSAGE], 'm.id = a.message_id')
            ->where(['m.chat_id' => $chatId, 'a.id' => $fileId])->select(['a.name', 'a.store_key', 'a.mime', 'a.kind', 'a.expires_at'])->one();
        if (!$file) {
            throw new NotFoundHttpException();
        }
        if (self::expired($file)) {
            throw new \yii\web\HttpException(410, ($file['kind'] === 'screenshot' ? 'Снимок' : 'Файл') . ' удалён по сроку хранения.');
        }
        if ($file['store_key'] === null) {
            throw new NotFoundHttpException('Файл недоступен.');
        }
        try {
            $content = Workspace::stored((int)$chat['ai_project_id'], (string)$file['store_key'], $sink);
        } catch (NotFoundHttpException $e) {
            // The chat's project is in the trash (or removed by its term): its attachments went with it.
            throw ($chat['workspace_state'] ?? null) === 'removed' ? new \yii\web\HttpException(410, 'Файл удалён вместе с файлами проекта.') : $e;
        }
        $mime = $file['mime'] ?: Workspace::mime((string)$file['name']);
        return ['name' => $file['name'], 'mime' => $mime, 'inline' => Workspace::inline($mime), 'content' => $content];
    }

    /**
     * Fill of the chat's engine context after its last run, like the context panel of a desktop agent:
     * size of the last model call against the model window; the service's own parts estimated from
     * characters (~3 per token), the rest is the engine's own prompt and the session history.
     */
    private static function contextOf(int $chatId, string $engine, bool $showTokens = true): ?array
    {
        $run = (new Query())->from(self::RUN)->where(['chat_id' => $chatId])->andWhere(['not', ['context' => null]])
            ->orderBy(['id' => SORT_DESC])->select(['context', 'model'])->one();
        if (!$run) {
            return null;
        }
        $context = json_decode($run['context'], true) ?: [];
        $used = (int)($context['lastInput'] ?? 0);
        $parts = [];
        $known = 0;
        $titles = ['rules' => 'Правила SkeekS и сайта', 'catalog' => 'Каталог операций', 'skills' => 'Навыки',
            'attachments' => 'Вложения', 'conversation' => 'Сообщения чата', 'tools' => 'Результаты операций'];
        foreach ($titles as $key => $title) {
            $tokens = (int)round(($context['parts'][$key] ?? 0) / 3);
            if ($tokens > 0) {
                $parts[] = ['key' => $key, 'title' => $title, 'tokens' => $tokens, 'estimate' => true];
                $known += $tokens;
            }
        }
        $parts[] = ['key' => 'engine', 'title' => 'Служебная часть движка и история сессии', 'tokens' => max(0, $used - $known), 'estimate' => true];
        $model = (string)($run['model'] ?? '');
        ['window' => $window, 'source' => $windowSource, 'note' => $windowNote, 'compactAt' => $compactAt] = ChatContext::window($context, $engine, $model);
        $hint = ChatContext::hint($used, $engine);
        if (!$showTokens) {
            // Without tokens (accounting on, not an administrator): how full the context is and of what, in shares only.
            return ['hidden' => true, 'known' => $used > 0, 'percent' => $window && $used ? min(100, (int)round($used * 100 / $window)) : null,
                'compacting' => $window && $used >= $compactAt, 'hint' => $hint,
                'parts' => array_map(static fn(array $p) => ['key' => $p['key'], 'title' => $p['title'],
                    'share' => $used > 0 ? round(min($p['tokens'], $used) * 100 / $used, 1) : null], $used > 0 ? $parts : array_slice($parts, 0, -1))];
        }
        return ['used' => $used, 'cached' => (int)($context['lastCached'] ?? 0), 'window' => $window, 'windowSource' => $windowSource,
            'windowNote' => $windowNote, 'compactAt' => $compactAt, 'hint' => $hint, 'model' => $model !== '' ? ModelCatalog::title($model) : null,
            'parts' => $parts];
    }

    /** Reasoning levels of each engine's default model, for the composer. */
    private static function engineEfforts(array $engines): array
    {
        $result = [];
        foreach ($engines as $engine) {
            $result[$engine] = ModelCatalog::efforts($engine, '');
        }
        return $result;
    }

    /** Link to the record an action created or changed, in this installation's administration. */
    public static function recordLink(string $tool, int $id): ?array
    {
        $routes = [
            'cms_ai_task_' => ['/cms/admin-cms-task/view', 'Открыть задачу №'],
            'cms_task_' => ['/cms/admin-cms-task/view', 'Открыть задачу №'],
            'cms_company_' => ['/cms/admin-cms-company/view', 'Открыть компанию №'],
            'cms_deal_' => ['/cms/admin-cms-deal/view', 'Открыть услугу №'],
            'cms_tree_' => ['/cms/admin-tree/update', 'Открыть раздел №'],
            'page_css_' => ['/cms/admin-tree/update', 'Открыть раздел №'],
        ];
        if ($id <= 0) {
            return null;
        }
        foreach ($routes as $prefix => [$route, $label]) {
            if (str_starts_with($tool, $prefix)) {
                $url = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams([$route, 'pk' => $id])->url;
                return ['url' => \yii\helpers\Url::to($url, true), 'label' => $label . $id];
            }
        }
        return null;
    }

    // Internal state of runs, shared with the executor bridge.

    public static function find(int $chatId): array
    {
        $chat = (new Query())->from(self::CHAT)->where(self::scope() + ['id' => $chatId])->one();
        if (!$chat) {
            throw new NotFoundHttpException('Чат не найден.');
        }
        return $chat;
    }

    /** The chat to another project, or out of projects (null): ChatMove. */
    public static function move(int $chatId, ?int $projectId): array
    {
        self::scope();
        return ChatMove::start($chatId, $projectId);
    }

    /** The run of the chat that is queued or going: [id, status, created_at], null — none; the caller has checked the chat. */
    public static function activeRun(int $chatId): ?array
    {
        return (new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'status' => self::ACTIVE])->select(['id', 'chat_id', 'kind', 'status', 'state', 'cancel_requested_at', 'created_at'])->orderBy(['id' => SORT_DESC])->one() ?: null;
    }

    /** A run of the chat is queued or going. */
    public static function working(int $chatId): bool
    {
        return (new Query())->from(self::RUN)->where(['chat_id' => $chatId, 'status' => self::ACTIVE])->exists();
    }

    /**
     * A chat keeps its engine profile; a run on it needs the profile's permission now. Without it
     * the chat stays readable (ai-engine.md: no silent switch to another engine).
     */
    private static function ensureEngine(array $chat, int $userId): void
    {
        if (!in_array((string)$chat['engine'], self::engines($userId), true)) {
            throw Space::isClient() ? new ConflictHttpException(ClientModels::GONE) : new ForbiddenHttpException('Движок этого чата недоступен для вашей учётной записи.');
        }
    }

    /** «Подтверждать за меня» works with the site only: closed, the order is not taken and nothing of it is written. */
    private static function ensureApproved(array $chat): void
    {
        if (Approval::of($chat) && ($refusal = Approval::closed($chat)) !== null) {
            throw new ConflictHttpException($refusal);
        }
    }

    public static function findRun(int $runId): array
    {
        $run = (new Query())->from(self::RUN)->where(['id' => $runId])->one();
        if (!$run) {
            throw new NotFoundHttpException();
        }
        return $run;
    }

    public static function lock(int $chatId): void
    {
        Yii::$app->db->createCommand('SELECT id FROM {{%cms_ai_chat}} WHERE id=:id FOR UPDATE', [':id' => $chatId])->queryScalar();
    }

    public static function event(array $run, string $type, string $text, ?array $data = null): int
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert(self::EVENT, [
            'run_id' => $run['id'], 'chat_id' => $run['chat_id'], 'type' => $type, 'text' => mb_substr($text, 0, 1000),
            'data' => $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => time(),
        ])->execute();
        return (int)$db->lastInsertID;
    }

    /**
     * Final state of a run with its answer in the chat; the caller holds the chat lock.
     * $attachments — files and screenshots in the executor's store (RunBridge checked their keys); $proposal — the
     * agent's proposal to transfer, $memory — for the project's memory. Bytes are never kept in the database (step З1в-7). A client reads no technical reason of a
     * failure: it stays in the progress of the run, which he gets through ClientText as well.
     */
    public static function finish(array $run, string $status, string $text, ?array $pending, array $attachments = [], ?array $proposal = null, ?array $memory = null): int
    {
        if (Reverts::is($run)) {
            Reverts::finish($run, $status, $text);
            return 0;
        }
        $shown = Space::of($run) !== null && $status === 'failed' ? ClientText::plain($text, ClientText::FAILED) : $text;
        if ($shown !== $text) {
            self::event($run, 'step', $text);
        }
        $messageId = self::assistant((int)$run['chat_id'], $shown, $pending, $run['approval'] ?? null);
        foreach ($attachments as $file) {
            Yii::$app->db->createCommand()->insert(self::ATTACHMENT, [
                'message_id' => $messageId, 'name' => $file['name'], 'size' => $file['size'], 'kind' => $file['kind'],
                'sha256' => $file['sha256'], 'store_key' => $file['key'], 'mime' => Workspace::mime($file['name']), 'expires_at' => $file['expires'] ?? null,
            ])->execute();
        }
        if ($proposal !== null) {
            Yii::$app->db->createCommand()->update(self::CHAT, ['transfer_proposal' => json_encode($proposal + ['messageId' => $messageId, 'run' => (int)$run['id'],
                'id' => bin2hex(random_bytes(8))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], ['id' => $run['chat_id']])->execute();
        }
        $memory !== null && MemoryProposal::keep((int)$run['chat_id'], ['id' => bin2hex(random_bytes(8)), 'messageId' => $messageId, 'run' => (int)$run['id']] + $memory);
        $token = RunCredentials::decrypt($run['credential'] ?? null);
        if ($token !== null) {
            RunCredentials::revoke($token);
        }
        RunTargets::withdraw((int)$run['id']);
        Approval::over($run);
        Yii::$app->db->createCommand()->update(self::RUN, [
            'status' => $status, 'credential' => null, 'updated_at' => time(), 'finished_at' => time(),
        ], ['id' => $run['id']])->execute();
        // Units of the run by the usage saved with it (RunUnits; an unsaved answer costs nothing), then the debit of the
        // run's account in this same transaction (UnitGate::debit, `run:<run>` — a run is debited once; locks: the chat
        // held by the caller, then the account).
        $units = RunUnits::settle((int)$run['id'], $text === RunBridge::ANSWER_UNSAVED);
        UnitGate::debit(RunWork::get()->settle(self::findRun((int)$run['id']), $attachments || $proposal !== null, $pending), $units);
        self::event($run, $status === 'succeeded' && $pending ? 'waiting' : $status,
            $pending ? 'Ждёт подтверждения.' : ['succeeded' => 'Готово.', 'failed' => 'Ошибка.', 'canceled' => 'Остановлено.'][$status] ?? $status);
        return $messageId;
    }

    /**
     * A job that ended without the executor's answer (crash, timeout, cancellation in cms-job)
     * leaves the run active; settle it from the job state so the chat never stays busy.
     */
    public static function reconcile(int $chatId): void
    {
        $rows = (new Query())->from(['r' => self::RUN])->leftJoin(['j' => '{{%cms_job_run}}'], 'j.id = r.job_run_id')
            ->where(['r.chat_id' => $chatId, 'r.status' => self::ACTIVE])
            ->select(['r.*', 'job_status' => 'j.status', 'job_error' => 'j.error_message'])->all();
        foreach ($rows as $row) {
            $final = in_array($row['job_status'], ['succeeded', 'succeeded_with_warnings', 'failed', 'cancelled', 'timed_out'], true);
            $orphan = $row['job_run_id'] === null && (int)$row['created_at'] < time() - 120;
            if (!$final && !$orphan) {
                continue;
            }
            Yii::$app->db->transaction(function () use ($row, $chatId) {
                self::lock($chatId);
                $run = self::findRun((int)$row['id']);
                if (!in_array($run['status'], self::ACTIVE, true)) {
                    return;
                }
                $canceled = $row['job_status'] === 'cancelled' || $run['cancel_requested_at'];
                $reason = $row['job_error'] ? ' ' . mb_substr((string)$row['job_error'], 0, 300) : '';
                self::finish($run, $canceled ? 'canceled' : 'failed',
                    $canceled ? 'Поручение остановлено.' : 'Не удалось выполнить поручение.' . $reason, null);
            });
        }
    }

    /**
     * @internal of this package: a chat of the signed-in employee begun by the program, without a run (for an Extension). Inside a transaction of the caller.
     *
     * @param array<int,array{0:string,1:string}> $messages [role, text], the first one first
     */
    public static function begin(int $project, string $engine, string $title, array $messages): int
    {
        $scope = self::scope();
        Projects::require($project, Projects::EDIT, true);
        if (!in_array($engine, self::engines($scope['owner_id']), true)) {
            throw new ForbiddenHttpException('Движок недоступен для этой учётной записи.');
        }
        $db = Yii::$app->db;
        $db->createCommand()->insert(self::CHAT, $scope + ['ai_project_id' => $project, 'engine' => $engine, 'title' => $title, 'updated_at' => time(),
            'approval' => ($record = Approval::start($project)) !== null ? Approval::AUTO : null, 'approval_record' => $record])->execute();
        $chat = (int)$db->lastInsertID;
        foreach ($messages as [$role, $text]) {
            $db->createCommand()->insert(self::MESSAGE, ['chat_id' => $chat, 'role' => $role, 'text' => $text, 'created_at' => time()])->execute();
        }
        return $chat;
    }

    private static function createRun(array $chat, int $messageId, string $requestKey, ?array $confirmation, ?string $free = null, ?array $on = null): int
    {
        $db = Yii::$app->db;
        $userId = (int)Yii::$app->user->id;
        // The run keeps the mode of its chat; «Подтверждать за меня» never gets a key of the CRM (Approval).
        $auto = Approval::of($chat);
        if ($auto && $confirmation !== null && ($confirmation['target']['kind'] ?? '') !== 'site') {
            throw new ConflictHttpException('В режиме «Подтверждать за меня» CRM закрыта. Включите «Спрашивать разрешение» и подтвердите действие ещё раз.');
        }
        $space = Space::of($chat);
        if ($space !== null && $confirmation !== null && ($confirmation['target']['kind'] ?? '') !== 'site') {
            throw new ConflictHttpException('Это действие выполнить нельзя.');
        }
        if ($confirmation !== null && ($confirmation['target']['kind'] ?? '') !== 'site' && Extension::any('closesCrm', (int)$chat['ai_project_id'])) {
            throw new ConflictHttpException('В проекте по брифу клиента помощник работает только с сайтом. Для CRM начните чат вне этого проекта.');
        }
        $mode = ['space_deal_id' => $space, 'approval' => $auto ? Approval::AUTO : null];
        $work = RunWork::get();
        // The time limit of the project's runs (60 minutes by default, up to 120) counts from the delivery to the executor.
        $limit = max(ProjectRulesStore::runMinutes((int)$chat['ai_project_id']) * 60, $work->seconds($chat, $auto, $free !== null && $work->whole(['free' => $free])));
        // The run spends from the chat's account (a confirmation and a follow-up included: never refused, always debited).
        $free ??= $work->inherited($messageId, $confirmation);
        if ($confirmation !== null && ($former = $work->engineOf($messageId)) !== null) {
            // A step of a special work goes on where it was begun.
            $on = $former;
        }
        $on ??= ['engine' => $chat['engine'], 'model' => $chat['model'] ?? null, 'effort' => $chat['effort'] ?? null];
        if ($space !== null && !Clients::worksOn((string)$on['engine'])) {
            // The last word, whatever has led here: the chat, a confirmed step or the engine of a special work.
            Yii::error('SkeekS AI: a run of a client was going to ' . $on['engine'] . ', which is not in cmsAi.client.engines.', self::class);
            throw new ConflictHttpException(ClientModels::GONE);
        }
        // The run stays with the server it was made on; one that has no such connection could only refuse it.
        $server = Servers::ofProject((int)$chat['ai_project_id']);
        Servers::ensure((int)$chat['ai_project_id'], (string)$on['engine'], (string)($on['model'] ?? ''));
        $account = !UnitGate::enabled() ? null : ($free !== null ? $work->account() : UnitGate::accountFor((int)$chat['site_id'], $chat));
        $db->createCommand()->insert(self::RUN, ($account !== null ? ['account_id' => $account] : []) + ($free !== null ? ['free' => $free] : []) + [
            'chat_id' => $chat['id'], 'message_id' => $messageId, 'request_key' => $requestKey,
            'confirmation' => $confirmation === null ? null : json_encode($confirmation, JSON_THROW_ON_ERROR),
            'engine' => $on['engine'], 'model' => ($on['model'] ?? '') !== '' ? $on['model'] : null, 'effort' => ($on['effort'] ?? '') !== '' ? $on['effort'] : null, 'status' => 'queued', 'state' => '{}',
            'time_limit' => $limit, 'credential' => RunCredentials::allowed($mode + ['ai_project_id' => $chat['ai_project_id']]) ? RunCredentials::encrypt(RunCredentials::issue($userId, $limit + 3600)) : null,
            'created_by' => $userId, 'created_at' => time(), 'updated_at' => time(),
        ] + $mode + ($server !== Servers::MAIN ? ['server' => $server] : []))->execute();
        $runId = (int)$db->lastInsertID;
        if ($free === null && empty($chat['account_id']) && ($own = UnitGate::remembered($account, (int)$chat['ai_project_id'])) !== null) {
            $db->createCommand()->update(self::CHAT, ['account_id' => $own], ['id' => $chat['id']])->execute();
        }
        self::event(self::findRun($runId), 'queued', $confirmation ? 'Выполняю подтверждённое действие.' : 'Поручение принято.');
        return $runId;
    }

    /** @internal of this package: the job of a run just made, after its transaction. */
    public static function queue(int $runId): void
    {
        $run = self::findRun($runId);
        try {
            $job = Yii::$app->jobs->push(self::JOB_TYPE, ['run' => $runId], [
                'siteId' => self::scope()['site_id'], 'createdBy' => (int)$run['created_by'], 'triggerRef' => (string)$run['chat_id'],
            ]);
        } catch (\Throwable $e) {
            Yii::error($e, __METHOD__);
            Yii::$app->db->transaction(function () use ($run) {
                self::lock((int)$run['chat_id']);
                self::finish(self::findRun((int)$run['id']), 'failed', 'Не удалось поставить поручение в очередь.', null);
            });
            return;
        }
        Yii::$app->db->createCommand()->update(self::RUN, ['job_run_id' => $job->id], ['id' => $runId])->execute();
    }

    /** $approval — the mode of the run that answers: only such answers reach the sessions of «Подтверждать за меня». */
    private static function assistant(int $chatId, string $text, ?array $pending, ?string $approval = null): int
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert(self::MESSAGE, ['chat_id' => $chatId, 'role' => 'assistant', 'text' => $text, 'created_at' => time(), 'approval' => $approval])->execute();
        $id = (int)$db->lastInsertID;
        $db->createCommand()->update(self::CHAT, [
            'updated_at' => time(), 'pending' => $pending ? json_encode($pending, JSON_THROW_ON_ERROR) : null,
        ], ['id' => $chatId])->execute();
        return $id;
    }

    private static function latestRun(int $chatId): ?array
    {
        return (new Query())->from(self::RUN)->where(['chat_id' => $chatId])->orderBy(['id' => SORT_DESC])->one() ?: null;
    }

    private static function runEvents(int $runId): array
    {
        return array_map([self::class, 'castEvent'], (new Query())->from(self::EVENT)->where(['run_id' => $runId])
            ->select(['id', 'run_id', 'type', 'text', 'created_at'])->orderBy('id')->all());
    }

    private static function castEvent(array $event): array
    {
        return ['id' => (int)$event['id'], 'run' => (int)$event['run_id'], 'type' => $event['type'],
            'text' => self::stepText((string)$event['text']), 'at' => (int)$event['created_at']];
    }

    /**
     * A step of the run for the window. The executor ends the line of a ready picture with «; токены генератора: …»
     * (skeeks-ai-runner, image_generate): like the other tokens, only for those who may see them (showTokens).
     */
    private static function stepText(string $text): string
    {
        if (Space::isClient()) {
            $text = ClientText::plain((string)preg_replace('/; токены генератора: [^;]*\z/u', '', $text), ClientText::STEP);
        }
        return self::showTokens() ? $text : (string)preg_replace('/; токены генератора: [^;]*\z/u', '', $text);
    }

    private static function runSummary(array $run): array
    {
        return ['id' => (int)$run['id'], 'status' => $run['status'], 'cancelRequested' => (bool)$run['cancel_requested_at']] + (Reverts::is($run) ? ['kind' => Reverts::KIND, 'message' => (int)$run['message_id']] : []);
    }

    /**
     * Who sees tokens, the model and the price of runs (platform-plan crm/ai-units.md 6.1, owner 21.12.2026): with
     * accounting off — everybody, as before; on — only an administrator (PERMISSION_ROLE_ADMIN_ACCESS). The rest see units.
     * The service decides: the fields never reach the window of those who may not see them. A client never does.
     */
    public static function showTokens(): bool
    {
        return !Space::isClient() && (!UnitGate::enabled() || Projects::isAdmin());
    }

    /**
     * The unit account for the window (UnitGate::state) with the warning line (UnitNotice) while orders are accepted and,
     * for an administrator, the link to the service card where units are granted. Null with accounting off.
     */
    private static function unitsState(int $siteId, ?array $chat, string $engine, string $model, ?int $project = null): ?array
    {
        if (Space::current() === Space::PERSONAL) {
            // No service yet: the first message makes it with its free units, or the reason why it will not.
            $refusal = Gifts::refusal((int)Yii::$app->user->id);
            return ['connected' => false, 'balance' => null, 'granted' => null, 'spent' => null, 'termEnd' => null, 'termEndText' => null, 'refusal' => $refusal,
                'reason' => $refusal === null ? null : 'not_connected', 'gift' => $refusal === null ? Gifts::size() : null, 'warning' => null, 'serviceLink' => null];
        }
        // A profile with a single model: the window offers no choice and sends that model, so the refusal is for it.
        $models = $model === '' ? ModelCatalog::forEngine($engine) : [];
        if (count($models) === 1) {
            $model = $models[0]['id'];
        }
        $state = UnitGate::state($siteId, $chat, $engine, $model, $project);
        if ($state === null) {
            return null;
        }
        if ($state['refusal'] !== null && in_array($state['reason'], ['exhausted', 'reserved'], true) && RunWork::get()->covers((int)($chat['ai_project_id'] ?? $project ?? 0), Space::current(), false)) {
            // Somebody else pays for this talk: he goes on whatever his balance is.
            [$state['refusal'], $state['reason'], $state['free']] = [null, null, true];
        }
        $state['warning'] = $state['refusal'] === null && empty($state['free']) && $state['connected'] ? UnitNotice::warning($state) : null;
        $state['serviceLink'] = null;
        $account = $state['connected'] ? UnitGate::accountFor($siteId, $chat, $project) : null;
        if ($account !== null && Projects::isAdmin()) {
            $deal = (int)(UnitAccount::find($account)['cms_deal_id'] ?? 0);
            $state['serviceLink'] = self::recordLink('cms_deal_', $deal);
        }
        return $state;
    }

    /** The executor's internal fields stay on the server; the client needs the tool and arguments to show. */
    private static function publicPending(?array $pending, bool $rest = false): ?array
    {
        // rest — a step of a build: the window offers not to ask any more until it is over.
        return $pending ? ($rest ? ['rest' => true] : []) + (is_string($pending['reason'] ?? null) ? ['reason' => $pending['reason']] : []) + ['id' => $pending['id'], 'tool' => $pending['tool'] ?? '', 'args' => $pending['args'] ?? [],
            // Where it will be done: «Действие на сайте …» or «Действие в CRM».
            'target' => array_intersect_key(($pending['target'] ?? []) + ['kind' => 'crm'], ['kind' => 1, 'name' => 1])] : null;
    }
}
