<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsUser;
use Yii;
use yii\db\Expression;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;

/**
 * A talk of a guest of skeeks-site.ru with the assistant before the sign-in (docs/site-talk.md; platform-plan hosting/skeeks-site-talk.md). The
 * site speaks for the guest and signs with its secret, as in SiteRequests. The words are asked of the executor's light call (POST /talk), the
 * brief, what is needed and readiness are SiteBrief's and SiteKinds', the deal is SiteRequests'. No person's units are spent.
 *
 *   state {key?}                                   is it on; the talk of the key as the page shows it
 *   say   {key, id, text, terms?, helper?, consent?, …}     a message; the first one, with a consent, begins the talk
 *   save  {key, field, value}                      a line corrected by the person, without the model
 *   send  {key, name, phone|email, consent, text?} the deal, once
 *   drop  {key}                                    the words are erased now
 *   look  {key}                                    has a site he likes been looked at (SiteTalkLooks); picture {key, n} — the picture of it
 *   unfile {key, n}                                a file is taken away; a file comes apart from JSON (file())
 *
 * A person who has signed in after the talk sends it by himself (sendAs): who he is, his key says and nothing else.
 *
 * The talk is encrypted with the key, the database has only its hash: neither the CRM nor a backup of its base can read it. An alien key, an
 * old one and one that never was are the same 404. Words of a guest are never written to a journal: every failure here is a code.
 * Whatever is not possible — a limit, the money, the engine, the switch — is `form: {reason}`: the page gives way to the ordinary form.
 *
 *     'cmsAi' => ['client' => ['siteTalk' => ['messages' => 60, 'length' => 2000, 'total' => 40000, 'perBrowser' => 3, 'perVisitor' => 10, 'perHour' => 30, 'perDay' => 100,
 *         'dayCost' => 5.0, 'output' => 4000, 'samples' => 3, 'looksPerVisitor' => 10, 'looksPerDay' => 60, 'price' => ['input' => 0.3, 'cached' => 0.006, 'output' => 1.2]]]]     // dollars; the price — of a million tokens
 */
final class SiteTalk
{
    public const TABLE = '{{%cms_ai_site_talk}}';
    public const DAY = '{{%cms_ai_site_talk_day}}';
    public const SWITCH = '{{%cms_ai_site_talk_switch}}';
    public const JOB_TYPE = 'cms-ai.site-talk';
    public const KEEP = 86400;
    private const DEFAULTS = ['messages' => 60, 'length' => 2000, 'total' => 40000, 'output' => 4000, 'perBrowser' => 3, 'perVisitor' => 10, 'perHour' => 30, 'perDay' => 100, 'dayCost' => 5.0, 'samples' => 3, 'looksPerVisitor' => 10, 'looksPerDay' => 60];
    private const PRICE = ['input' => 0.3, 'cached' => 0.006, 'output' => 1.2];
    /** Words of the person in the deal: its columns hold 64 KB, the brief is there too (SiteRequests). */
    private const WORDS = 14000;
    /** The talk as it is for the model; what was before — briefly (SiteTalkIdeas). */
    private const HISTORY = 24000;
    private const LOCK = 'cms-ai-site-talk';
    private const BUSY = 60;
    private const PAUSE = 300;
    /** The executor waits for a place 5 s and for the model up to 20 s. */
    private const WAIT = 27;
    /** The site waits 40 s: later than this the model is not asked again. */
    private const LATE = 11;

    // ---------- the switch and the limits ----------

    public static function installed(): bool
    {
        static $is = null;
        return $is ??= Yii::$app->db->getTableSchema(self::SWITCH) !== null;
    }

    public static function switched(): array
    {
        return (self::installed() ? (new Query())->from(self::SWITCH)->where(['id' => 1])->one() : null) ?: ['is_on' => 0, 'updated_by' => null, 'updated_at' => null, 'failures' => 0, 'pause_until' => null, 'pause_reason' => null];
    }

    public static function turn(bool $on, int $user): void
    {
        Yii::$app->db->createCommand()->update(self::SWITCH, ['is_on' => (int)$on, 'updated_by' => $user, 'updated_at' => time(), 'failures' => 0, 'pause_until' => null, 'pause_reason' => null], ['id' => 1])->execute();
    }

    public static function setting(string $name)
    {
        $value = Clients::params()['siteTalk'][$name] ?? null;
        return is_numeric($value) ? max(0, $value + 0) : self::DEFAULTS[$name];
    }

    /** Why there is no talk at all now: off, engine; null — there is. */
    private static function closed(): ?string
    {
        $switch = self::switched();
        return !(int)$switch['is_on'] || !AiAccess::configured() ? 'off' : ((int)$switch['pause_until'] > time() ? 'engine' : null);
    }

    // ---------- the way in ----------

    /** The only entrance: the site has been told by its secret already. */
    public static function run(array $data): array
    {
        if (!self::installed()) {
            return ['on' => false, 'form' => ['reason' => 'off']];
        }
        return self::quietly(static fn(): array => match ($data['op'] ?? null) {
            'state' => self::state($data),
            'say' => self::say($data),
            'save' => self::save($data),
            'send' => self::send($data),
            'drop' => self::drop($data),
            'look' => self::look($data),
            'picture' => self::picture($data),
            'unfile' => self::unfile($data),
            'mail' => self::mail($data),
            default => throw new BadRequestHttpException('Нет такого действия.'),
        });
    }

    /** One more entrance: a file of the guest, $path — where the upload lies. The first thing in a talk may be a file, then it comes with the consent, as the first message does. */
    public static function file(array $data, string $name, string $path): array
    {
        return self::installed() ? self::quietly(static function () use ($data, $name, $path): array {
            $key = self::key($data);
            $row = self::find($key, true);
            if ($row === null) {
                if (!isset($data['consent'])) {
                    throw new NotFoundHttpException('Разговор не найден.');
                }
                if (($reason = self::begin($key, $data)) !== null) {
                    return ['form' => ['reason' => $reason], 'talk' => null];
                }
                $row = self::find($key);
            }
            if ($row['state'] !== 'talk') {
                return ['talk' => self::view($row, self::open($row, $key), $key)];
            }
            $n = SiteTalkFiles::add($row, $key, $name, $path);
            return ['n' => $n, 'talk' => self::view($row, self::open($row, $key), $key)];
        }) : ['form' => ['reason' => 'off'], 'talk' => null];
    }

    /** The person of a key given to the site, for the page: his name and where he will be answered, not whole — the page may be open on somebody else's computer. */
    public static function person(CmsUser $user): array
    {
        $contacts = SiteRequests::contactsOf((int)$user->id);
        return ['name' => SiteRequests::nameOf($user), 'contacts' => SiteTalkAfter::hidden($contacts['phones'], $contacts['emails'])];
    }

    /** «Отправить» of a person who has signed in: the same deal of the same talk, his own. */
    public static function sendAs(array $data, CmsUser $user): array
    {
        if (!self::installed()) {
            throw new NotFoundHttpException('Разговор не найден.');
        }
        return self::quietly(static fn(): array => self::send($data, $user));
    }

    /** Words of a guest reach no journal: a failure is a code and a place. */
    private static function quietly(callable $do): array
    {
        try {
            return $do();
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // The message of a database error holds the values: only what has failed and where.
            Yii::error('SkeekS Сайт: разговор, ' . get_class($e) . ' ' . $e->getCode() . ' ' . basename($e->getFile()) . ':' . $e->getLine(), self::class);
            throw new HttpException(503, 'Не получилось. Повторите через минуту.');
        }
    }

    private static function state(array $data): array
    {
        $closed = self::closed();
        $row = isset($data['key']) ? self::find(self::key($data), true) : null;
        $view = $row === null ? null : self::view($row, self::open($row, $data['key']), $data['key']);
        if ($view && $view['state'] === 'talk' && $closed !== null) {
            $view['form'] = ['reason' => $closed];
        }
        return ['on' => $closed === null, 'talk' => $view, 'files' => SiteTalkFiles::limits()];
    }

    private static function say(array $data): array
    {
        $key = self::key($data);
        $id = $data['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{16,40}$/D', $id)) {
            throw new BadRequestHttpException('Обновите страницу и повторите.');
        }
        $length = (int)self::setting('length');
        $text = self::words($data['text'] ?? null, $length, 'Слишком длинно: до ' . $length . ' знаков в сообщении. Разделите на два.', true);
        if ($text === '') {
            throw new BadRequestHttpException('Напишите пару слов о сайте.');
        }
        $terms = mb_substr(self::words($data['terms'] ?? '', 600, 'Некорректный запрос.'), 0, 600);
        $helper = SiteTalkRules::helper($data['helper'] ?? null);
        $row = self::find($key, true);
        if ($row === null) {
            if (!isset($data['consent'])) {
                throw new NotFoundHttpException('Разговор не найден.');
            }
            $reason = self::begin($key, $data);
            if ($reason !== null) {
                return ['form' => ['reason' => $reason], 'talk' => null];
            }
            $row = self::find($key);
            if (SiteOrders::differs($terms)) {
                Yii::warning('SkeekS Сайт: страница обещает другую цену года, чем стоит в CRM (' . SiteOrders::price() . '): ' . $terms, self::class);
            }
        }
        if ($row['state'] !== 'talk') {
            return ['talk' => self::view($row, self::open($row, $key), $key)];
        }
        $talk = self::open($row, $key);
        // The same message once more: its answer was lost on the way.
        foreach ($talk['messages'] as $i => $message) {
            if (($message['id'] ?? null) === $id && $i < count($talk['messages']) - 1) {
                return ['talk' => self::view($row, $talk, $key)];
            }
        }
        $row = self::hold($row, $key);
        try {
            $talk = self::open($row, $key);
            $last = $talk['messages'] ? end($talk['messages']) : null;
            $again = ($last['id'] ?? null) === $id;
            if (!$again) {
                $said = array_sum(array_map(static fn(array $m): int => $m['role'] === 'user' ? mb_strlen(SiteContacts::show($m['text'], $talk['marks'])) : 0, $talk['messages']));
                if ((int)$row['said'] >= (int)self::setting('messages') || $said + mb_strlen($text) > (int)self::setting('total')) {
                    self::count(['form_limit' => 1]);
                    // The words are not taken in: the page keeps them in the field of the form.
                    return ['talk' => ['form' => ['reason' => 'length']] + self::view($row, $talk, $key)];
                }
                $talk['messages'][] = ['role' => 'user', 'id' => $id, 'text' => SiteContacts::hide($text, $talk['marks'])] + (($files = SiteTalkFiles::sent($row, $key, $talk, $data['files'] ?? null)) ? ['files' => $files] : []);
                $row['said'] = (int)$row['said'] + 1;
                self::count(['messages' => 1]);
            }
            $form = self::closed();
            if ($form === null) {
                try {
                    self::answer($talk, $terms, $helper, $row, SiteTalkFiles::of($row, $key));
                } catch (TalkDown $e) {
                    $form = $e->reason;
                }
            }
            if ($form === 'busy') {
                // Nothing is broken: the page says so and sends the same message again. It is kept, unanswered.
                self::keep($row, $key, $talk);
                throw new HttpException(503, 'Сейчас много разговоров. Повторите через несколько секунд.');
            }
            $form === null || self::count(['form_' . (in_array($form, ['off', 'cost', 'answer'], true) ? $form : 'engine') => 1]);
            $ready = SiteBrief::ready($talk['brief']);
            if ($ready && !(int)$row['ready']) {
                self::count(['ready' => 1]);
                $row['ready'] = 1;
            }
            self::keep($row, $key, $talk);
            return ['talk' => ($form === null ? [] : ['form' => ['reason' => $form]]) + self::view($row, $talk, $key)];
        } finally {
            self::release($row);
        }
    }

    private static function save(array $data): array
    {
        $key = self::key($data);
        $row = self::hold(self::find($key), $key);
        try {
            $talk = self::open($row, $key);
            $field = is_string($data['field'] ?? null) ? $data['field'] : '';
            $value = $data['value'] ?? null;
            if (!is_string($value) || !($field === 'kind' || in_array($field, SiteTalkRules::FIELDS, true))) {
                throw new BadRequestHttpException('Эту строку здесь не поправить: напишите о ней в разговоре.');
            }
            $value = self::words($value, 2000, 'Слишком длинно.', true);
            if ($field === 'kind') {
                $change = ['kind' => $value];
            } else {
                $value = $value === '' ? null : (isset(SiteContacts::TYPES[$field]) ? SiteContacts::line($field, $value, $talk['marks']) : SiteContacts::hide($value, $talk['marks']));
                $change = ['set' => [['field' => $field, 'value' => $value, 'from' => 'said']]];
            }
            [$brief, $told] = SiteBrief::merge($talk['brief'], $change);
            if ($told) {
                throw new BadRequestHttpException('Проверьте строку «' . ($field === 'kind' ? 'Сайт' : SiteBrief::title($field)) . '»: так не записать.');
            }
            $field === 'kind' && $talk['kindSaid'] = true;
            $talk['brief'] = self::distinct($brief);
            $talk['again'] = array_values(array_diff($talk['again'], [$field]));
            self::keep($row, $key, $talk);
            return ['talk' => self::view($row, $talk, $key)];
        } finally {
            self::release($row);
        }
    }

    /** The deal. It works with the talk switched off as well: what has been written is never lost. */
    private static function send(array $data, ?CmsUser $user = null): array
    {
        $key = self::key($data);
        $row = self::find($key);
        if ($row['state'] === 'sent') {
            return ['accepted' => true];
        }
        $row = self::hold($row, $key);
        try {
            $talk = self::open($row, $key);
            $files = SiteTalkFiles::store($row, $key, $talk);
            $missing = array_column(SiteTalkRules::missing($talk['brief']), 'why');
            $said = SiteTalkIdeas::words($talk['messages'], self::WORDS);
            // What the person has put in the form is his last word; by itself the talk goes only when the brief is not ready.
            $own = self::words($data['text'] ?? '', (int)self::setting('total') + 2000, 'Слишком длинное описание.', true);
            $rows = array_values(array_filter(self::rows($talk), static fn(array $r): bool => $r['value'] !== null && $r['by'] === 'said'));
            $request = array_intersect_key($data, array_flip(['name', 'phone', 'email', 'consent'])) + ['key' => 'talk_' . substr(hash('sha256', 'deal|' . $key), 0, 48), 'visitor' => $row['visitor'], 'page' => $talk['page'], 'utm' => $talk['utm']];
            $brief = ['rows' => $rows, 'missing' => $missing, 'text' => mb_strimwidth($own !== '' ? $own : SiteContacts::show($said, $talk['marks']), 0, self::WORDS + 2000, '…'), 'data' => SiteContacts::showAll($talk['brief'], $talk['marks']), 'consent' => $talk['consent'], 'files' => $files];
            $lead = null;
            for ($try = 1; ; $try++) {
                try {
                    // In a transaction of its own the ingestion does not write the failed statement, that is the words, to the journal.
                    Yii::$app->db->transaction(static function () use ($request, $brief, $row, $user, $files, $key, &$lead, &$after): void {
                        $lead = SiteRequests::create($request, $brief, $user);
                        $lead && $files && SiteTalkFiles::attach($lead, $files);
                        Yii::$app->db->createCommand()->update(self::TABLE, ['state' => 'sent', 'sent_at' => time(), 'data' => ($after = $lead ? SiteTalkAfter::begin($lead, $request) : null) ? self::seal($after, $key) : null], ['id' => $row['id']])->execute();
                    });
                    break;
                } catch (\yii\db\Exception $e) {
                    if ($try >= 3 || !\skeeks\cms\services\CmsLeadService::isLockConflict($e)) {
                        throw $e;
                    }
                    usleep(random_int(20000, 80000) * $try);
                }
            }
            self::count(['sent' => 1]);
            $done = true;
            SiteTalkFiles::wipe(['talk_id' => $row['id']]);
            if ($after && ($after['chats'] = SiteTalkAfter::invite($lead))) {
                Yii::$app->db->createCommand()->update(self::TABLE, ['data' => self::seal($after, $key)], ['id' => $row['id'], 'state' => 'sent'])->execute();
            }
            return ['accepted' => true];
        } finally {
            // Not sent, or sent before by another press: these are nobody's.
            empty($done) || !$lead ? SiteTalkFiles::takeBack($files ?? []) : null;
            self::release($row);
        }
    }

    /** Asked by the page while a site is being looked at. The talk is taken only when there is something to put into it. */
    private static function look(array $data): array
    {
        $key = self::key($data);
        $row = self::find($key);
        $talk = self::open($row, $key);
        $ready = $row['state'] === 'talk' ? SiteTalkLooks::ready($talk) : [];
        if ($ready) {
            $row = self::hold($row, $key);
            try {
                $talk = self::open($row, $key);
                SiteTalkLooks::put($talk, $ready);
                self::keep($row, $key, $talk);
            } finally {
                self::release($row);
            }
        }
        return ['talk' => self::view($row, $talk, $key)];
    }

    private static function picture(array $data): array
    {
        $key = self::key($data);
        foreach (self::open(self::find($key), $key)['samples'] as $s) {
            if ($s['n'] === ($data['n'] ?? null) && isset($s['picture'])) {
                return ['picture' => $s['picture']];
            }
        }
        throw new NotFoundHttpException('Снимка нет.');
    }

    private static function drop(array $data): array
    {
        $key = self::key($data);
        $row = self::find($key);
        // The row stays without a word till its day is over: the limits count it.
        Yii::$app->db->createCommand()->update(self::TABLE, ['state' => 'dropped', 'data' => null, 'busy' => null, 'busy_until' => null], ['id' => $row['id'], 'state' => 'talk'])->execute();
        SiteTalkFiles::wipe(['talk_id' => $row['id']]);
        return ['dropped' => true];
    }

    /** After the brief: a mail for the link to the site, once. Taken by who has changed the row, so two presses are one mail. */
    private static function mail(array $data): array
    {
        $key = self::key($data);
        $row = self::find($key);
        $after = $row['state'] === 'sent' ? self::after($row, $key) : null;
        if (!$after) {
            throw new NotFoundHttpException('Разговор не найден.');
        }
        if ($after['mail']) {
            $value = SiteTalkAfter::checked($data['email'] ?? null);
            $now = ['mail' => false, 'contacts' => array_merge($after['contacts'], SiteTalkAfter::hidden([], [$value]))] + $after;
            Yii::$app->db->transaction(static function () use ($row, $key, $now, $after, $value): void {
                Yii::$app->db->createCommand()->update(self::TABLE, ['data' => self::seal($now, $key)], ['id' => $row['id'], 'data' => $row['data']])->execute() && SiteTalkAfter::mail($after['lead'], $value);
            });
        }
        return ['talk' => self::view($row = self::find($key), [], $key)];
    }

    private static function after(array $row, string $key): ?array
    {
        $after = (string)$row['data'] === '' ? null : self::open($row, $key);
        return isset($after['lead'], $after['chats']) ? $after : null;
    }

    private static function unfile(array $data): array
    {
        $key = self::key($data);
        $row = self::find($key);
        SiteTalkFiles::remove($row, $data['n'] ?? null);
        return ['talk' => self::view($row, self::open($row, $key), $key)];
    }

    // ---------- the row ----------

    private static function key(array $data): string
    {
        $key = $data['key'] ?? null;
        return is_string($key) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $key) ? $key : throw new NotFoundHttpException('Разговор не найден.');
    }

    private static function find(string $key, bool $maybe = false): ?array
    {
        $row = (new Query())->from(self::TABLE)->where(['key_hash' => hash('sha256', $key)])->andWhere(['or', ['>', 'created_at', time() - self::KEEP], ['>', 'sent_at', time() - self::KEEP]])->andWhere(['<>', 'state', 'dropped'])->one();
        return $row ?: ($maybe ? null : throw new NotFoundHttpException('Разговор не найден.'));
    }

    private static function open(array $row, string $key): array
    {
        $blank = ['messages' => [], 'samples' => [], 'ideas' => [], 'topics' => [], 'whose' => null, 'step' => null, 'brief' => SiteBrief::blank(), 'marks' => [], 'asks' => [], 'again' => [], 'consent' => null, 'page' => '', 'utm' => []];
        if ((string)$row['data'] === '') {
            return $blank;
        }
        $text = Yii::$app->security->decryptByKey((string)base64_decode((string)$row['data']), $key, 'cms-ai-site-talk');
        $data = is_string($text) ? json_decode($text, true) : null;
        return is_array($data) ? $data + $blank : throw new NotFoundHttpException('Разговор не найден.');
    }

    private static function seal(array $talk, string $key): string
    {
        return base64_encode(Yii::$app->security->encryptByKey(SiteTalkRules::json($talk), $key, 'cms-ai-site-talk'));
    }

    /** One thing at a time: of two at once the second is refused. The mark is taken back by its own word, never somebody else's. */
    private static function hold(array $row, string $key): array
    {
        $mark = Yii::$app->security->generateRandomString(32);
        $taken = Yii::$app->db->createCommand()->update(self::TABLE, ['busy' => $mark, 'busy_until' => time() + self::BUSY], ['and', ['id' => $row['id'], 'state' => 'talk'], ['or', ['busy' => null], ['<', 'busy_until', time()]]])->execute();
        if (!$taken) {
            throw new ConflictHttpException('Помощник ещё отвечает на прошлое сообщение. Подождите пару секунд.');
        }
        return ['busy' => $mark] + self::find($key);
    }

    private static function keep(array $row, string $key, array $talk): void
    {
        $kept = Yii::$app->db->createCommand()->update(self::TABLE, ['data' => self::seal($talk, $key), 'said' => (int)$row['said'], 'ready' => (int)$row['ready']], ['id' => $row['id'], 'busy' => $row['busy'], 'state' => 'talk'])->execute();
        if (!$kept && !(new Query())->from(self::TABLE)->where(['id' => $row['id'], 'busy' => $row['busy'], 'state' => 'talk'])->exists()) {
            throw new NotFoundHttpException('Разговор не найден.');
        }
    }

    private static function release(array $row): void
    {
        Yii::$app->db->createCommand()->update(self::TABLE, ['busy' => null, 'busy_until' => null], ['id' => $row['id'], 'busy' => $row['busy']])->execute();
    }

    /** A new talk, or why there is none: limit — of the browser or the address, day — of all, cost, off, engine. */
    private static function begin(string $key, array $data): ?string
    {
        $visitor = $data['visitor'] ?? null;
        $browser = $data['browser'] ?? null;
        if (!is_string($visitor) || !preg_match('/^[0-9a-f]{16,64}$/D', $visitor) || !is_string($browser) || !preg_match('/^[0-9a-f]{16,64}$/D', $browser)) {
            throw new BadRequestHttpException('Обновите страницу и повторите.');
        }
        try {
            $consent = ClientRequests::consent($data['consent']);
        } catch (BadRequestHttpException $e) {
            throw new BadRequestHttpException('Для разговора нужно согласие на обработку данных.');
        }
        [$page, $utm] = SiteRequests::origin($data);
        if (($closed = self::closed()) !== null) {
            self::count(['form_' . $closed => 1]);
            return $closed;
        }
        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 5)', [':n' => self::LOCK])->queryScalar()) {
            throw new HttpException(503, 'Сейчас много разговоров. Повторите через несколько секунд.');
        }
        try {
            $now = time();
            self::sweep();
            if (self::find($key, true) !== null) {
                return null;
            }
            $since = static fn(int $seconds, array $where = []): int => (int)(new Query())->from(self::TABLE)->where($where)->andWhere(['>', 'created_at', $now - $seconds])->count();
            if ($since(self::KEEP, ['browser' => $browser]) >= self::setting('perBrowser') || $since(self::KEEP, ['visitor' => $visitor]) >= self::setting('perVisitor')) {
                self::count(['refused' => 1]);
                return 'limit';
            }
            if ($since(self::KEEP) >= self::setting('perDay') || $since(3600) >= self::setting('perHour')) {
                self::count(['form_limit' => 1]);
                Yii::warning('SkeekS Сайт: предел новых разговоров.', self::class);
                return 'day';
            }
            if (self::spent() >= self::budget()) {
                self::count(['form_cost' => 1]);
                return 'cost';
            }
            $talk = ['messages' => [], 'brief' => SiteBrief::blank(), 'marks' => [], 'consent' => $consent, 'page' => $page, 'utm' => $utm];
            // The key of a talk erased today may come again from an old page: it is not to be used.
            $db->createCommand()->insert(self::TABLE, ['key_hash' => hash('sha256', $key), 'visitor' => $visitor, 'browser' => $browser, 'data' => self::seal($talk, $key), 'created_at' => $now])->execute();
            self::count(['started' => 1]);
            return null;
        } catch (\yii\db\IntegrityException $e) {
            throw new NotFoundHttpException('Разговор не найден.');
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /** Talks of more than a day ago. @return int removed */
    public static function sweep(): int
    {
        SiteTalkFiles::sweep();
        return self::installed() ? Yii::$app->db->createCommand()->delete(self::TABLE, ['and', ['<=', 'created_at', time() - self::KEEP], ['or', ['sent_at' => null], ['<=', 'sent_at', time() - self::KEEP]]])->execute() : 0;
    }

    // ---------- the answer ----------

    /** Asks the model, checks, asks once more if it is no good; the talk is changed only by what the program has taken. */
    private static function answer(array &$talk, string $terms, ?array $helper, array $row, array $files): void
    {
        $consent = (string)($talk['consent']['document'] ?? '');
        $system = SiteTalkRules::system($terms, $helper);
        $heard = array_values(array_map(static fn(array $m): string => $m['text'], array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'user')));
        $tail = null;
        if ($own = SiteTalkOwn::reply($talk, (string)end($heard))) {
            if (!empty($own['tail'])) {
                // The yes is written down; the rest of the message is for the model, and the program's words come after its own.
                $tail = $own;
            }
        }
        if ($own && !$tail) {
            [$text, $options, $step, $ask] = $own;
            $talk['step'] = $step === 'look' ? null : $step;
            $talk['messages'][] = ['role' => 'assistant', 'text' => $text, 'raw' => ['kind' => $talk['brief']['kind'], 'set' => (object)[], 'reply' => $text], 'options' => $options, 'ask' => $ask, 'own' => $step];
            return;
        }
        $last = (string)end($heard);
        $picked = SiteTalkLooks::pick($talk, (string)end($heard));
        $given = SiteTalkFiles::forModel($files, $talk);
        $started = microtime(true);
        SiteTalkIdeas::stopped((string)end($heard)) && $talk['brief']['decide'] = true;
        $messages = [];
        $cut = SiteTalkIdeas::split($talk['messages'], self::HISTORY);
        if ($cut) {
            $messages[] = ['role' => 'user', 'text' => SiteTalkRules::json(['program' => 'Начало разговора, кратко. Записанное — в brief.', 'earlier' => SiteTalkIdeas::briefly(array_slice($talk['messages'], 0, $cut))])];
        }
        foreach ($talk['messages'] as $i => $m) {
            if ($i < $cut) {
                continue;
            }
            $messages[] = $m['role'] === 'user' ? ['role' => 'user', 'text' => SiteTalkRules::json(['message' => $m['text']] + (isset($given['files'][$i]) ? ['files' => $given['files'][$i]] : []) + ($i === count($talk['messages']) - 1 ? SiteTalkRules::state($talk) + SiteTalkIdeas::state($talk) + SiteTalkLooks::state($talk, (string)end($heard)) + ($tail ? ['program' => 'Всё найденное на его сайте программа уже записала и сама скажет об этом и о том, что мешает посетителю. Ответь двумя фразами только на остальное, без вопроса.'] : ($picked ? ['program' => 'Ответ о сайте уже записан, это видно в brief.'] : (($hint = SiteTalkDirect::hint($last, $terms)) !== null ? ['program' => $hint] : []))) : []))]
                : ['role' => 'assistant', 'text' => str_replace([': ' . $consent, $consent], '', SiteTalkRules::json($m['raw'] ?? ['reply' => $m['text']]))];
        }
        $before = [$talk['brief'], $talk['ideas']];
        $talk['kept'] = $picked;
        $first = null;
        $known = SiteTalkDirect::known($talk, $consent, $terms, $given['words']);
        $told = [];
        for ($try = 1; ; $try++) {
            [$answer, $unheard, $spoke, $untold, $strange] = self::ask($system, $messages, array_merge($given['words'], $heard), $talk['brief'], $terms);
            $answer = self::cleaned($answer, $talk, $last, $known, $consent);
            is_string($answer['reply'] ?? null) && $told[] = $answer['reply'];
            $turn = $answer === null ? ['hard' => 'Ответ не был одним объектом JSON по схеме.'] : self::take($talk, $answer, $unheard, $spoke, (string)end($heard), $terms, $strange);
            $first ??= $turn;
            if (empty($turn['hard']) && empty($turn['soft']) && empty($turn['cut'])) {
                $untold = array_filter($untold, static fn($t): bool => is_string($t) && !str_contains(SiteTalkRules::json($talk['brief']['fields']), trim(SiteTalkRules::json($t), '"')));
                if ($try === 1 && $untold && microtime(true) - $started < self::LATE / 2) {
                    [$answer, $turn] = self::reminded($talk, $system, $messages, array_merge($given['words'], $heard), $answer, $turn, $untold, $terms, $known, $consent);
                }
                break;
            }
            if ($try === 2 || microtime(true) - $started > self::LATE) {
                break;
            }
            if ($answer !== null) {
                $messages[] = ['role' => 'assistant', 'text' => SiteTalkRules::json($answer)];
            }
            $messages[] = ['role' => 'user', 'text' => SiteTalkRules::json(['program' => ($turn['hard'] ?? implode(' ', array_merge($turn['soft'], array_unique($turn['cut'])))) . ' Дай весь ответ заново.'])];
        }
        if (!empty($turn['hard'])) {
            [$talk['brief'], $talk['ideas']] = $before;
            throw new TalkDown('answer');
        }
        $lost = $turn['lost'];
        $asked = $turn['ask'];
        $reply = SiteTalkLooks::timed(trim((string)$answer['reply']), false);
        // Said and not taken by any field: his own words stay, an employee will read them.
        $kept = false;
        // Told, and not written down even after the reminder: nobody will find it later, his words are erased with the talk.
        $untold && $talk['brief'] = SiteTalkSaid::keep($talk['brief'], SiteTalkSaid::unsaid($talk['brief'], implode('. ', array_filter($untold, 'is_string')) . '.'));
        if ($lost || !empty($turn['part']) || !empty($first['lost'])) {
            $lines = SiteTalkSaid::unsaid($talk['brief'], (string)end($heard));
            $kept = $lines !== [];
            $talk['brief'] = SiteTalkSaid::keep($talk['brief'], $lines);
        }
        if (empty($turn['soft']) && !empty($turn['cut'])) {
            // One sentence is not true, the rest is: it is left out.
            $left = SiteTalkSaid::without($reply, array_map(static fn(string $s): string => SiteTalkLooks::timed($s, false), array_keys($turn['cut'])));
            $left === null ? $turn['soft'] = array_values($turn['cut']) : $reply = $left;
        }
        empty($turn['soft']) && SiteTalkIdeas::offer($talk, $answer, $reply);
        $options = array_values(array_filter(array_slice(is_array($answer['options'] ?? null) ? $answer['options'] : [], 0, 4), static fn($o): bool => is_string($o) && trim($o) !== '' && mb_strlen($o) <= 80 && !preg_match('/\[/', $o)));
        if (!empty($turn['soft'])) {
            // The words and the brief must not part: what the person reads now is the program's own, about what is really there.
            [$reply, $asked] = self::own($talk, $lost, SiteTalkLooks::begins($talk, $answer['look'] ?? null, $last), $kept);
            // First the answer to what he has asked, then the question.
            $reply = trim(self::direct($talk, $told, $last, $terms) . ' ' . $reply);
            $options = [];
        }
        $reply = SiteTalkLooks::timed($reply, SiteTalkLooks::begins($talk, $answer['look'] ?? null, (string)end($heard)));
        $reply = SiteTalkSense::tidy(SiteTalkRules::greeted($reply, (string)end($heard), $helper), $talk['messages']);
        // Asked who makes the site, who he is, where the words go: the truth is there whatever the model has written, and it is said once.
        $reply = SiteTalkDirect::honest(SiteTalkDirect::maker($reply, $last), $last, $consent, $helper);
        $waited = SiteTalkOwn::wait($talk, false);
        $more = SiteTalkLooks::begin($talk, $row, $answer['look'] ?? null, (string)end($heard), $reply);
        $reply .= $more !== '' ? ' ' . $more : '';
        // One calm sentence of the program about his site; said once more only when he asks of it.
        $wait = SiteTalkOwn::wait($talk, $waited === '');
        if ($wait !== '' && ($waited === '' || SiteTalkSense::asksAboutSite((string)end($heard)))) {
            $reply = $wait . ' ' . $reply;
        }
        $tail || SiteTalkOwn::confirmed($talk, $answer, (string)end($heard));
        if ($more === '' && ($whose = SiteTalkOwn::whose($talk, (string)end($heard), array_flip(array_map(static fn(array $s): string => (string)key(SiteTalkLooks::links($s['url'])), $talk['samples']))))) {
            $reply .= ' ' . $whose[0];
            $options = $whose[1];
        }
        $talk['again'] = array_values(array_unique(array_merge(array_keys($lost), array_intersect(array_keys($first['lost'] ?? []), $asked))));
        [$talk['brief']] = SiteBrief::merge($talk['brief'], ['ask' => array_values(array_diff($asked, $talk['brief']['kind'] === null ? [] : SiteBrief::rules($talk['brief'])['skip']))]);
        foreach ($asked as $field) {
            $talk['asks'][$field] = ($talk['asks'][$field] ?? 0) + 1;
        }
        if ($tail) {
            $reply .= ' ' . $tail[0];
            $options = $tail[1];
            $talk['step'] = $tail[2] === 'look' ? null : $tail[2];
        }
        $options = $options ?: SiteTalkOwn::waiting($talk);
        $set = array_diff_key(is_array($answer['set'] ?? null) ? $answer['set'] : [], $lost);
        $talk['messages'][] = ['role' => 'assistant', 'text' => $reply, 'raw' => ['kind' => $talk['brief']['kind'], 'set' => (object)$set, 'reply' => $reply], 'options' => $options, 'ask' => $asked] + ($tail ? ['own' => $tail[2]] : []);
    }

    /** The answer without what the model must not show: an address nobody has given, words about a site of his that is being opened, one more question after he has finished. */
    private static function cleaned(?array $answer, array $talk, string $last, array $known, string $consent): ?array
    {
        if (!is_string($answer['reply'] ?? null)) {
            return $answer;
        }
        $answer['reply'] = SiteTalkOwn::calm(SiteTalkDirect::made(SiteTalkDirect::clean($answer['reply'], $known, $consent), $last), $talk, $last);
        // He has finished and everything is there: what the model asks beside the good words is left out, no second call for it.
        if (($talk['brief']['decide'] || ($answer['decide'] ?? null) === true) && !SiteTalkRules::missing($talk['brief']) && mb_strlen($closed = SiteTalkDirect::closed($answer['reply'])) >= 20) {
            $answer['reply'] = $closed;
        }
        foreach (['options', 'ideas'] as $list) {
            is_array($answer[$list] ?? null) && $answer[$list] = array_values(array_filter($answer[$list], static fn($one): bool => !is_string($one) || (SiteTalkDirect::clean($one, $known, '') === $one && !SiteTalkDirect::byHand($one, ''))));
        }
        return $answer;
    }

    /** The answer to a question of his when no answer of the model could be shown: what in them is of use, or the program's own. '' — he has not asked of anything. */
    private static function direct(array $talk, array $told, string $last, string $terms): string
    {
        $kinds = SiteTalkDirect::kinds($last);
        if (!$kinds && (!str_contains($last, '?') || SiteTalkSense::asksAboutSite($last) || SiteTalkRules::asksMaker($last) || SiteTalkRules::asksWho($last) || SiteTalkDirect::asksData($last))) {
            // Who he is and who makes the site is said by the program anyway.
            return '';
        }
        foreach (array_reverse($told) as $reply) {
            $saved = SiteTalkDirect::saved($reply, $last, self::subject($talk['brief']), $terms);
            if ($saved !== '' && SiteTalkDirect::answered($kinds, $saved, $terms)) {
                return $saved;
            }
        }
        return SiteTalkDirect::words($kinds, $terms);
    }

    /** What the site is about, in his words: a name of a model may be the subject of it. */
    private static function subject(array $brief): string
    {
        $about = $brief['fields'];
        return implode(' ', array_map(static fn(string $f): string => is_string($about[$f]['v'] ?? null) ? $about[$f]['v'] : '', ['about.what', 'about.name'])) . ' ' . implode(' ', array_column($about['content.facts']['v'] ?? [], 'title'));
    }

    /**
     * The person has told something the answer says nothing of: the model is reminded once, his words are erased with the talk and nobody will find them later.
     * It may be no fact at all, so whatever comes of it, the first answer is good enough.
     */
    private static function reminded(array &$talk, string $system, array $messages, array $heard, array $answer, array $turn, array $untold, string $terms, array $known, string $consent): array
    {
        $good = $talk;
        $messages[] = ['role' => 'assistant', 'text' => SiteTalkRules::json($answer)];
        $messages[] = ['role' => 'user', 'text' => SiteTalkRules::json(['program' => 'Человек это рассказал, а в set этого нет: «' . implode('», «', array_slice($untold, 0, 5)) . '». Что из этого факт о его деле — запиши в content.facts его словами, каждый отдельной строкой. Просьба о самом сайте, что показать или чего пока не писать, — не факт: её место в pages.ideas или pages.refused. Остальное не записывай. Дай весь ответ заново.'])];
        try {
            [$again, $unheard, $spoke, , $strange] = self::ask($system, $messages, $heard, $talk['brief'], $terms);
            $again = self::cleaned($again, $talk, (string)end($heard), $known, $consent);
            $next = $again === null ? [] : self::take($talk, $again, $unheard, $spoke, (string)end($heard), $terms, $strange);
            if ($next && empty($next['hard']) && empty($next['soft']) && empty($next['cut'])) {
                return [$again, $next];
            }
        } catch (TalkDown $e) {
            // The answer there is already is not lost by it.
        }
        $talk = $good;
        return [$answer, $turn];
    }

    /**
     * Facts are added, never replaced: the model sends only the new ones, and one that is lost is a scene the site will not have. A line that says the same and
     * more takes the place of the former one. The whole list sent again — its order, the strongest first.
     */
    public static function facts(?array $was, $value): array
    {
        $new = SiteBrief::value('content.facts', $value);
        $words = static fn(array $i): array => preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($i['title'] . ' ' . ($i['text'] ?? '')), $m) ? array_unique($m[0]) : [];
        $covers = static fn(array $more, array $less): bool => !array_diff($words($less), $words($more));
        $left = array_filter($was ?? [], static fn(array $old): bool => !array_filter($new, static fn(array $n): bool => $covers($n, $old)));
        $list = $left ? $was : [];
        foreach ($new as $n) {
            foreach ($list as $i => $old) {
                if ($covers($old, $n)) {
                    continue 2;
                }
                if ($covers($n, $old)) {
                    $list[$i] = $n;
                    continue 2;
                }
            }
            $list[] = $n;
        }
        return array_slice($list, 0, SiteBrief::ITEMS);
    }

    /**
     * A fact that says nothing but what a service, goods, the address, the hours or a contact says already is no fact: the site would tell it twice. Everything of the
     * fact has to be in one such line, whatever the case and the way the price is written; a word more — and it stays.
     */
    private static function distinct(array $brief): array
    {
        $facts = $brief['fields']['content.facts']['v'] ?? null;
        if (!is_array($facts)) {
            return $brief;
        }
        $words = static function (string $text): array {
            $text = (string)preg_replace('/(?<=\d)[\s\x{A0}\x{202F}](?=\d{3}(?!\d))/u', '', mb_strtolower(str_replace('ё', 'е', $text)));
            preg_match_all('/\d+|\p{L}+/u', $text, $m);
            // Words that only join the rest: «мы работаем с 8 до 20» is the hours.
            $own = array_filter($m[0], static fn(string $w): bool => !preg_match('/^(\p{L}|мы|на|до|по|за|от|из|наш\p{L}*|руб\p{L}*|цена|цены|стоит|стоят|стоимость|адрес|телефон|почта|связь|звоните|пишите|часы|работаем|открыты|открыто|находимся|расположены|каждый|день|дня|ежедневно|утра|вечера)$/u', $w));
            return array_unique(array_map(static fn(string $w): string => mb_strlen($w) > 3 && !ctype_digit($w) ? mb_substr($w, 0, max(3, mb_strlen($w) - 2)) : $w, $own));
        };
        // «Занимаюсь микроэлектроникой», «компания „Контур“»: what the site is about and whose it is have lines of their own. Only a fact that says that and nothing else, not every one that shares a word.
        $plain = static function (string $text): array {
            preg_match_all('/\d+|\p{L}{3,}/u', mb_strtolower(str_replace('ё', 'е', $text)), $m);
            return array_values(array_unique(array_filter($m[0], static fn(string $w): bool => !preg_match('/^(мы|наш\p{L}*|мо[йяе]\p{L}*|это|занима\p{L}*|компани\p{L}*|фирм\p{L}*|организаци\p{L}*|предприяти\p{L}*|называ\p{L}*|работа\p{L}*|дела\p{L}*|для|сфер\p{L}*|област\p{L}*|направлени\p{L}*|деятельност\p{L}*|ооо|как)$/u', $w))));
        };
        $alike = static function (string $a, string $b): bool {
            $n = min(mb_strlen($a), mb_strlen($b));
            return $a === $b || ($n >= 4 && mb_substr($a, 0, max(4, $n - 2)) === mb_substr($b, 0, max(4, $n - 2)));
        };
        $about = $plain(implode(' ', array_filter([$brief['fields']['about.what']['v'] ?? null, $brief['fields']['about.name']['v'] ?? null], 'is_string')));
        $facts = array_values(array_filter($facts, static function (array $fact) use ($plain, $alike, $about): bool {
            $said = $plain($fact['title'] . ' ' . ($fact['text'] ?? ''));
            $new = array_filter($said, static fn(string $w): bool => !array_filter($about, static fn(string $o): bool => $alike($w, $o)));
            return $new || !$about || (count($said) > 2 && count($said) < 0.75 * count($about));
        }));
        $lines = [];
        foreach (['content.services', 'content.goods'] as $field) {
            foreach (is_array($brief['fields'][$field]['v'] ?? null) ? $brief['fields'][$field]['v'] : [] as $item) {
                $lines[] = $words(implode(' ', array_filter([$item['title'], $item['text'] ?? '', $item['price'] ?? ''])));
            }
        }
        foreach (['contact.address', 'contact.hours', 'contact.phone', 'contact.email', 'contact.messenger'] as $field) {
            is_string($brief['fields'][$field]['v'] ?? null) && $lines[] = $words($brief['fields'][$field]['v']);
        }
        $left = array_values(array_filter($facts, static function (array $fact) use ($words, $lines): bool {
            $said = $words($fact['title'] . ' ' . ($fact['text'] ?? ''));
            return !$said || !array_filter($lines, static fn(array $line): bool => !array_diff($said, $line));
        }));
        if ($left) {
            $brief['fields']['content.facts']['v'] = $left;
        } else {
            unset($brief['fields']['content.facts']);
        }
        return $brief;
    }

    /**
     * What of one answer is taken into the brief. hard — it cannot be shown at all; soft — words for the model of what is wrong; lost — fields
     * that were not taken: [field => why]; ask — what the reply asks of.
     */
    private static function take(array &$talk, array $answer, array $unheard, bool $spoke, string $last, string $terms, array $strange = []): array
    {
        $reply = $answer['reply'] ?? null;
        if (!is_string($reply) || trim($reply) === '' || mb_strlen($reply) > 1500 || !mb_check_encoding($reply, 'UTF-8')) {
            return ['hard' => 'В reply нужен текст человеку, до 1500 знаков.', 'lost' => []];
        }
        if (SiteContacts::unknown($reply, $talk['marks'])) {
            return ['hard' => 'В reply метка, которой не было в словах человека.', 'lost' => []];
        }
        if (SiteTalkRules::leaked($reply)) {
            return ['hard' => 'Правила и служебные слова человеку не говори.', 'lost' => []];
        }
        $brief = $talk['brief'];
        $was = $brief;
        $kind = $answer['kind'] ?? null;
        if (is_string($kind) && in_array($kind, SiteKinds::codes(), true) && ($kind !== $brief['kind'] || $kind === SiteKinds::OTHER)) {
            [$brief] = SiteBrief::merge($brief, ['kind' => $kind, 'words' => is_string($answer['words'] ?? null) && !SiteContacts::unknown($answer['words'], $talk['marks']) ? $answer['words'] : '']);
        }
        $lost = [];
        $part = false;
        $forget = array_filter(is_array($answer['forget'] ?? null) ? $answer['forget'] : [], 'is_string');
        if ($forget && isset($brief['fields']['content.facts']['v'])) {
            $left = array_values(array_filter($brief['fields']['content.facts']['v'], static fn(array $i): bool => !in_array($i['title'], array_map('trim', $forget), true)));
            [$brief] = SiteBrief::merge($brief, $left ? ['set' => [['field' => 'content.facts', 'value' => $left, 'from' => 'said']]] : ['clear' => ['content.facts']]);
        }
        // The two fields of the scheme for one thing: here it is always a line of the facts.
        $sent = is_array($answer['set'] ?? null) ? $answer['set'] : [];
        if (is_string($sent['about.different'] ?? null)) {
            $facts = $sent['content.facts'] ?? [];
            $sent['content.facts'] = array_merge(is_array($facts) ? array_values($facts) : [$facts], [$sent['about.different']]);
        }
        foreach ($unheard as $field => $figures) {
            in_array($field, SiteTalkRules::FIELDS, true) && $lost[$field] = 'этого нет в словах человека' . ($figures ? ' (' . implode(', ', $figures) . ')' : '');
        }
        foreach ($sent as $field => $value) {
            // A field there is not is left out in silence: nothing is lost by it.
            if (!in_array($field, SiteTalkRules::FIELDS, true)) {
                continue;
            }
            if (isset(SiteContacts::TYPES[$field]) ? !SiteContacts::fits($field, $value, $talk['marks']) : SiteContacts::unknown($value, $talk['marks'])) {
                $lost[$field] = 'нужна метка, которая есть в словах человека';
                continue;
            }
            try {
                $value = $field === 'content.facts' ? self::facts($brief['fields'][$field]['v'] ?? null, $value) : $value;
                if ($field === 'look.moves') {
                    $value = SiteTalkLooks::moves($talk, $brief, $value, array_column(array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'user'), 'text'));
                    if ($value === null) {
                        $lost[$field] = 'такого приёма человек не выбирал и не называл';
                        continue;
                    }
                } elseif (in_array($field, ['pages.ideas', 'pages.refused', 'content.faq'], true)) {
                    $less = false;
                    $words = SiteTalkSense::words($talk);
                    if ($field === 'pages.ideas' && ($unnamed = SiteTalkIdeas::unnamed($talk, $last)) !== null) {
                        // He has agreed to it: the words of the reply are as good as his.
                        $words[] = $unnamed;
                        $value = array_map(static fn($v) => is_string($v) ? SiteTalkSaid::gist($v) : $v, (array)$value);
                    }
                    $value = SiteTalkIdeas::own($brief, $field, $value, $words, $less);
                    $part = $part || $less;
                    if ($field === 'pages.ideas' && $value !== null) {
                        // What the site should be like is not what should be on it.
                        $vague = array_values(array_filter(array_diff($value, $brief['fields'][$field]['v'] ?? []), [SiteTalkSaid::class, 'vague']));
                        $brief = SiteTalkSaid::keep($brief, array_values(array_filter($vague, [SiteTalkOffer::class, 'says'])));
                        $value = array_values(array_diff($value, $vague));
                        if (!$value) {
                            continue;
                        }
                    }
                    if ($value === null) {
                        $lost[$field] = 'это не слова человека' . ($field === 'pages.ideas' ? ', твоя идея называется в ideas, а согласие — в agreed' : '');
                        continue;
                    }
                } elseif ($field === 'goal.words' && is_string($value)) {
                    $value = SiteTalkSaid::deed($value);
                } elseif ($field === 'about.name' && is_string($value) && !SiteTalkSaid::name($value, $talk)) {
                    // A gap an employee sees is better than a description in place of a name.
                    continue;
                } elseif ($field === 'look.avoid' && is_string($value) && ($wishes = SiteTalkSaid::wishes($value, SiteTalkSense::words($talk)))) {
                    $brief = SiteTalkSaid::keep($brief, $wishes);
                    continue;
                } elseif ($field === 'look.samples') {
                    $new = SiteTalkLooks::samples($talk, array_filter((array)$value, 'is_string'), $last);
                    if (!$new) {
                        continue;
                    }
                    $value = array_values(array_unique(array_merge($brief['fields'][$field]['v'] ?? [], $new)));
                }
            } catch (BadRequestHttpException $e) {
                $lost[$field] = $e->getMessage();
                continue;
            }
            [$brief, $told] = SiteBrief::merge($brief, ['set' => [['field' => $field, 'value' => $value, 'from' => 'said']]]);
            $told && $lost[$field] = $told[0];
        }
        // Asked again and answered, and it is still not read: his own words are written down, to be looked at. The third time is never asked.
        foreach (array_intersect(array_keys($lost), $talk['again']) as $field) {
            $own = isset(SiteContacts::TYPES[$field]) ? null : self::verbatim($field, $last, $spoke);
            if ($own !== null) {
                $own = $field === 'content.facts' ? self::facts($brief['fields'][$field]['v'] ?? null, $own) : $own;
                [$next, $told] = SiteBrief::merge($brief, ['set' => [['field' => $field, 'value' => $own, 'from' => 'said', 'note' => 'записано вашими словами, проверьте']]]);
                if (!$told) {
                    $brief = $next;
                    unset($lost[$field]);
                }
            } elseif (($talk['asks'][$field] ?? 0) >= 2) {
                unset($lost[$field]);
            }
        }
        foreach (is_array($answer['none'] ?? null) ? $answer['none'] : [] as $field) {
            if (in_array($field, SiteTalkRules::FIELDS, true) && !isset($brief['fields'][$field])) {
                [$brief] = SiteBrief::merge($brief, ['set' => [['field' => $field, 'value' => null, 'from' => 'said']]]);
            }
        }
        if (($answer['decide'] ?? null) === true) {
            $brief['decide'] = true;
        }
        [$brief, $ideas] = SiteTalkIdeas::answered($talk, $brief, $answer, $last);
        $brief = self::distinct($brief);
        $brief = SiteTalkOwn::kind($brief, !empty($talk['kindSaid']));
        $labelled = SiteTalkFiles::label($talk, $brief, $answer['files'] ?? null);
        $talk['brief'] = $brief;
        $ask = array_slice(array_values(array_intersect(SiteTalkRules::FIELDS, array_filter(is_array($answer['ask'] ?? null) ? $answer['ask'] : [], 'is_string'))), 0, 2);
        $subject = self::subject($brief);
        $before = array_column(array_filter($talk['messages'], static fn(array $m): bool => $m['role'] === 'assistant'), 'text');
        $soft = array_merge($ideas, array_filter([SiteTalkRules::betrayed($reply, $subject), SiteTalkRules::promised($reply, $terms, $before, $last)]));
        foreach ($lost as $field => $why) {
            $soft[] = $field . ' не записано: ' . $why . '. Человек этого не говорил — убери из set и из reply. Сказал неясно — не пиши, что записано, а переспроси только об этом и назови поле в ask.';
        }
        $missing = SiteTalkRules::missing($brief);
        if ($missing && (!empty($answer['done']) || preg_match('/(всё|все|собран\p{L}*|достаточно)[^.!?]{0,30}(собран|достаточно|готово|провер(ь|ьте|ить)(?!\p{L}))/ui', $reply))) {
            $soft[] = 'Ещё не собрано: ' . implode('; ', array_column($missing, 'why')) . '. Не говори, что всё готово.';
        }
        // His question to us is not one of his thing: «Стоимость тортов называете вы сами» is no answer.
        if (($kinds = SiteTalkDirect::kinds($last)) && !SiteTalkDirect::answered($kinds, $reply, $terms)) {
            $soft[] = 'Ты не ответил на его вопрос. ' . SiteTalkDirect::hint($last, $terms);
        }
        if ($brief['decide'] && !$missing && SiteTalkDirect::closed($reply) !== trim($reply)) {
            $soft[] = 'Человек закончил: вопросов и новых идей больше нет. Подытожь двумя фразами и предложи нажать «Создать сайт».';
        }
        $soft = array_merge($soft, SiteTalkSense::troubles($talk, $reply, $ask, SiteTalkLooks::begins($talk, $answer['look'] ?? null, $last)));
        if (substr_count($reply, '?') > 2) {
            $soft[] = 'Не больше двух вопросов.';
        }
        if (preg_match('/(?<!\p{L})(запис[аы]|отмети|отмече|сохрани|внес)/ui', $reply) && $brief['fields'] === $was['fields'] && $brief['kind'] === $was['kind'] && $brief['decide'] === $was['decide'] && empty($talk['kept']) && !$labelled) {
            $soft[] = 'В reply сказано, что записано, а в set ничего нового нет. Запиши сказанное или убери эти слова.';
        }
        $talk['kept'] = $brief['fields'] !== $was['fields'] || $brief['kind'] !== $was['kind'];
        // Sentence by sentence: what has not been written down, and figures nobody has named.
        $cut = array_fill_keys(SiteTalkSaid::untrue($talk, $brief, $reply), 'В reply сказано, что записано то, чего в списке нет. Не говори так: запиши это в set словами человека или убери.');
        foreach ($strange as $one) {
            // The executor has read the whole answer; what the program has left out of it already is nobody's trouble.
            if (is_string($one['said'] ?? null) && is_array($one['figures'] ?? null) && str_contains($reply, trim($one['said']))) {
                $cut[trim($one['said'])] = 'В reply числа, которых никто не называл: ' . implode(', ', array_filter($one['figures'], 'is_string')) . '. Убери их.';
            }
        }
        return ['soft' => $soft, 'lost' => $lost, 'ask' => $ask, 'cut' => $cut, 'part' => $part];
    }

    /** The last message as the value of the field; null — there is nothing of the field in it. */
    private static function verbatim(string $field, string $last, bool $spoke)
    {
        $last = trim($last);
        if ($last === '' || (!$spoke && in_array($field, ['contact.hours', 'content.date', 'content.program', 'content.goods', 'content.services'], true))) {
            return null;
        }
        return str_starts_with($field, 'content.') && $field !== 'content.date' ? [['title' => mb_substr($last, 0, 200)] + (mb_strlen($last) > 200 ? ['text' => mb_substr($last, 0, 1500)] : [])] : mb_substr($last, 0, 200);
    }

    /** The program's own words after two answers it could not take. @return array{0:string,1:string[]} the reply, the fields it asks of */
    private static function own(array $talk, array $lost, bool $begins, bool $kept = false): array
    {
        $rules = $talk['brief']['kind'] === null ? [] : SiteBrief::rules($talk['brief'])['skip'];
        $fields = array_slice(array_values(array_filter(array_keys($lost), static fn(string $f): bool => isset(SiteTalkRules::EXAMPLES[$f]) && !in_array($f, $rules, true) && ($talk['asks'][$f] ?? 0) < 2)), 0, 2);
        $ways = [];
        if ($fields) {
            $ways[] = ['Уточните, пожалуйста. ' . implode(' ', array_unique(array_map(static fn(string $f): string => (string)SiteTalkRules::question($f), $fields))), $fields];
        }
        $words = SiteTalkSense::words($talk);
        if (SiteTalkSense::asksAboutSite((string)end($words)) && ($talk['samples'] || SiteTalkLooks::links(implode("\n", $words))) && !$begins && !SiteTalkOwn::unclear($talk, (string)end($words)) && !array_filter($talk['samples'], static fn(array $s): bool => $s['state'] === 'done')) {
            $ways[] = !SiteTalkLooks::looking($talk) && $talk['samples'] ? ['Самого сайта мы так и не видели, поэтому о его цветах и стиле не скажем. Опишите его словами, и мы это учтём.', []] : (SiteTalkLooks::looking($talk) ? ['Сайт ещё открывается. Как только посмотрим, расскажем, что увидели.', []] : ['Самого сайта мы не видели. Расскажите, пожалуйста, что в нём нравится: цвета, настроение, какой-то приём?', ['look.moves']]);
        }
        foreach (SiteTalkSense::asksAboutSite((string)end($words)) ? array_reverse($talk['samples']) : [] as $s) {
            if ($s['state'] === 'done' && !empty($s['about'])) {
                $ways[] = ['На ' . $s['host'] . ': ' . implode('; ', array_map(static fn(string $k): string => $k . ' — ' . $s['about'][$k], array_intersect(['цвета', 'фон', 'заголовки'], array_keys($s['about'])))) . '.', []];
                break;
            }
        }
        $early = SiteTalkSense::early($talk);
        if ($talk['brief']['decide'] && !$fields && array_filter(SiteTalkRules::missing($talk['brief']), static fn(array $m): bool => (bool)array_intersect($m['fields'], array_keys(SiteContacts::TYPES)))) {
            $ways = [['Хорошо, на этом остановимся. Остался только контакт: телефон или почта, чтобы мы могли прислать ссылку на сайт. А потом нажмите «Создать сайт».', []]];
        }
        foreach (SiteTalkRules::missing($talk['brief']) as $m) {
            if ($m['fields'] === ['kind']) {
                $ways[] = ['Расскажите, пожалуйста, для чего нужен сайт: о вас, о компании, о заведении, магазин или событие?', []];
            } elseif (max(array_map(static fn(string $f): int => $talk['asks'][$f] ?? 0, $m['fields'])) < 2 && !($early && SiteTalkSense::asksContact('', $m['fields']))) {
                $ways[] = [SiteTalkRules::question($m['fields'][0]) ?? 'Для сайта ещё нужно: ' . $m['why'] . '.', [$m['fields'][0]]];
            }
        }
        $begins && !$fields && $ways = [];
        if (!SiteTalkRules::told($talk['brief']) && !$talk['brief']['decide']) {
            $ways[] = ['Расскажите подробнее о вашем деле: чем вы отличаетесь от других?', ['content.facts']];
            $ways[] = ['А каким вы хотите видеть сайт: есть логотип, фирменные цвета, настроение?', ['look.colors']];
        }
        $ways[] = ['Проверьте, что получилось. Строку можно поправить прямо в списке. Потом нажмите «Создать сайт», и мы его создадим.', []];
        // Not the words he has just read, and nothing he has been asked of a moment ago.
        $before = null;
        foreach ($talk['messages'] as $m) {
            $m['role'] === 'assistant' && $before = $m;
        }
        foreach ($ways as $way) {
            if ($before === null || ($way[0] !== $before['text'] && !SiteTalkSense::same($way[0], $before['text']) && (!$way[1] || $way[1] === $fields || !array_intersect($way[1], $before['ask'] ?? [])))) {
                break;
            }
        }
        // Not a name of a field: he is told his words are there, and the talk goes on.
        return [($kept && !$fields ? 'Это записали вашими словами. ' : '') . $way[0], $way[1]];
    }

    /** One call to the executor. @return array{0:?array,1:array,2:bool,3:string[]} the answer, or null for one that is no good; the unheard fields; is there a number in the last words; what they tell and neither the brief nor the answer has */
    public static function ask(string $system, array $messages, array $heard, array $brief, ?string $told = null): array
    {
        $body = ['version' => 1, 'system' => $system, 'messages' => $messages, 'heard' => $heard, 'known' => SiteTalkRules::json(array_column($brief['fields'], 'v'))] + ($told !== null ? ['told' => $told] : []);
        // Two letters of Russian are about a token; the most it may cost is set aside before the call and put right after it.
        $most = self::cost(['input' => (int)(mb_strlen(SiteTalkRules::json($body)) / 2), 'cached' => 0, 'output' => (int)self::setting('output')]);
        if (!self::reserve($most)) {
            throw new TalkDown('cost');
        }
        [$status, $answer] = ExecutorClient::json('POST', '/talk', $body, [], self::WAIT);
        $reason = $status === 200 ? null : ($answer['reason'] ?? ($status === 0 ? 'engine' : 'old'));
        $usage = is_array($answer['usage'] ?? null) ? array_map('intval', $answer['usage'] + ['input' => 0, 'cached' => 0, 'output' => 0]) : null;
        // Nobody knows what a call without an answer has cost: the reserve stays. A call that has not been made costs nothing.
        $real = $usage ? self::cost($usage) : (in_array($reason, ['busy', 'draining', 'key', 'balance', 'limit', 'old', 'request'], true) ? 0 : $most);
        self::count(['spent' => $real - $most] + ($usage ? ['tokens_input' => $usage['input'], 'tokens_cached' => $usage['cached'], 'tokens_output' => $usage['output']] : []));
        if ($reason === 'answer') {
            return [null, [], false, [], []];
        }
        if ($reason === 'busy' || $reason === 'draining') {
            throw new TalkDown('busy');
        }
        if ($reason !== null || !is_array($answer['answer'] ?? null)) {
            self::failed((string)($reason ?? 'answer'));
            throw new TalkDown('engine');
        }
        (int)self::switched()['failures'] > 0 && Yii::$app->db->createCommand()->update(self::SWITCH, ['failures' => 0], ['id' => 1])->execute();
        return [$answer['answer'], is_array($answer['unheard'] ?? null) ? $answer['unheard'] : [], !empty($answer['spoke']), is_array($answer['untold'] ?? null) ? $answer['untold'] : [], is_array($answer['strange'] ?? null) ? array_filter($answer['strange'], 'is_array') : []];
    }

    /** No money, no key, an executor without the talk — at once, anything else the third time in a row: for five minutes the form is opened without waiting. */
    private static function failed(string $reason): void
    {
        $reason = preg_match('/^[a-z-]{1,20}$/D', $reason) ? $reason : 'engine';
        Yii::error('SkeekS Сайт: помощник не отвечает, причина «' . $reason . '».', self::class);
        Yii::$app->db->createCommand()->update(self::SWITCH, ['failures' => new Expression('[[failures]] + 1'), 'pause_reason' => $reason,
            'pause_until' => in_array($reason, ['balance', 'key', 'old'], true) ? time() + self::PAUSE : new Expression('CASE WHEN [[failures]] >= 3 THEN :t ELSE [[pause_until]] END', [':t' => time() + self::PAUSE])], ['id' => 1])->execute();
    }

    // ---------- the money and the numbers ----------

    /** Millionths of a dollar, up. */
    public static function cost(array $usage): int
    {
        $price = (array)(Clients::params()['siteTalk']['price'] ?? []) + self::PRICE;
        return (int)ceil($usage['input'] * $price['input'] + $usage['cached'] * $price['cached'] + $usage['output'] * $price['output']);
    }

    private static function budget(): int
    {
        return (int)round(self::setting('dayCost') * 1000000);
    }

    private static function today(): string
    {
        return UnitAccount::format('Y-m-d', time());
    }

    private static function spent(): int
    {
        return (int)(new Query())->from(self::DAY)->where(['day' => self::today()])->select('spent')->scalar();
    }

    /** By one statement: two calls at once do not both take the last of the day. */
    public static function reserve(int $cost): bool
    {
        self::count([]);
        return (bool)Yii::$app->db->createCommand('UPDATE ' . self::DAY . ' SET [[spent]] = [[spent]] + :c WHERE [[day]] = :d AND [[spent]] + :c2 <= :b', [':c' => $cost, ':c2' => $cost, ':d' => self::today(), ':b' => self::budget()])->execute();
    }

    public static function count(array $numbers): void
    {
        $columns = array_map(static fn(int $n): Expression => new Expression('0'), $numbers);
        Yii::$app->db->createCommand()->upsert(self::DAY, ['day' => self::today()] + $columns, false)->execute();
        if ($numbers) {
            $set = [];
            foreach ($numbers as $name => $n) {
                $set[$name] = new Expression('[[' . $name . ']] + (' . (int)$n . ')');
            }
            Yii::$app->db->createCommand()->update(self::DAY, $set, ['day' => self::today()])->execute();
        }
    }

    /** Days with something in them, the last first. */
    public static function days(int $count = 14): array
    {
        return self::installed() ? (new Query())->from(self::DAY)->where(['>', 'day', UnitAccount::format('Y-m-d', time() - $count * 86400)])->orderBy(['day' => SORT_DESC])->all() : [];
    }

    // ---------- the page ----------

    /** The card of the brief with the real contacts. */
    private static function rows(array $talk): array
    {
        return SiteContacts::showAll(SiteBrief::card($talk['brief']), $talk['marks']);
    }

    private static function view(array $row, array $talk, string $key): array
    {
        if ($row['state'] !== 'talk') {
            // A brief sent before this version has nothing more to tell.
            $after = self::after($row, $key);
            return ['state' => $row['state']] + ($after ? SiteTalkAfter::view($after) + ['until' => (int)$row['sent_at'] + self::KEEP] : []);
        }
        $brief = $talk['brief'];
        $files = SiteTalkFiles::of($row, $key);
        $missing = SiteTalkRules::missing($brief);
        $last = $talk['messages'] ? end($talk['messages']) : null;
        // A question the person has just been asked is still open: the list must not come instead of his answer.
        $asked = static fn(string $field): int => ($talk['asks'][$field] ?? 0) - (in_array($field, $last['ask'] ?? [], true) ? 1 : 0);
        $has = static fn(string $field): bool => isset($brief['fields'][$field]) || $asked($field) > 0;
        $tired = $missing && !array_filter($missing, static fn(array $m): bool => $m['fields'] === ['kind'] || max(array_map($asked, $m['fields'])) < 2);
        return ['state' => 'talk',
            'messages' => array_map(static fn(array $m): array => ['role' => $m['role'], 'text' => SiteContacts::show($m['text'], $talk['marks'])] + (isset($m['sample']) ? ['sample' => $m['sample']] : []) + (($names = array_column(array_intersect_key($files, array_flip($m['files'] ?? [])), 'name')) ? ['files' => $names] : []), $talk['messages']),
            'files' => SiteTalkFiles::view($files, $talk), 'offer' => SiteTalkOffer::of($brief),
            'options' => $last['options'] ?? [],
            'rows' => array_values(array_filter(self::rows($talk), static fn(array $r): bool => $r['by'] !== 'chosen')),
            'missing' => array_column($missing, 'why'), 'ready' => !$missing,
            // Nothing more to ask, or no use in asking again: the list is shown by itself.
            'finish' => !$missing && !SiteTalkLooks::looking($talk) && !in_array('look.moves', $last['ask'] ?? [], true) && !isset($last['own']) && ($brief['decide'] || (!SiteTalkIdeas::topics($talk) && $last !== null && !str_contains($last['text'], '?'))), 'stuck' => $tired,
            'samples' => SiteTalkLooks::view($talk), 'looking' => SiteTalkLooks::looking($talk),
            'left' => max(0, (int)self::setting('messages') - (int)$row['said']),
            'phone' => SiteContacts::first($brief, 'contact.phone', $talk['marks']), 'email' => SiteContacts::first($brief, 'contact.email', $talk['marks']),
            'until' => (int)$row['created_at'] + self::KEEP];
    }

    private static function words($value, int $length, string $refusal, bool $lines = false): string
    {
        try {
            return ClientRequests::text($value, $length, $lines);
        } catch (BadRequestHttpException $e) {
            throw new BadRequestHttpException($refusal);
        }
    }
}
