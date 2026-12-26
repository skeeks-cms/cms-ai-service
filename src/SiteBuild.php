<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\IntegrityException;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\TooManyRequestsHttpException;

/**
 * The first site of a client is made at the expense of the studio (the owner, 25.12.2026): the talk that gathers its brief, the build with its pictures, check and
 * correction. The gift of the person is spent on edits only.
 *
 * Who pays is decided here when a run is accepted, never by a word of the model: cms_ai_run.free, and the account of the studio on the run.
 *
 *   build — the run made by the button of the card (SiteBrief::build). Its order is a fixed sentence, a message added on the way waits for a run of its own, the executor
 *           lets nothing out of it but the site (skeeks-ai-runner, README «Бесплатная сборка»): there is no room for another work in it.
 *   talk  — a message in the project of a site not made yet. Whether it was one is seen at the end: a run that has changed the site, made pictures or files is paid by the
 *           person as ever. A few that have not touched the brief are let through, no more.
 *
 * One right for a site and one for its owner — the company of the service, else the person: a row with two unique keys, written when the build begins. A build that has not
 * ended with a site, whatever has stopped it, gives another try, `retries` of them; then an employee may allow one more from the card of the service (allow()). An employee
 * himself has the right for every site he makes. Off until the account is named:
 *
 *     'cmsAi' => ['units' => ['siteBuild' => [
 *         'account' => 12,          // cms_ai_account of the studio; without it everything is paid as before
 *         'model' => ['engine' => 'codex', 'model' => '…', 'effort' => 'high'], // the strong one the first site is built on; without it — the model of the chat
 *         'perDay' => 3,            // first builds of a day for all; above it — tomorrow, never at the expense of the person
 *         'retries' => 2, 'talkMessages' => 15, 'talkIdle' => 3, 'talkUnits' => 600000,
 *         'rebuildUnits' => 400000, // told before a build that is paid
 *     ]]]
 */
final class SiteBuild
{
    public const TABLE = '{{%cms_ai_site_build}}';
    public const TALK = 'talk';
    public const BUILD = 'build';
    private const SITE = 'quick_site';
    private const DEFAULTS = ['perDay' => 3, 'retries' => 2, 'talkMessages' => 15, 'talkIdle' => 3, 'talkUnits' => 600000, 'rebuildUnits' => 400000];
    private const ASK = 'Бесплатные попытки закончились, а сайт ещё не готов. Напишите нам: сотрудник разрешит ещё одну бесплатно.';
    /** A build is the longest work there is: the time of the project may be set for small ones. In passes it takes longer (SitePasses). */
    public const SECONDS = 2700;
    private const TOMORROW = 'Сегодня мы уже начали все бесплатные сайты дня. Бриф сохранён: нажмите «Собрать сайт» завтра, юниты за это не спишутся.';

    /** @return array{account:?int,perDay:int,retries:int,talkMessages:int,talkIdle:int,talkUnits:int,rebuildUnits:int} */
    private static function config(): array
    {
        $given = (array)(Yii::$app->params['cmsAi']['units']['siteBuild'] ?? []);
        $result = ['account' => is_numeric($given['account'] ?? null) && (int)$given['account'] > 0 ? (int)$given['account'] : null];
        foreach (self::DEFAULTS as $key => $default) {
            $result[$key] = is_numeric($given[$key] ?? null) ? max(0, (int)$given[$key]) : $default;
        }
        return $result;
    }

    /** The account of the studio, null — the first site is paid as everything else. An account that is gone is a fault of the settings, not a reason to charge the person. */
    public static function account(): ?int
    {
        $id = UnitGate::enabled() ? self::config()['account'] : null;
        if ($id !== null && !(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $id])->exists()) {
            Yii::error("SkeekS AI: the account $id of the first sites (cmsAi.units.siteBuild) does not exist.", self::class);
            return null;
        }
        return $id;
    }

    /** Are sites of this space built by the button only: the person sees on the card whether it is free or what it takes. */
    public static function byButton(?int $space): bool
    {
        return $space !== null && $space !== Space::PERSONAL && self::account() !== null;
    }

    /** The right to a free build: [target, owner, row — its unfinished build or null]; null — there is none, or it is used. $spent — the one whose tries are over is given too. */
    private static function claim(int $project, ?int $space, bool $spent = false): ?array
    {
        if (!$project || !self::byButton($space)) {
            return null;
        }
        $site = ProjectTargets::row($project);
        if (!$site || $site['kind'] !== self::SITE || SiteBrief::way($project) !== 'brief') {
            return null;
        }
        $brief = SiteBrief::get($project);
        if ($brief['built'] || $brief['state'] === 'made') {
            return null;
        }
        $deal = (new Query())->from('{{%cms_deal}}')->where(['id' => $space])->select(['cms_company_id', 'cms_user_id'])->one();
        if (!$deal || (!$deal['cms_company_id'] && !$deal['cms_user_id'])) {
            return null;
        }
        $claim = ['target' => $site['kind'] . ':' . $site['record_id'], 'owner' => $deal['cms_company_id'] ? 'company:' . $deal['cms_company_id'] : 'user:' . $deal['cms_user_id'], 'row' => null];
        if (Yii::$app->user->identity->is_worker ?? false) {
            // An employee tries and compares: one right for a site, as many sites as he likes.
            $claim['owner'] = 'site:' . $claim['target'];
        }
        foreach ((new Query())->from(self::TABLE)->where(['or', ['target' => $claim['target']], ['owner' => $claim['owner']]])->all() as $row) {
            if ($row['state'] !== 'started' || $row['target'] !== $claim['target'] || (!$spent && self::over($row))) {
                return null;
            }
            $claim['row'] = $row;
        }
        return $claim;
    }

    private static function over(array $row): bool
    {
        return (int)$row['attempts'] > self::config()['retries'] + (int)$row['extra'];
    }

    /** Why the build is not free and he cannot pay for it: his tries are over and the site is not made; null — nothing to tell. */
    public static function refusal(int $project, ?int $space): ?string
    {
        $claim = self::claim($project, $space, true);
        return $claim && $claim['row'] && self::over($claim['row']) ? self::ASK : null;
    }

    /** Sites of the service whose free tries are over: [id, name, attempts, allowed]. For the card of the service. */
    public static function stuck(int $deal): array
    {
        $rows = (new Query())->from(['b' => self::TABLE])->innerJoin(['p' => Projects::TABLE], 'p.id = b.ai_project_id')->where(['p.space_deal_id' => $deal, 'b.state' => 'started'])->select(['b.*', 'name' => 'p.name'])->orderBy('b.id')->all();
        return array_values(array_filter($rows, static fn(array $row): bool => self::over($row) && !SiteBrief::get((int)$row['ai_project_id'])['built']));
    }

    /** One more free try, by an employee who manages the service: who and when is kept with the build and in the journal of the service. Pressed twice — one try. */
    public static function allow(int $deal, int $id): void
    {
        $model = Clients::managed($deal);
        Yii::$app->db->transaction(static function () use ($model, $deal, $id): void {
            $db = Yii::$app->db;
            $db->createCommand('SELECT id FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
            $row = array_column(self::stuck($deal), null, 'id')[$id] ?? throw new ConflictHttpException('Ещё одна попытка не нужна: сайт собран или бесплатные попытки не закончились.');
            $db->createCommand()->update(self::TABLE, ['extra' => (int)$row['attempts'] - self::config()['retries'], 'allowed_by' => (int)Yii::$app->user->id, 'allowed_at' => time(), 'updated_at' => time()], ['id' => $id])->execute();
            Yii::$app->get('dealAccess')->writeDealLog($model, 'SkeekS AI: разрешена ещё одна бесплатная сборка сайта проекта «' . $row['name'] . '», попыток было ' . (int)$row['attempts'] . '.');
        });
    }

    /**
     * The strong model of the settings: [engine, model, effort], null — none is named, a build runs on the model of its chat. One the installation does not have is a fault
     * of the settings: the build waits, it never goes on a weaker one in silence.
     */
    public static function strong(): ?array
    {
        $given = Yii::$app->params['cmsAi']['units']['siteBuild']['model'] ?? null;
        return is_array($given) && is_string($given['engine'] ?? null) && $given['engine'] !== '' ? ['engine' => $given['engine'], 'model' => (string)($given['model'] ?? ''), 'effort' => (string)($given['effort'] ?? '')] : null;
    }

    /** Why the strong model cannot be started now, in words for the person; null — it can. */
    public static function delay(array $m): ?string
    {
        $known = in_array($m['engine'], AiAccess::commonEngineKeys(), true) && ($m['model'] === '' || ModelCatalog::allowed($m['engine'], $m['model'])) && ($m['effort'] === '' || in_array($m['effort'], ModelCatalog::efforts($m['engine'], $m['model']), true))
            && RunUnits::rates(ModelCatalog::resolve($m['engine'], $m['model'])) !== null;
        if (!$known) {
            Yii::error('SkeekS AI: the model of the first sites (cmsAi.units.siteBuild.model) is not of this installation.', self::class);
            return self::later(null);
        }
        $ban = EngineLimits::ban($m['engine'], $m['model']);
        return $ban === null ? null : self::later($ban['until']);
    }

    /** «Later», wherever the strong model has stopped the build: before it, in the queue or in the middle. */
    public static function later(?int $until): string
    {
        return 'Соберём сайт чуть позже: самая сильная модель сейчас занята. Бриф сохранён, попытка не потрачена. Нажмите «Собрать сайт» ' . ($until === null ? 'через час.' : EngineLimits::when($until) . '.');
    }

    /** What a new message of the project is for the studio: TALK — it pays, null — the person does. */
    public static function talk(int $project, ?int $space): ?string
    {
        if (self::claim($project, $space) === null) {
            return null;
        }
        $config = self::config();
        $runs = (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')->where(['c.ai_project_id' => $project, 'r.free' => self::TALK])
            ->select(['r.id', 'r.units', 'r.status'])->orderBy(['r.id' => SORT_DESC])->all();
        if (count($runs) >= $config['talkMessages'] || array_sum(array_column($runs, 'units')) >= $config['talkUnits']) {
            return null;
        }
        $last = array_column(array_slice(array_filter($runs, static fn(array $r) => !in_array($r['status'], ChatApi::ACTIVE, true)), 0, $config['talkIdle']), 'id');
        $idle = count($last) - (int)(new Query())->from(ChatApi::EVENT)->where(['run_id' => $last, 'type' => 'brief'])->count('DISTINCT run_id');
        return $config['talkIdle'] > 0 && $idle >= $config['talkIdle'] ? null : self::TALK;
    }

    /** Before the transaction that accepts the order: is it going to be free. */
    public static function covers(int $project, ?int $space, bool $build): bool
    {
        return $build ? self::claim($project, $space) !== null : self::talk($project, $space) !== null;
    }

    /**
     * The build is accepted, in the transaction that writes its run: BUILD — free and written down, null — paid. The starts of all are counted one by one, under
     * the row of the studio's account.
     */
    public static function begin(int $project, ?int $space): ?string
    {
        $claim = self::claim($project, $space);
        if ($claim === null) {
            return null;
        }
        UnitAccount::lock((int)self::account());
        $claim = self::claim($project, $space);
        if ($claim === null) {
            return null;
        }
        $db = Yii::$app->db;
        if ($claim['row']) {
            $db->createCommand()->update(self::TABLE, ['attempts' => (int)$claim['row']['attempts'] + 1, 'updated_at' => time()], ['id' => $claim['row']['id']])->execute();
            return self::BUILD;
        }
        if (self::today() >= self::config()['perDay']) {
            throw new TooManyRequestsHttpException(self::TOMORROW);
        }
        try {
            $db->createCommand()->insert(self::TABLE, ['site_id' => (int)Projects::row($project)['site_id'], 'ai_project_id' => $project, 'target' => $claim['target'], 'owner' => $claim['owner'],
                'state' => 'started', 'attempts' => 1, 'created_at' => time(), 'updated_at' => time()])->execute();
        } catch (IntegrityException $e) {
            throw new ConflictHttpException('Сборка уже начинается. Обновите чат через минуту.');
        }
        return self::BUILD;
    }

    private static function today(): int
    {
        return (int)(new Query())->from(self::TABLE)->where(['>=', 'created_at', (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', time()))])->count();
    }

    /** A confirmed step of a build where every change is asked for: it belongs to the same order. */
    public static function inherited(int $messageId, ?array $confirmation): ?string
    {
        return $confirmation !== null && (new Query())->from(ChatApi::RUN)->where(['message_id' => $messageId, 'free' => self::BUILD])->exists() ? self::BUILD : null;
    }

    /** What a build by the button runs on, by its message: every confirmed step of it goes on with the same; null — the message is no build. */
    public static function engineOf(int $messageId): ?array
    {
        foreach ((new Query())->from(ChatApi::RUN)->where(['message_id' => $messageId])->select(['engine', 'model', 'effort', 'state'])->orderBy('id')->all() as $run) {
            if (isset((json_decode((string)$run['state'], true) ?: [])['brief'])) {
                return ['engine' => $run['engine'], 'model' => $run['model'], 'effort' => $run['effort']];
            }
        }
        return null;
    }

    /**
     * The run is closing (ChatApi::finish, before the debit): a talk that was another work goes to the account of the person; a build is over, or may be tried again.
     * $made — files or a proposal in its answer.
     *
     * @return array the run, with the account it is to be debited from
     */
    public static function settle(array $run, bool $made, ?array $pending): array
    {
        $db = Yii::$app->db;
        $free = $run['free'] ?? null;
        if ($free === self::TALK) {
            $worked = $made || (int)($run['images'] ?? 0) > 0 || (new Query())->from(RunActions::TABLE)->where(['run_id' => $run['id']])->exists();
            if ($worked) {
                $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->one();
                $run = ['free' => null, 'account_id' => UnitGate::accountFor((int)$chat['site_id'], $chat)] + $run;
                $db->createCommand()->update(ChatApi::RUN, ['free' => null, 'account_id' => $run['account_id']], ['id' => $run['id']])->execute();
            }
            return $run;
        }
        if ($free !== self::BUILD || $pending !== null) {
            return $run;
        }
        $project = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->select('ai_project_id')->scalar();
        $row = (new Query())->from(self::TABLE)->where(['ai_project_id' => $project, 'state' => 'started'])->one();
        if (!$row) {
            return $run;
        }
        $state = 'started';
        $attempts = (int)$row['attempts'];
        // The limit of the model has come to its end, before the work or in the middle of it: no fault of the person and no try of his.
        $limited = $run['status'] === 'failed' && (!empty((json_decode((string)$run['state'], true) ?: [])['limited']) || EngineLimits::ban((string)$run['engine'], (string)$run['model']) !== null);
        // Every step asked for: the site is made by several runs of one order, none of them sees the whole.
        $steps = $run['status'] === 'succeeded' && ($run['confirmation'] ?? null) !== null;
        if (SiteBrief::get($project)['state'] === 'made' || $steps) {
            $state = 'done';
            $steps && SiteBrief::made($project);
        } else {
            // Stopped by the person himself: a try as any other, a press by chance must not cost him the site. Before any work it was no build at all.
            $attempts -= (int)$run['units'] > 0 && !$limited ? 0 : 1;
        }
        $db->createCommand()->update(self::TABLE, ['state' => $state, 'attempts' => max(0, $attempts), 'updated_at' => time()], ['id' => $row['id']])->execute();
        return $run;
    }

    /** What the entry in the journal of the studio is for: the site, so the expense is seen by each of them. */
    public static function comment(array $run): ?string
    {
        if (empty($run['free'])) {
            return null;
        }
        $project = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->select('ai_project_id')->scalar();
        return ($run['free'] === self::BUILD ? 'Создание первого сайта' : 'Разговор перед созданием первого сайта') . ': проект «' . (Projects::row($project)['name'] ?? '№' . $project) . '» №' . $project;
    }

    /** For the executor: what this run may do. `only` — the person has nothing to pay with, so in a talk nothing but the brief is done. */
    public static function forRun(array $run, array $chat): ?array
    {
        $free = $run['free'] ?? null;
        return $free === null ? null : ['mode' => $free, 'only' => $free === self::BUILD || UnitGate::refusal((int)$chat['site_id'], $chat, (string)$run['engine'], (string)($run['model'] ?? ''))['reason'] !== null];
    }

    /** The line of the card about the price: [free, text, wait — not today]; null — nothing is said. */
    public static function price(int $project, ?int $space): ?array
    {
        if (!self::byButton($space)) {
            return null;
        }
        $claim = self::claim($project, $space);
        $strong = self::strong();
        $delay = $strong ? self::delay($strong) : null;
        if ($claim === null) {
            return ($strong && $delay === null ? ['strong' => 'Можно собрать на самой сильной модели, это дороже.'] : []) + ['free' => false, 'wait' => false, 'text' => (($ask = self::refusal($project, $space)) !== null ? $ask . ' Или соберите за свои юниты. ' : '') . 'Эта сборка спишет ваши юниты: обычно около ' . intdiv(self::config()['rebuildUnits'], 1000) . ' тыс.'];
        }
        $wait = !$claim['row'] && self::today() >= self::config()['perDay'] ? self::TOMORROW : $delay;
        return ['free' => true, 'wait' => $wait !== null, 'text' => $wait ?? 'Создание сайта — бесплатно. ' . ($strong ? 'Соберём на самой сильной модели. ' : '') . 'Ваши юниты останутся на правки.'];
    }
}
