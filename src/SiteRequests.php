<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadEmail;
use skeeks\cms\models\CmsLeadPhone;
use skeeks\cms\models\CmsUser;
use skeeks\cms\services\CmsLeadService;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\TooManyRequestsHttpException;
use yii\web\UnauthorizedHttpException;

/**
 * A request of a guest from the site with the chat: he has described the site he wants and left his name and phone (platform-plan
 * hosting/skeeks-site.md, stage С1). ClientRequests is the same for a signed-in person; the deal is made by the same service of inbound
 * requests. There is no person here, so the site itself is told: by the number and the secret it signs people in with (ClientSite).
 * The operation only makes a deal and reads nothing.
 *
 * The phone is a contact of the deal, as in every public form: it is the only way to answer a guest.
 *
 *     'cmsAi' => ['client' => ['siteRequests' => [
 *         'perVisitor' => 5,     // of one address in a day
 *         'perPhone' => 3,       // with one phone in a day
 *         'perDay' => 100,       // of all in a day
 *         'executor' => null,    // the responsible employee; none, or one who does not work with deals — the queue «Входящие заявки»
 *     ]]]
 */
final class SiteRequests
{
    public const PER_VISITOR = 5;
    public const PER_PHONE = 3;
    public const PER_DAY = 100;
    public const TEXT = 3000;

    private const REF = 'skeeks-site:';
    private const LOCK = 'cms-ai-site-request';
    private const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /** `Authorization: Basic` with the number and the secret of the site's client; anything else is 401. */
    public static function authorize(?string $authorization): void
    {
        $pair = preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/iD', (string)$authorization, $m) ? explode(':', (string)base64_decode($m[1], true), 2) : [];
        $client = count($pair) === 2 ? ClientSite::client($pair[0]) : null;
        if (!$client || !(int)$client->is_active || !$client->validateSecret($pair[1])) {
            throw new UnauthorizedHttpException('Заявка не принята.');
        }
    }

    /**
     * $data: `key` — the site's key of this request, a repeat makes nothing; `visitor` — a hash of the visitor's address made by the site,
     * the address itself is not sent; `text` — the site he wants; `name`, `phone`; `consent` — [accepted: true, document, version];
     * `page` — the address of the page, `utm` — its marks; both optional.
     *
     * $brief — of a talk with the assistant (SiteTalk): `rows` of the card, `missing`, `data` by the scheme of SiteBrief, `text` — words of the
     * person when there is something the brief has not, `consent` to the talk. Then a mail is enough instead of a phone, and the limits of an
     * address and the same words are the talk's own.
     *
     * $user — the person who has signed in to send it: the deal is his, its contacts are the confirmed ones of his account. What he has typed is a line of
     * the text, never a contact (ClientRequests tells why), and is asked for only when the account has nothing to answer to.
     *
     * @return CmsLead|null the new deal; null — the request is here already
     */
    public static function create(array $data, ?array $brief = null, ?CmsUser $user = null): ?CmsLead
    {
        $key = $data['key'] ?? null;
        $visitor = $data['visitor'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key) || !is_string($visitor) || !preg_match('/^[0-9a-f]{16,64}$/D', $visitor)) {
            throw new BadRequestHttpException('Некорректная заявка.');
        }
        $consent = ClientRequests::consent($data['consent'] ?? null);
        $text = $brief !== null ? $brief['text'] : self::words($data['text'] ?? '', self::TEXT, 'Описание сайта слишком длинное: оставьте до ' . self::TEXT . ' знаков.', true);
        if ($brief === null && mb_strlen($text) < 3) {
            throw new BadRequestHttpException('Напишите хотя бы пару слов о сайте.');
        }
        $name = self::words($data['name'] ?? '', 100, 'Слишком длинное имя.');
        $own = $user ? self::contactsOf((int)$user->id) : null;
        if ($own && ($own['phones'] || $own['emails'])) {
            unset($data['phone'], $data['email']);
        }
        if ($name === '' && $user) {
            $name = mb_substr(self::nameOf($user), 0, 100);
        }
        if ($name === '') {
            throw new BadRequestHttpException('Напишите, как к вам обращаться.');
        }
        $phone = new CmsLeadPhone(['value' => self::words($data['phone'] ?? '', 40, 'Проверьте номер телефона.')]);
        $email = new CmsLeadEmail(['value' => $brief !== null ? self::words($data['email'] ?? '', 120, 'Проверьте адрес почты.') : '']);
        $has = $own && ($own['phones'] || $own['emails']);
        if (!$has && $brief !== null && $phone->value === '' && $email->value === '') {
            throw new BadRequestHttpException('Оставьте телефон или почту, чтобы мы могли ответить.');
        }
        if ((!$has && $phone->value === '' && $email->value === '') || ($phone->value !== '' && !$phone->validate(['value']))) {
            throw new BadRequestHttpException('Проверьте номер телефона.');
        }
        if ($email->value !== '' && !$email->validate(['value'])) {
            throw new BadRequestHttpException('Проверьте адрес почты.');
        }
        [$page, $utm] = self::origin($data);

        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 10)', [':n' => self::LOCK])->queryScalar()) {
            throw new ConflictHttpException('Не получилось отправить заявку. Повторите через минуту.');
        }
        if ($brief !== null) {
            $brief = self::fitted($brief);
            $text = $brief['text'];
        }
        try {
            // The visitor may have come from another address the second time: the key alone tells the repeat.
            $today = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', time()));
            if (self::sent()->andWhere(['like', 'l.source_ref', '%:' . strtr($key, ['_' => '\_']), false])->exists()) {
                return null;
            }
            $by = $phone->value !== '' ? $phone : $email;
            $samePhone = $user ? self::sent()->andWhere(['l.cms_user_id' => (int)$user->id])->andWhere(['>=', 'l.created_at', $today]) : self::sent()->innerJoin(['p' => $by::tableName()], 'p.cms_lead_id = l.id')->andWhere(['p.value' => $by->value])->andWhere(['>=', 'l.created_at', $today]);
            // The page opened anew has another key, but the same words with the same phone are the same request.
            foreach ($brief !== null ? [] : (clone $samePhone)->select('l.source_data')->column() as $source) {
                if ((json_decode((string)$source, true)['text'] ?? null) === $text) {
                    return null;
                }
            }
            $config = (array)(Clients::params()['siteRequests'] ?? []);
            $limit = static fn(string $name, int $default): int => is_numeric($config[$name] ?? null) ? max(0, (int)$config[$name]) : $default;
            if ((int)(clone $samePhone)->count() >= $limit('perPhone', self::PER_PHONE)
                || ($brief === null && (int)self::sent($visitor . ':')->andWhere(['>=', 'l.created_at', $today])->count() >= $limit('perVisitor', self::PER_VISITOR))) {
                throw new TooManyRequestsHttpException('Ваши заявки уже у нас, мы ответим. Новую можно отправить завтра.');
            }
            if ((int)self::sent()->andWhere(['>=', 'l.created_at', $today])->count() >= $limit('perDay', self::PER_DAY)) {
                Yii::warning('SkeekS Сайт: the daily limit of requests is reached.', self::class);
                throw new TooManyRequestsHttpException('Сегодня заявок слишком много. Отправьте, пожалуйста, завтра.');
            }
            return (new CmsLeadService())->createFromSource([
                'source_type' => CmsLead::SOURCE_API, 'source_name' => 'SkeekS Сайт', 'source_ref' => self::REF . $visitor . ':' . $key, 'source_url' => $page !== '' ? $page : null,
                'name' => 'SkeekS Сайт: ' . $name,
                'description' => ($brief !== null ? self::brief($brief) : "Человек описал сайт:\n" . $text) . ($user ? "\n\nОтправил, войдя в свою учётную запись" . ($has ? ': телефон и почта — из неё.' : '. Подтверждённых контактов в ней нет, для ответа указал: ' . trim($phone->value . ' ' . $email->value)) : '') . "\n\nСогласие на обработку данных: " . UnitAccount::format('d.m.Y H:i', $consent['at']) . ', версия «' . $consent['version'] . '», документ ' . $consent['document'],
                'source_data' => ['kind' => 'site', 'text' => $text, 'name' => $name, 'phone' => $phone->value, 'user_id' => $user ? (int)$user->id : null, 'consent' => $consent, 'utm' => $utm] + ($brief !== null ? ['email' => $email->value, 'talk_consent' => $brief['consent'], 'brief' => $brief['data']] + (empty($brief['files']) ? [] : ['files' => $brief['files']]) : []),
                'executor_id' => ClientRequests::executor($config['executor'] ?? null),
                'phones' => $user ? $own['phones'] : ($phone->value !== '' ? [['value' => $phone->value, 'name' => $name]] : []),
                'emails' => $user ? $own['emails'] : ($email->value !== '' ? [['value' => $email->value, 'name' => $name]] : []),
            ] + ($user ? ['cms_user_id' => (int)$user->id] : []));
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
    }

    /** Confirmed contacts of the account. @return array{phones:string[],emails:string[]} */
    public static function contactsOf(int $user): array
    {
        return ['phones' => ClientRequests::contacts('{{%cms_user_phone}}', $user, CmsLeadPhone::class), 'emails' => ClientRequests::contacts('{{%cms_user_email}}', $user, CmsLeadEmail::class)];
    }

    /** What the person calls himself; '' — he has not told, and a phone in place of a name is not a name. */
    public static function nameOf(CmsUser $user): string
    {
        return trim((string)preg_replace('/\p{C}+/u', ' ', $user->first_name . ' ' . $user->last_name));
    }

    /** The deal of a brief from this page. */
    public static function is(CmsLead $lead): bool
    {
        return (string)$lead->source_type === CmsLead::SOURCE_API && str_starts_with((string)$lead->source_ref, self::REF);
    }

    /** The address of the page and its marks, whatever has come. @return array{0:string,1:array<string,string>} */
    public static function origin(array $data): array
    {
        $page = self::words($data['page'] ?? '', 1000, 'Некорректная заявка.');
        $page = preg_match('~^https?://[^\s<>"\'\\\\]+$~D', $page) ? $page : '';
        $utm = [];
        foreach (self::UTM as $mark) {
            $value = is_array($data['utm'] ?? null) ? ($data['utm'][$mark] ?? null) : null;
            if (is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '') {
                $utm[$mark] = mb_substr((string)preg_replace('/\p{C}+/u', ' ', trim($value)), 0, 255);
            }
        }
        return [$page, $utm];
    }

    /**
     * Both columns of a deal (description, source_data) hold 64 KB, and a longer one is no deal at all: the long parts of the lists give way first, then the words of the person. Room is left
     * for the consents, the marks and the names.
     */
    private static function fitted(array $brief): array
    {
        $room = 58000;
        $size = static fn(array $b): int => max(strlen(self::brief(['text' => ''] + $b)), strlen((string)json_encode($b['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        foreach ([1500, 600, 200, 0] as $limit) {
            // What is long in the lists is his words once more: some room is always left for the story itself.
            if ($size($brief) + min(16000, 2 * strlen($brief['text'])) <= $room) {
                break;
            }
            foreach ($brief['data']['fields'] as &$f) {
                is_array($f['v'] ?? null) && $f['v'] = array_map(static fn($i) => is_array($i) && isset($i['text']) ? ($limit ? ['text' => mb_strimwidth($i['text'], 0, $limit, '…')] + $i : array_diff_key($i, ['text' => 1])) : $i, $f['v']);
            }
            unset($f);
            $brief['rows'] = array_map(static fn(array $r): array => ['value' => mb_strimwidth($r['value'], 0, max(2000, $limit * 4), '…')] + $r, $brief['rows']);
        }
        $left = max(0, $room - $size($brief));
        // The same words in JSON: a new line and a quote take two bytes.
        while ($brief['text'] !== '' && strlen((string)json_encode($brief['text'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $left) {
            $brief['text'] = $left < 400 ? '' : rtrim(mb_substr($brief['text'], 0, (int)(mb_strlen($brief['text']) * 0.9))) . '…';
        }
        return $brief;
    }

    /** The brief of a talk for an employee: the lines of the card, then what is not there and the words of the person. */
    private static function brief(array $brief): string
    {
        $lines = array_map(static fn(array $row): string => $row['title'] . (isset($row['note']) ? ' (' . $row['note'] . ')' : '') . ': ' . (str_contains($row['value'], "\n") ? "\n— " . str_replace("\n", "\n— ", $row['value']) : $row['value']), $brief['rows']);
        return ($brief['missing'] ? 'Разговор с ИИ-помощником не закончен. Не хватает: ' . implode('; ', $brief['missing']) . '.' : 'Бриф сайта, собран в разговоре с ИИ-помощником.')
            . ($lines ? "\n\n" . implode("\n", $lines) : '') . (empty($brief['files']) ? '' : "\n\nФайлы — в ленте сделки. " . SiteTalkFiles::words($brief['files']) . '.') . ($brief['text'] !== '' ? "\n\nСлова человека:\n" . $brief['text'] : '') . self::agreed($brief['consent'] ?? null);
    }

    /** How the consent to the talk was given: a talk begun before it was told has none. */
    private static function agreed(?array $consent): string
    {
        return isset($consent['version'], $consent['at']) ? "\n\nСогласие на разговор: " . (($consent['way'] ?? 'check') === 'send' ? 'отправкой сообщения' : 'галочкой') . ', ' . UnitAccount::format('d.m.Y H:i', (int)$consent['at']) . ', редакция ' . $consent['version'] . '.' : '';
    }

    /** ClientRequests::text() with words of its own for a refusal. */
    private static function words($value, int $length, string $refusal, bool $lines = false): string
    {
        try {
            return ClientRequests::text($value, $length, $lines);
        } catch (BadRequestHttpException $e) {
            throw new BadRequestHttpException($refusal);
        }
    }

    private static function sent(string $of = ''): Query
    {
        return (new Query())->from(['l' => CmsLead::tableName()])->where(['l.source_type' => CmsLead::SOURCE_API])->andWhere(['like', 'l.source_ref', self::REF . $of . '%', false]);
    }
}
