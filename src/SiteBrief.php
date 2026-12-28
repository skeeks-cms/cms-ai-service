<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\HttpException;

/**
 * The brief of a project's site (docs/site-brief.md): data by a scheme that the assistant gathers in the talk, not a text. It belongs to the
 * project, lives through chats and edits and is the base of the site: the model lays out by it, the check of the executor compares with it.
 *
 *     data: {kind, words, fields: {"contact.phone": {v, from, k, note?}}, asked: [fields], decide, look: {hero, fonts, …}, former: [looks], state, off: [rules]}
 *
 * from — said (the person's words, his files, the contacts of his site), seen (a sample he has named) or chosen; a weaker one never takes the
 * place of a stronger. k — the kind of site it was given for: what is out of place for another kind is hidden, never lost. That the person has
 * really said it is checked by the executor, who has his words and files; here its report is taken in and the rules are applied.
 *
 * The first half is pure (a guest's brief of skeeks-site.ru has no project), the second keeps the brief: who may change the project may change
 * it. Nothing of it goes beyond the chats of its project.
 */
final class SiteBrief
{
    public const TABLE = '{{%cms_ai_site_brief}}';
    public const FROM = ['chosen' => 1, 'seen' => 2, 'said' => 3];
    /** A deleted project without files in the trash: its brief is kept this long, for the way back. */
    private const KEEP_DAYS = 30;
    public const ITEMS = 60;
    private const ITEM = ['title' => 200, 'text' => 1500, 'price' => 60, 'year' => 40, 'role' => 160, 'place' => 200, 'time' => 60, 'source' => 200, 'file' => 300, 'link' => 500];
    private const HIDDEN_MARKS = '/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    public const ACTIONS = ['write' => 'написать', 'call' => 'позвонить', 'book' => 'записаться', 'come' => 'прийти', 'request' => 'оставить заявку', 'order' => 'заказать', 'answer' => 'ответить на приглашение', 'look' => 'посмотреть'];
    /** Values the program changes all over a made site at once (skeeks-ai-runner, site_replace): what the site was made with is kept beside a newer one until it is changed there. */
    private const PLACED = ['contact.phone', 'contact.email', 'contact.address', 'contact.hours', 'contact.messenger'];
    /** Rules of the check the person has put aside by his word. */
    public const RULES = ['fonts', 'motion', 'hero', 'heading', 'own', 'scenes'];
    /** «Нет» written in place of a value: there is none. */
    private const NONE = '/^\s*(?:нет|нету|не\s+(?:надо|нужн\S*|будет|указыва\S*)|отсутству\S*|без\s+(?:телефона|почты|адреса|часов|мессенджера|имени|названия|логотипа)|[-–—]+)\s*[.!]?\s*$/iu';
    /** More of them would be a pile of stripes: the rest is told where it belongs (also). */
    private const SCENES = 5;

    /** field => [title for the card, kind of the value, limit or the list of values]; personal ones are seen by everybody on the site. */
    private const FIELDS = [
        'about.what' => ['О чём', 'text', 600], 'about.name' => ['Имя или название', 'text', 200], 'about.audience' => ['Для кого', 'text', 400], 'about.different' => ['Чем отличается', 'text', 600],
        'goal.action' => ['Главное действие', 'one', self::ACTIONS], 'goal.words' => ['Главное действие', 'text', 200],
        'contact.phone' => ['Телефон', 'text', 60], 'contact.email' => ['Почта', 'text', 120], 'contact.messenger' => ['Мессенджер', 'text', 200], 'contact.address' => ['Адрес', 'text', 300], 'contact.hours' => ['Часы', 'text', 300],
        'content.experience' => ['Опыт', 'items'], 'content.skills' => ['Навыки', 'items'], 'content.education' => ['Образование', 'items'], 'content.works' => ['Работы', 'items'],
        'content.services' => ['Услуги', 'items'], 'content.goods' => ['Товары и меню', 'items'], 'content.program' => ['Программа', 'items'], 'content.date' => ['Дата', 'text', 200],
        'content.reviews' => ['Отзывы', 'items'], 'content.faq' => ['Вопросы', 'items'], 'content.facts' => ['Факты', 'items'],
        'logo' => ['Логотип', 'one', ['file' => 'есть файл', 'mark' => 'сделать знак', 'type' => 'название шрифтом']], 'logo.file' => ['Файл логотипа', 'text', 300],
        'photos' => ['Фото', 'one', ['own' => 'свои', 'make' => 'создать', 'none' => 'без картинок']],
        'look.drawing' => ['Рисунок', 'one', ['yes' => 'простая графика', 'none' => 'без рисунка']], 'pages.drawing' => ['Что нарисовать', 'text', 200], 'look.manner' => ['Манера картинок', 'one', null],
        'look.tone' => ['Светлый или тёмный', 'one', ['light' => 'светлый', 'dark' => 'тёмный']], 'look.colors' => ['Цвета', 'text', 200],
        'look.hue' => ['Направление цвета', 'one', ['neutral' => 'нейтральный', 'green' => 'зелёный', 'blue' => 'синий', 'red' => 'красный', 'yellow' => 'жёлтый', 'orange' => 'оранжевый', 'violet' => 'фиолетовый']],
        'look.mood' => ['Настроение', 'many', ['calm' => 'спокойное', 'loud' => 'громкое', 'strict' => 'строгое', 'warm' => 'тёплое', 'classic' => 'классическое', 'tech' => 'техничное', 'playful' => 'игривое', 'fresh' => 'свежее']],
        'look.density' => ['Плотность', 'one', ['airy' => 'много воздуха', 'dense' => 'плотно']], 'look.avoid' => ['Чего не хочется', 'text', 300], 'look.samples' => ['Образцы', 'list', 300], 'look.moves' => ['Приёмы образцов', 'list', 200], 'pages.current' => ['Нынешний сайт', 'text', 300],
        'look.font' => ['Шрифт', 'text', 200], 'pages.list' => ['Страницы', 'list', 80], 'pages.own' => ['Свой приём', 'text', 400], 'pages.heading' => ['Мысль заголовка', 'text', 300], 'pages.drop' => ['Старые разделы', 'list', 80],
        // Agreed upon in a talk or said by himself: wishes for the build, not facts to stand on.
        'pages.ideas' => ['Идеи для сайта', 'list', 300], 'pages.refused' => ['Не нужно на сайте', 'list', 300],
        // Words of a talk no field has taken, as they were said.
        'pages.said' => ['Сказано дополнительно', 'list', 300],
        'shop.needs' => ['Нужно магазину', 'many', null], 'shop.showcase' => ['Витрина без корзины', 'one', ['yes' => 'подходит']],
    ];
    /** «field» of the card for the answer to the questions of a build (save). */
    public const ANSWERS = 'answers';
    /** …and for the choice of an employee, how strong the site is made (SiteLevel). */
    public const LEVEL = 'level';
    /** «field» of the card: the style chosen while the build waits (style). */
    public const STYLE = 'style';
    public const KIND_STYLE = 'cms-ai.build.style';
    /** …and for «Хватит»: no more rounds of polish, the last good state stays. */
    public const ENOUGH = 'enough';
    private const PERSONAL = ['contact.phone', 'contact.email', 'contact.messenger', 'contact.address', 'photos'];
    /** What may come from a sample: values of closed lists only, so nothing written on a stranger's page gets into the brief. */
    private const SEEN = ['look.tone', 'look.hue', 'look.mood', 'look.density'];
    /** The order of the card, the first ones are always there when they are needed. */
    private const CARD = ['about.what', 'about.name', 'content.date', 'contact.address', 'contact.hours', 'contact.phone', 'contact.email', 'contact.messenger', 'goal.action', 'content.experience', 'content.works', 'content.services',
        'content.goods', 'content.program', 'photos', 'look.manner', 'look.drawing', 'look.mood', 'look.avoid', 'logo', 'look.colors', 'look.font', 'pages.list', 'pages.own', 'pages.drop'];

    // ---------- the scheme ----------

    public static function title(string $field): string
    {
        return mb_strtolower(self::FIELDS[$field][0] ?? $field);
    }

    /** [title, kind of the value, limit or list]; needs of a shop are listed in SiteKinds. */
    private static function field(string $field): ?array
    {
        return !isset(self::FIELDS[$field]) ? null : ($field === 'shop.needs' ? [2 => SiteKinds::beyond()] : ($field === 'look.manner' ? [2 => SiteLook::manners()] : [])) + self::FIELDS[$field] + [2 => null];
    }

    /** Every field in words: its name and what may be written there, for a model without the tool (SiteTalkRules). @return array<string, string> */
    public static function describe(): array
    {
        $result = [];
        foreach (self::fields() as $field) {
            [$title, $type, $more] = self::field($field);
            $list = is_array($more) ? implode(', ', array_map(static fn($k, $v) => $k . ' (' . $v . ')', array_keys($more), $more)) : '';
            $result[$field] = $title . match ($type) {
                'one' => ': одно из ' . $list,
                'many' => ': список из ' . $list,
                'list' => ': список строк',
                'items' => ': список {title, ещё можно ' . implode(', ', array_slice(array_keys(self::ITEM), 1)) . '}',
                default => ', до ' . $more . ' знаков',
            };
        }
        return $result;
    }

    /** @return string[] */
    public static function fields(): array
    {
        return array_keys(self::FIELDS);
    }

    public static function blank(): array
    {
        return ['kind' => null, 'words' => '', 'needs' => [], 'skips' => [], 'fields' => [], 'asked' => [], 'decide' => false, 'look' => null, 'former' => [], 'state' => 'talk', 'off' => [], 'plain' => false, 'built' => false];
    }

    /** A value by the scheme, or an exception with words for the one who has sent it. */
    public static function value(string $field, $value)
    {
        [$title, $type, $more] = self::field($field) ?? throw new BadRequestHttpException('Нет поля «' . $field . '». Поля: ' . implode(', ', self::fields()) . '.');
        $wrong = static fn(string $why): BadRequestHttpException => new BadRequestHttpException($field . ' («' . $title . '»): ' . $why);
        $text = static function ($v, int $limit) use ($wrong): string {
            $v = is_int($v) || is_float($v) ? (string)$v : $v;
            if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || trim($v) === '') {
                throw $wrong('нужен непустой текст.');
            }
            $v = trim((string)preg_replace(self::HIDDEN_MARKS, '', str_replace("\r\n", "\n", $v)));
            if (mb_strlen($v) > $limit) {
                throw $wrong('не длиннее ' . $limit . ' знаков.');
            }
            return $v;
        };
        switch ($type) {
            case 'text':
                return $text($value, $more);
            case 'one':
                return is_string($value) && isset($more[$value]) ? $value : throw $wrong('одно из: ' . implode(', ', array_keys($more)) . '.');
            case 'many':
                $value = is_string($value) ? [$value] : $value;
                return is_array($value) && $value && !array_filter($value, static fn($v) => !is_string($v) || !isset($more[$v])) ? array_values(array_unique($value)) : throw $wrong('список из: ' . implode(', ', array_keys($more)) . '.');
            case 'list':
                $value = is_string($value) ? [$value] : $value;
                $value = is_array($value) && $value && count($value) <= 20 ? array_values(array_map(static fn($v) => $text($v, $more), $value)) : throw $wrong('список до 20 строк.');
                if ($field === 'pages.list') {
                    // The card is read by a person: names of pages, not their addresses.
                    $value = array_map(static fn(string $v) => $v === '/' ? 'Главная' : ($v[0] === '/' ? throw $wrong('названия страниц, а не адреса: «Контакты», а не /contacts.') : $v), $value);
                }
                return $value;
        }
        if (!is_array($value) || !$value || count($value) > self::ITEMS || !array_is_list($value)) {
            throw $wrong('список от 1 до ' . self::ITEMS . ' строк.');
        }
        return array_map(static function ($item) use ($text, $wrong): array {
            $item = is_string($item) ? ['title' => $item] : $item;
            if (!is_array($item) || !isset($item['title'])) {
                throw $wrong('у каждой строки — title, ещё можно ' . implode(', ', array_slice(array_keys(self::ITEM), 1)) . '.');
            }
            $kept = [];
            foreach (self::ITEM as $key => $limit) {
                if (isset($item[$key]) && $item[$key] !== '') {
                    $kept[$key] = $text($item[$key], $limit);
                }
            }
            return $kept;
        }, $value);
    }

    /**
     * Changes put into the brief: kind, words, needs, skips; set — [{field, value, from, note?}], value null of `said` — the person says there is none;
     * clear — [fields]; ask — fields the assistant asks for now; decide — «решай сам»; off — rules of the check put aside, on — taken back; again — another look.
     * Returns [the brief, words about what was not taken].
     */
    public static function merge(array $brief, array $change): array
    {
        $told = [];
        $say = static function (callable $do) use (&$told): void {
            try {
                $do();
            } catch (BadRequestHttpException $e) {
                $told[] = $e->getMessage();
            }
        };
        if (isset($change['kind'])) {
            $say(static function () use (&$brief, $change): void {
                if (!in_array($change['kind'], SiteKinds::codes(), true)) {
                    throw new BadRequestHttpException('kind — одно из: ' . implode(', ', SiteKinds::codes()) . '.');
                }
                $brief['kind'] = $change['kind'];
                $brief['words'] = is_string($change['words'] ?? null) ? mb_substr(trim($change['words']), 0, 100) : '';
            });
        }
        foreach (['needs', 'skips'] as $list) {
            if (is_array($change[$list] ?? null)) {
                $brief[$list] = array_values(array_intersect(self::fields(), $change[$list]));
            }
        }
        foreach (is_array($change['set'] ?? null) ? $change['set'] : [] as $one) {
            $say(static function () use (&$brief, $one): void {
                $field = is_array($one) && is_string($one['field'] ?? null) ? $one['field'] : throw new BadRequestHttpException('set — список {field, value, from}.');
                $from = $one['from'] ?? null;
                if (!isset(self::FROM[$from])) {
                    throw new BadRequestHttpException($field . ': from — said, seen или chosen.');
                }
                if ($from === 'seen' && !in_array($field, self::SEEN, true)) {
                    throw new BadRequestHttpException($field . ': с образца берутся только ' . implode(', ', self::SEEN) . '. Чужие тексты, фото, логотип и точные цвета не бери.');
                }
                $was = $brief['fields'][$field] ?? null;
                if ($was && self::FROM[$was['from']] > self::FROM[$from]) {
                    throw new BadRequestHttpException($field . ': уже есть «' . self::show($field, $was['v']) . '» — ' . ($was['from'] === 'said' ? 'так сказал человек' : 'так видно по образцу') . ', это главнее.');
                }
                $none = $from === 'said' && array_key_exists('value', $one) && ($one['value'] === null || self::none($field, $one['value']));
                isset(self::FIELDS[$field]) || self::value($field, null);
                $now = $none ? null : self::value($field, $one['value'] ?? null);
                $on = $was['was'] ?? $was['v'] ?? null;
                $brief['fields'][$field] = ['v' => $now, 'from' => $from, 'k' => $brief['kind']]
                    + (is_string($one['note'] ?? null) && $one['note'] !== '' ? ['note' => mb_substr($one['note'], 0, 200)] : [])
                    + ($brief['built'] && $on !== null && $on !== $now && in_array($field, self::PLACED, true) ? ['was' => $on] : []);
            });
        }
        foreach (is_array($change['clear'] ?? null) ? $change['clear'] : [] as $field) {
            unset($brief['fields'][is_string($field) ? $field : '']);
        }
        if (!empty($change['decide'])) {
            $brief['decide'] = true;
        }
        if (is_array($change['ask'] ?? null)) {
            $asked = array_values(array_intersect(self::fields(), $change['ask']));
            if (count($asked) > 2) {
                $told[] = 'За раз — не больше двух вопросов. Оставь самые нужные.';
            } elseif ($brief['kind'] !== null && ($odd = array_intersect($asked, self::rules($brief)['skip']))) {
                $told[] = 'Для такого сайта не спрашивай: ' . implode(', ', array_map([self::class, 'title'], $odd)) . '.';
            } else {
                $brief['asked'] = array_values(array_unique(array_merge($brief['asked'], $asked)));
            }
        }
        foreach (['off' => true, 'on' => false] as $key => $put) {
            if (is_array($change[$key] ?? null)) {
                $rules = array_intersect(self::RULES, $change[$key]);
                $brief['off'] = array_values($put ? array_unique(array_merge($brief['off'], $rules)) : array_diff($brief['off'], $rules));
            }
        }
        if (!empty($change['again']) && $brief['look']) {
            $brief['former'][] = $brief['look'];
            $brief['former'] = array_slice($brief['former'], -5);
            [$brief['look'], $brief['art']] = [null, null];
        }
        return [$brief, array_values(array_unique($told))];
    }

    private static function none(string $field, $value): bool
    {
        return is_string($value) && (self::FIELDS[$field][1] ?? '') === 'text' && !str_starts_with($field, 'pages.') && preg_match(self::NONE, $value) === 1;
    }

    /**
     * What the person has told of his thing alone, the strongest first: [{id, fact, scene}]. The first of them is the main scene of the site, the next ones are smaller (side), the
     * rest has no section of its own (null) but is told where it belongs. The id is of the words, so it outlives a change of another line.
     */
    public static function scenes(array $brief): array
    {
        $now = self::current($brief);
        $facts = array_map(static fn(array $i): string => trim($i['title'] . (isset($i['text']) ? '. ' . $i['text'] : '')), $now['content.facts']['v'] ?? []);
        isset($now['about.different']['v']) && $facts[] = $now['about.different']['v'];
        return array_map(static fn(string $fact, int $i): array => ['id' => 'f' . substr(sha1($fact), 0, 5), 'fact' => $fact, 'scene' => $i === 0 ? 'main' : ($i < self::SCENES ? 'side' : null)], $facts = array_values(array_unique($facts)), array_keys($facts));
    }

    public static function rules(array $brief): array
    {
        return SiteKinds::of($brief['kind'] ?? SiteKinds::OTHER, $brief['needs'], $brief['skips']);
    }

    /** Given for another kind and out of place for this one: kept, but neither shown nor put on the site. */
    public static function hidden(array $brief, string $field): bool
    {
        $f = $brief['fields'][$field] ?? null;
        return $f !== null && $brief['kind'] !== null && $f['k'] !== $brief['kind'] && in_array($field, self::rules($brief)['skip'], true);
    }

    /** Fields in force: field => [v, from, …]; those the person has said there is none of have v null. */
    public static function current(array $brief): array
    {
        return array_filter($brief['fields'], static fn(string $field) => !self::hidden($brief, $field), ARRAY_FILTER_USE_KEY);
    }

    /**
     * What is not there: blocking — the site is not made without it, [{fields, why, asked}]; absent — made without it and told in the end;
     * useful — worth asking, if there is still a question to spare.
     */
    public static function missing(array $brief): array
    {
        $result = ['blocking' => [], 'absent' => [], 'useful' => []];
        if ($brief['kind'] === null) {
            return ['blocking' => [['fields' => ['kind'], 'why' => 'что это за сайт', 'asked' => false]]] + $result;
        }
        $now = self::current($brief);
        $rules = self::rules($brief);
        foreach ($rules['need'] as [$fields, $level, $why]) {
            $have = array_filter($fields, static fn(string $f) => ($now[$f]['v'] ?? null) !== null);
            if ($have) {
                continue;
            }
            $asked = (bool)array_intersect($fields, $brief['asked']);
            // «Нет» said by the person himself: enough for everything but what the site cannot be without.
            $denied = (bool)array_filter($fields, static fn(string $f) => array_key_exists($f, $now) && $now[$f]['v'] === null);
            $passed = $level !== 'must' && ($denied || ($level === 'ask' && $asked));
            $result[$passed ? 'absent' : 'blocking'][] = ['fields' => $fields, 'why' => $why, 'asked' => $asked];
        }
        if (($now['shop.showcase']['v'] ?? null) !== 'yes' && ($needs = self::platform($brief))) {
            $result['blocking'][] = ['fields' => ['shop.showcase'], 'why' => 'нужны ' . implode(', ', array_map(static fn($n) => $n === 'many' ? 'больше ' . self::goods($brief) . ' товаров' : SiteKinds::beyond()[$n], $needs))
                . ': этого на быстром сайте нет. Скажи это прямо, посоветуй SkeekS Платформу и спроси, подойдёт ли витрина с заказом по связи', 'asked' => in_array('shop.showcase', $brief['asked'], true)];
        }
        if (!$brief['decide']) {
            $result['useful'] = array_values(array_filter($rules['useful'], static fn(string $f) => !array_key_exists($f, $now) && !in_array($f, $brief['asked'], true)));
        }
        return $result;
    }

    private static function goods(array $brief): int
    {
        return (int)((class_exists(Yii::class, false) && Yii::$app ? Yii::$app->params['cmsAi']['siteShopGoods'] ?? null : null) ?? self::rules($brief)['limit']['goods']);
    }

    /** What the site needs and a quick site has not (SiteKinds, limit). @return string[] */
    public static function platform(array $brief): array
    {
        $limit = self::rules($brief)['limit'] ?? null;
        if ($limit === null) {
            return [];
        }
        $needs = array_values(array_intersect($brief['fields']['shop.needs']['v'] ?? [], array_keys($limit['needs'])));
        if (count($brief['fields']['content.goods']['v'] ?? []) > self::goods($brief)) {
            $needs[] = 'many';
        }
        return array_values(array_unique($needs));
    }

    public static function ready(array $brief): bool
    {
        return !self::missing($brief)['blocking'];
    }

    /** What the look is chosen for (SiteLook::fit). */
    public static function taste(array $brief): array
    {
        $now = self::current($brief);
        $v = static fn(string $f) => $now[$f]['v'] ?? null;
        $way = self::pictures($brief);
        return ['kind' => $brief['kind'], 'photos' => $way === 'made' || $v('photos') === 'own', 'made' => $way === 'made', 'food' => self::tasty($now), 'fixed' => $way === 'made' && $v('look.manner') !== null ? ['manner' => $v('look.manner')] : [], 'own' => $v('photos') === 'own', 'drawing' => $way === 'drawn', 'tone' => $v('look.tone') ?? '', 'hue' => $v('look.hue') ?? '', 'moods' => $v('look.mood') ?? [], 'subject' => self::subject($now)];
    }

    /** What the site is about (SiteLook::subject): first by what the person has called his thing, then by its name, by what he makes and sells, by his facts. */
    private static function subject(array $now): string
    {
        $titles = static fn(string $f): string => implode('; ', array_column($now[$f]['v'] ?? [], 'title'));
        return SiteLook::subject(array_filter([$now['about.what']['v'] ?? '', $now['about.name']['v'] ?? '', $titles('content.services') . '; ' . $titles('content.goods'), $titles('content.works') . '; ' . $titles('content.skills'), $titles('content.facts')]));
    }

    /** Food, drink or a material one wants to touch: such a site is best shown by a photo (SiteLook, food). */
    private static function tasty(array $now): bool
    {
        $text = ($now['about.what']['v'] ?? '') . ' ' . implode(' ', array_column(array_merge($now['content.goods']['v'] ?? [], $now['content.services']['v'] ?? []), 'title'));
        return (bool)preg_match('/(?<!\\pL)(кофе|кафе|чай(?!к)|чая|чаю|хлеб|пекар|пекл|булоч|выпеч|кондитер|десерт|торт|пирог|шоколад|сыр|вин[оа](?!\\pL)|пив[оа]|ресторан|бистро|кухн[яи]|еда|еды|блюд|меню|мясо|рыб[аны]|мёд|мед(?!\\pL)|фрукт|овощ|ягод|зерн|специ[ия]|столяр|дерев(?!н)|камен|камн|керамик|гончар|глин|кож[аи]|ткан|шерст|войлок|вяза|шить|металл|кузн|стекл|свеч|мыл[оа]|цвет[ыо][вчк]?|флорист)/iu', str_replace('Ё', 'ё', $text));
    }

    /**
     * Where the pictures of the site come from besides his own photos: made — by the generator, whatever is not refused; drawn — by the code of the page: he wants plain graphics,
     * or the generator cannot work now (plain); null — neither: «без картинок», or an absence of both.
     */
    public static function pictures(array $brief): ?string
    {
        $now = self::current($brief);
        [$photos, $drawing] = [$now['photos']['v'] ?? null, $now['look.drawing']['v'] ?? null];
        if ($drawing === 'yes') {
            return 'drawn';
        }
        if ($photos === 'none') {
            return null;
        }
        return empty($brief['plain']) ? 'made' : ($drawing === 'none' || $photos === 'own' ? null : 'drawn');
    }

    /** Would the assistant make the pictures in a manner of its own: there is something to choose from (SiteLevel::styled). */
    public static function styleOpen(array $brief): bool
    {
        $now = self::current($brief);
        if (self::pictures($brief) !== 'made' || ($now['photos']['v'] ?? null) === 'own' || isset($now['look.manner']['v'])) {
            return false;
        }
        foreach (['look.tone', 'look.hue', 'look.mood', 'look.density'] as $field) {
            if (($now[$field]['from'] ?? null) === 'seen') {
                return false;
            }
        }
        return true;
    }

    /** The guard of the generator, not a number for the person: how many pictures one run may make for a site; params cmsAi.sitePictures. */
    private static function pictureLimit(array $brief): int
    {
        $value = class_exists(Yii::class, false) && Yii::$app ? Yii::$app->params['cmsAi']['sitePictures'] ?? null : null;
        $limit = is_numeric($value) ? max(0, min(30, (int)$value)) : 16;
        // His own photos come first: made ones only where there is nothing.
        return (self::current($brief)['photos']['v'] ?? null) === 'own' ? min($limit, 2) : $limit;
    }

    public static function show(string $field, $value): string
    {
        [, $type, $more] = self::field($field);
        if ($value === null) {
            return 'нет';
        }
        return match ($type) {
            'one' => $more[$value] ?? $value,
            'many' => implode(', ', array_map(static fn($v) => $more[$v] ?? $v, $value)),
            'list' => implode(in_array($field, ['pages.ideas', 'pages.refused', 'pages.said'], true) ? "\n" : ', ', $value),
            'items' => implode("\n", array_map(static fn(array $i) => self::line($field, $i), $value)),
            default => $value,
        };
    }

    /** One entry as a person looks for it: a programme by the time, experience by the years and the place, works by the year and the part in them, the rest by the price. */
    private static function line(string $field, array $i): string
    {
        $join = static fn(string $with, array $parts): string => implode($with, array_filter($parts, static fn($v) => ($v ?? '') !== ''));
        return match ($field) {
            'content.program' => $join(' — ', [$i['time'] ?? null, $join(', ', [$i['title'], $i['place'] ?? null])]),
            'content.experience', 'content.education' => $join(' — ', [$i['year'] ?? null, $join(', ', [$i['title'], $i['role'] ?? null, $i['place'] ?? null])]),
            'content.works' => $join(', ', [$i['title'], $i['role'] ?? null, $i['year'] ?? null]),
            'content.faq' => $join(' — ', [$i['title'], mb_strimwidth($i['text'] ?? '', 0, 300, '…')]),
            'content.reviews' => $join(' — ', [$i['title'], mb_strimwidth($i['text'] ?? '', 0, 120, '…')]),
            default => $join(' — ', [$i['title'], $i['price'] ?? null]),
        };
    }

    /**
     * Rows of the card: field, title, value, by (said, seen, chosen), open — everybody will see it, note — worth checking, edit — text, one or null,
     * options. What is needed and absent is a row without a value.
     */
    public static function card(array $brief): array
    {
        if ($brief['kind'] === null) {
            return [];
        }
        $rules = self::rules($brief);
        $now = self::current($brief);
        $kinds = [];
        foreach (SiteKinds::codes() as $code) {
            $kinds[$code] = SiteKinds::of($code)['title'];
        }
        $rows = [['field' => 'kind', 'title' => 'Сайт', 'value' => $brief['kind'] === SiteKinds::OTHER && $brief['words'] !== '' ? $brief['words'] : $rules['title'], 'by' => 'said', 'edit' => 'one', 'now' => $brief['kind'], 'options' => $kinds]];
        $missing = array_merge(self::missing($brief)['blocking'], self::missing($brief)['absent']);
        foreach (array_unique([...self::CARD, ...array_keys(array_filter($now, static fn(array $f, string $n): bool => $f['from'] !== 'chosen' && ($n !== 'pages.drawing' || !isset($brief['look']['drawing'])), ARRAY_FILTER_USE_BOTH))]) as $field) {
            [$title, $type, $more] = self::field($field);
            if ($field === 'goal.action' && isset($now['goal.words']['v'])) {
                // The same thing in his own words is the next line.
                continue;
            }
            $f = $now[$field] ?? null;
            if ($f !== null && $f['v'] === null && !array_filter($missing, static fn(array $m) => in_array($field, $m['fields'], true))) {
                // «Нет» about something the site can do without is no line of the card.
                continue;
            }
            if ($field === 'look.drawing' && isset($brief['look']['drawing'])) {
                // One line for all of it: what is drawn and how, and the person may do without.
                $rows[] = ['field' => $field, 'title' => $title, 'value' => implode(' — ', array_filter([$now['pages.drawing']['v'] ?? null, SiteLook::title('drawing', $brief['look']['drawing'])])), 'by' => $f['from'] ?? 'chosen', 'edit' => 'one', 'now' => 'yes', 'options' => $more];
                continue;
            }
            if ($field === 'look.moves' && isset($now['look.samples']['v'])) {
                // One line with the sites they are from.
                continue;
            }
            if ($field === 'look.samples' && isset($f['v'], $now['look.moves']['v'])) {
                $rows[] = ['field' => $field, 'title' => $title, 'value' => self::show($field, $f['v']) . "\nНравится: " . self::show('look.moves', $now['look.moves']['v']), 'by' => $f['from'], 'edit' => null];
                continue;
            }
            if ($field === 'photos' && $f === null && isset($brief['look']['manner'])) {
                $rows[] = ['field' => $field, 'title' => 'Картинки', 'value' => isset($now['look.manner']) ? 'создаст помощник' : 'создаст помощник: ' . ($brief['art']['name'] ?? $brief['art']['technique'] ?? SiteLook::title('manner', $brief['look']['manner'])), 'by' => 'chosen', 'edit' => 'one', 'now' => 'make', 'options' => $more];
                continue;
            }
            if ($f === null) {
                $first = array_filter($missing, static fn(array $m) => $m['fields'][0] === $field);
                if ($first) {
                    $rows[] = ['field' => $field, 'title' => $title, 'value' => null, 'by' => null, 'edit' => $type === 'text' ? 'text' : null];
                } elseif ($field === 'goal.action' && empty($now['goal.words'])) {
                    $rows[] = ['field' => $field, 'title' => $title, 'value' => self::ACTIONS[$rules['action']], 'by' => 'chosen', 'edit' => 'one', 'now' => $rules['action'], 'options' => $more];
                }
                continue;
            }
            $rows[] = ['field' => $field, 'title' => $title, 'value' => self::show($field, $f['v']), 'by' => $f['from'], 'edit' => in_array($type, ['text', 'one'], true) ? $type : null]
                + ($type === 'one' ? ['now' => $f['v'], 'options' => $more] : [])
                + ($rules['open'] && $f['v'] !== null && in_array($field, self::PERSONAL, true) ? ['open' => true] : []) + (isset($f['note']) ? ['note' => $f['note']] : []);
        }
        if ($brief['look']) {
            foreach (['hero' => 'Первый экран', 'palette' => 'Цвет', 'fonts' => 'Шрифты', 'motion' => 'Движение', 'manner' => 'Созданные картинки'] as $axis => $title) {
                if (($axis === 'manner' && (!isset($brief['look'][$axis]) || !isset($now['photos']) || isset($now['look.manner']))) || ($axis === 'fonts' && !empty($now['look.font'])) || ($axis === 'palette' && !empty($now['look.colors'])) || ($axis === 'motion' && in_array('motion', $brief['off'], true))) {
                    continue;
                }
                $rows[] = ['field' => 'look.' . $axis, 'title' => $title, 'value' => $axis === 'manner' && isset($brief['art']) ? $brief['art']['name'] ?? $brief['art']['technique'] : SiteLook::title($axis, $brief['look'][$axis]), 'by' => 'chosen', 'edit' => null];
            }
        }
        return $rows;
    }

    /**
     * How the pictures of the site are made, by the plan of its build (skeeks-ai-runner, art.mjs): kept, so that a picture ordered later is of the same hand. It goes to the executor as it is and into
     * the request for a picture: plain short lines only. null — nothing usable, the ready manner of the look stays.
     */
    private static function art(array $given): ?array
    {
        $art = ['drawn' => ($given['drawn'] ?? true) !== false];
        foreach (['technique', 'texture', 'light', 'palette', 'like', 'avoid', 'why'] as $key) {
            $line = is_string($given[$key] ?? null) ? mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($given[$key]))), 0, 300) : '';
            if ($line === '') {
                return null;
            }
            $art[$key] = $line;
        }
        // Of the three shown to him: its name for the card and the colours of the site that go with it.
        $colors = array_filter(array_intersect_key(is_array($given['colors'] ?? null) ? $given['colors'] : [], ['background' => 1, 'text' => 1, 'accent' => 1]), static fn($c): bool => is_string($c) && preg_match('/^#[0-9a-f]{6}$/iD', $c));
        if (is_string($given['name'] ?? null) && trim($given['name']) !== '' && count($colors) === 3) {
            $art += ['name' => mb_substr(trim(strip_tags($given['name'])), 0, 40), 'colors' => $colors];
        }
        return $art;
    }

    /** What the executor shows (style.mjs): {round, chat, items: [{n, name, feel, file — in the draft of that chat}], choice}: the brief is of the project, the build and its pictures are of one chat; null — nothing usable. */
    private static function styles($given, int $chat): ?array
    {
        $items = [];
        foreach (array_slice(is_array($given['items'] ?? null) ? $given['items'] : [], 0, 3) as $one) {
            if (is_array($one) && is_int($one['n'] ?? null) && $one['n'] >= 1 && $one['n'] <= 3 && is_string($one['name'] ?? null) && preg_match('~^sborka/stil/[a-z0-9-]{1,20}\.(jpg|jpeg|png|webp)$~D', (string)($one['file'] ?? ''))) {
                $items[] = ['n' => $one['n'], 'name' => mb_substr(trim($one['name']), 0, 40), 'feel' => mb_substr(trim((string)($one['feel'] ?? '')), 0, 140), 'file' => $one['file']];
            }
        }
        return $items && is_int($given['round'] ?? null) ? ['round' => $given['round'], 'chat' => $chat, 'items' => $items, 'choice' => null] : null;
    }

    /**
     * The style chosen on the card: {pick: n} | {auto: true} | {more: true} | {words: …}. Kept with the brief and the build goes on by the same button, in one press. From another window or pressed twice — the card
     * has moved on (revision, a run that works): refused, and nothing is drawn anew.
     */
    private static function style(array $chat, int $revision, $value): void
    {
        $project = (int)$chat['ai_project_id'];
        if (!SiteLevel::offered($chat) || !is_array($value)) {
            throw new BadRequestHttpException();
        }
        $words = is_string($value['words'] ?? null) ? trim($value['words']) : '';
        if (array_key_exists('words', $value) && (mb_strlen($words) < 3 || mb_strlen($words) > 600)) {
            throw new BadRequestHttpException('Опишите стиль, до 600 символов.');
        }
        $id = (int)$chat['id'];
        $done = 'Стиль уже выбран, сборка идёт дальше.';
        if (ChatApi::working((int)$chat['id'])) {
            throw new ConflictHttpException($done);
        }
        self::change($project, $revision, static function (array $brief) use ($value, $words, $done, $id): array {
            $shown = ($brief['paused'] ?? null) === 'style' ? $brief['styles'] ?? null : null;
            if ($shown === null || $shown['chat'] !== $id) {
                throw new ConflictHttpException($done);
            }
            $choice = $words !== '' ? ['words' => $words] : (!empty($value['more']) ? ['more' => true] : (!empty($value['auto']) ? ['auto' => true] : ['pick' => is_int($value['pick'] ?? null) ? $value['pick'] : 0]));
            if (isset($choice['pick']) && !in_array($choice['pick'], array_column($shown['items'], 'n'), true)) {
                throw new BadRequestHttpException('Выберите один из показанных стилей.');
            }
            $brief['styles']['choice'] = ['round' => $shown['round']] + $choice;
            return [$brief, []];
        });
        self::build((int)$chat['id'], (int)self::row($project)['revision'], false);
    }

    /** The one who has begun the build is told that it waits for him: the window may be closed. Never in the way of the build. */
    private static function tellStyle(array $chat, int $round): void
    {
        try {
            if (Yii::$app->has('notifications') && Space::of($chat) === null) {
                $project = Projects::row((int)$chat['ai_project_id'])['name'] ?? '';
                Yii::$app->notifications->notify([(int)Yii::$app->user->id], self::KIND_STYLE, ['name' => 'SkeekS AI: выберите стиль картинок для сайта «' . $project . '» — сборка ждёт вас.',
                    'comment' => 'Чат «' . mb_strimwidth((string)$chat['title'], 0, 60, '…') . '», карточка брифа.', 'eventKey' => self::KIND_STYLE . ':' . $chat['id'] . ':' . $round . ':' . (self::row((int)$chat['ai_project_id'])['revision'] ?? 0)]);
            }
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
        }
    }

    /** For the model: what is known, what is not, the rules of the kind and the look when it is chosen. No field that is hidden. */
    public static function forModel(array $brief, string $set = SiteSets::BASE): array
    {
        $free = SiteSets::free($set);
        $free && $brief['look'] = null;
        $missing = self::missing($brief);
        $say = static fn(array $m) => array_map(static fn(array $n) => ['fields' => $n['fields'], 'why' => $n['why']] + ($n['asked'] ? ['asked' => true] : []), $m);
        $rules = $brief['kind'] === null ? null : self::rules($brief);
        return ['kind' => $brief['kind'], 'words' => $brief['words'], 'fields' => array_map(static fn(array $f) => ['value' => $f['v'], 'from' => $f['from']] + (isset($f['note']) ? ['check' => $f['note']] : []) + (isset($f['was']) ? ['was' => $f['was']] : []), self::current($brief)),
            'missing' => $say($missing['blocking']), 'absent' => $say($missing['absent']), 'mayAsk' => $missing['useful'], 'doNotAsk' => $rules['skip'] ?? [], 'ready' => !$missing['blocking'], 'decide' => $brief['decide'], 'off' => $brief['off'], 'state' => $brief['state'],
            'action' => $rules === null ? null : (isset($brief['fields']['goal.words']) ? $brief['fields']['goal.words']['v'] : self::ACTIONS[$brief['fields']['goal.action']['v'] ?? $rules['action']]),
            'act' => $rules === null || isset($brief['fields']['goal.words']) ? null : $brief['fields']['goal.action']['v'] ?? $rules['action'], 'common' => $rules['common'] ?? [],
            'blocks' => $rules['blocks'] ?? null, 'tone' => $rules['tone'] ?? null, 'personal' => $rules['open'] ?? false, 'pictures' => !$brief['look'] ? self::pictures($brief) : (isset($brief['look']['manner']) ? 'made' : (isset($brief['look']['drawing']) ? 'drawn' : null)), 'pictureLimit' => self::pictureLimit($brief), 'scenes' => self::scenes($brief), 'first' => empty($brief['built']), 'look' => $brief['look'] ? SiteLook::words($brief['look']) : ($free && $brief['state'] !== 'talk' ? SiteSets::look(self::pictures($brief), self::current($brief)['look.manner']['v'] ?? null) : null)]
            // The skills of the set choose it: nothing of the program's own choice is here, so nothing of it is asked by the check.
            + ($free ? ['lookBy' => 'skills'] : []) + ['art' => $brief['art'] ?? null, 'styleChoice' => $brief['styles']['choice'] ?? null];
    }

    // ---------- the brief of a project ----------

    /** Is the brief gathered in this chat: an ordinary active project with a site. */
    public static function offered(array $chat): bool
    {
        return MemoryProposal::offered($chat) && ProjectTargets::row((int)$chat['ai_project_id']) !== null;
    }

    /**
     * Which way sites are made here: `brief` — by the brief and frontend-design, `kit` — the former one, by the samples (site_build, site_compose): switched on for the
     * installation (params cmsAi.siteKit = 'kit'), or the assistant has changed this very site before there was a brief — what it has put together is
     * edited the same way. The model never sees both.
     */
    public static function way(int $project): string
    {
        if ((Yii::$app->params['cmsAi']['siteKit'] ?? 'brief') === 'kit') {
            return 'kit';
        }
        $target = ProjectTargets::row($project);
        if (!$target || self::row($project) !== null) {
            return 'brief';
        }
        $made = (new Query())->from(['a' => RunActions::TABLE])->innerJoin(['c' => ChatApi::CHAT], 'c.id = a.chat_id')
            ->where(['c.ai_project_id' => $project, 'a.record' => $target['kind'] . ':' . $target['record_id'], 'a.state' => 'done'])->exists();
        return $made ? 'kit' : 'brief';
    }

    private static function row(int $project, bool $lock = false): ?array
    {
        $row = Yii::$app->db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE ai_project_id = :p' . ($lock ? ' FOR UPDATE' : ''), [':p' => $project])->queryOne();
        if (!$row) {
            return null;
        }
        $data = (json_decode((string)$row['data'], true) ?: []) + self::blank();
        foreach ($data['fields'] as $field => $f) {
            // Written down before «нет» was understood.
            $data['fields'][$field] = $f['from'] === 'said' && self::none((string)$field, $f['v']) ? ['v' => null] + $f : $f;
        }
        return ['data' => $data, 'revision' => (int)$row['revision']];
    }

    public static function get(int $project): array
    {
        return self::row($project)['data'] ?? self::blank();
    }

    /** The brief of a guest becomes that of the project (SiteOrders); one that is there already stays. */
    public static function adopt(int $project, array $brief): void
    {
        self::change($project, null, static fn(array $now): array => [$now === self::blank() ? $brief : $now, []]);
    }

    /** One change under the lock of the project; $revision — of the card the person has seen, null — of the assistant's own. */
    private static function change(int $project, ?int $revision, callable $do): array
    {
        return Yii::$app->db->transaction(static function () use ($project, $revision, $do): array {
            Projects::hold($project);
            $row = self::row($project, true);
            if ($revision !== null && $revision !== ($row['revision'] ?? 0)) {
                throw new ConflictHttpException('Бриф только что изменился. Посмотрите его ещё раз и повторите.');
            }
            [$brief, $told] = $do($row['data'] ?? self::blank());
            $values = ['data' => json_encode($brief, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'revision' => ($row['revision'] ?? 0) + 1, 'updated_by' => (int)Yii::$app->user->id, 'updated_at' => time()];
            $row ? Yii::$app->db->createCommand()->update(self::TABLE, $values, ['ai_project_id' => $project])->execute()
                : Yii::$app->db->createCommand()->insert(self::TABLE, $values + ['ai_project_id' => $project, 'site_id' => (int)Projects::row($project)['site_id']])->execute();
            return [$brief, $told];
        });
    }

    /** The look for a brief that is ready: chosen once, kept until «по-другому» or until the person's word no longer agrees with it. */
    private static function look(int $project, array $brief, bool $pictures = true): array
    {
        $taste = self::taste($brief);
        // A look made before there were pictures, or by an executor that does not know them, stays without: only «по-другому» or his own word gives them.
        $now = self::current($brief);
        if ($brief['look'] ? !array_key_exists('manner', $brief['look']) && ($now['look.drawing']['v'] ?? null) !== 'yes' : !$pictures) {
            $taste = ['photos' => in_array($now['photos']['v'] ?? null, ['own', 'make'], true)] + array_diff_key($taste, ['made' => 1, 'own' => 1, 'drawing' => 1, 'fixed' => 1]);
        }
        // A look already made is good by either rule, with the subject or as before there were any: a word added to the brief does not repaint a site that stands.
        $fit = array_merge_recursive(SiteLook::fit($taste), SiteLook::fit(array_diff_key($taste, ['subject' => 1])));
        $bad = $brief['look'] ? array_filter(SiteLook::AXES, static fn(string $axis) => in_array($axis, ['hero', 'fonts', 'palette', 'motion'], true) && !in_array($brief['look'][$axis], $fit[$axis], true)) : [];
        foreach ($brief['look'] ? ['made' => 'manner', 'drawing' => 'drawing'] : [] as $need => $axis) {
            $has = $brief['look'][$axis] ?? null;
            if (isset($taste[$need]) && ($taste[$need] !== ($has !== null) || ($has !== null && !in_array($has, $fit[$axis], true)))) {
                $bad[$axis] = $axis;
            }
        }
        if (!$brief['look'] || $bad) {
            // What still agrees stays: a word about the colour does not change the first screen.
            $fixed = $brief['look'] ? array_diff_key(array_filter($brief['look'], static fn($v) => $v !== null), array_flip($bad)) : [];
            $brief['look'] = SiteLook::choose((int)Projects::row($project)['site_id'], $project, ['fixed' => $fixed + ($taste['fixed'] ?? [])] + $taste, $brief['former']);
        }
        return $brief;
    }

    // ---------- the executor ----------

    /** Are sites of this chat made by the brief. */
    public static function byBrief(array $chat): bool
    {
        return self::offered($chat) && self::way((int)$chat['ai_project_id']) === 'brief';
    }

    /** agentStart.brief: null — an older executor, no site, or the former way of making. `build` — the run was started by the button of the card. */
    public static function forRun(array $run, array $chat, bool $pictures = true, string $set = SiteSets::BASE, bool $passes = false): ?array
    {
        if (!self::byBrief($chat)) {
            return null;
        }
        $state = json_decode((string)$run['state'], true) ?: [];
        return self::known(self::forModel(self::get((int)$chat['ai_project_id']), $set), $pictures) + ['build' => $state['brief'] ?? null, 'fieldsAll' => self::fields(), 'moodsAll' => SiteLook::MOODS, 'kinds' => SiteKinds::codes(), 'personalKinds' => SiteKinds::personal(), 'button' => SiteBuild::byButton(Space::of($chat))]
            // The site is made in passes (SitePasses). Told for a site already made too: its last pass may have been cut off by a crash.
            + ($passes && Approval::ofRun($run) && SitePasses::on($chat, true, true) ? ['passes' => ['on' => true, 'parallel' => SitePasses::config()['parallel']] + (Space::of($chat) === null ? SiteLevel::forRun(self::get((int)$chat['ai_project_id'])) : [])] : [])
            // Nothing is counted in a build of the studio (SiteLevel).
            + (SiteLevel::offered($chat) ? ['unbounded' => true, 'level' => SiteLevel::chat($chat, self::get((int)$chat['ai_project_id']))] : []);
    }

    /** An executor that knows nothing of the pictures of a site is not told of them: its engine would make what nobody checks. */
    private static function known(array $brief, bool $pictures): array
    {
        if (!$pictures) {
            unset($brief['pictures'], $brief['pictureLimit'], $brief['scenes'], $brief['first'], $brief['look']['manner'], $brief['look']['drawing'], $brief['art']);
        }
        return $brief;
    }

    /**
     * agentBrief: a change gathered by the assistant (merge), `build: true` — the site is going to be made: the look is chosen and nothing is
     * missing, or it is said what is; `pictures` — the executor makes and checks them; `plain` — the generator cannot work now; `made: true` — the site was made; `replaced` — [{field, was, now}] the program has changed on the whole site, `placed` — those of them with nothing of the former value left. Whatever is said by the person is believed to the executor, which has checked it.
     */
    public static function report(array $chat, array $data, string $set = SiteSets::BASE): array
    {
        $project = (int)$chat['ai_project_id'];
        if (!self::byBrief($chat)) {
            throw new BadRequestHttpException();
        }
        if (!array_diff_key($data, ['op' => 1, 'id' => 1, 'run' => 1, 'lease' => 1])) {
            // Nothing to change: the brief as it is now, the person may have corrected the card during the work.
            return ['brief' => self::forModel(self::get($project), $set), 'told' => []];
        }
        $button = SiteBuild::byButton(Space::of($chat));
        [$brief, $told] = self::change($project, null, static function (array $brief) use ($project, $data, $button, $set, $chat): array {
            [$brief, $told] = self::merge($brief, $data);
            if (array_key_exists('paused', $data)) {
                // «Покажи и жди меня»: the pass that comes next; the button of the card goes on from it.
                $brief['paused'] = in_array($data['paused'], ['style', 'first', 'sections', 'review', 'polish'], true) ? $data['paused'] : null;
                // Three first pictures lie in the draft of the chat; the answer to them is forgotten with the pause, the executor has taken it.
                $brief['styles'] = $brief['paused'] === 'style' ? self::styles($data['styles'] ?? null, (int)$chat['id']) : null;
                $brief['paused'] = $brief['paused'] === 'style' && $brief['styles'] === null ? null : $brief['paused'];
            } elseif (!empty($data['build']) || !empty($data['again'])) {
                $brief['paused'] = $brief['styles'] = null;
            }
            if (is_array($data['questions'] ?? null) && isset($data['run'])) {
                // While the site is being made (SitePasses): what would make it stronger. For this run only, nobody waits for the answer.
                $items = array_values(array_filter(array_map(static fn($q): string => is_string($q) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $q)), 0, 200) : '', array_slice($data['questions'], 0, 3))));
                $brief['questions'] = $items ? ['run' => (int)$data['run'], 'items' => $items] : null;
            }
            if (!empty($data['again']) && $brief['state'] === 'made' && $button) {
                // Another site instead of this one: it is built by the button again, and the card tells what it takes.
                [$brief['state'], $brief['built']] = ['talk', true];
            }
            foreach (is_array($data['placed'] ?? null) ? $data['placed'] : [] as $field) {
                if (is_string($field) && isset($brief['fields'][$field])) {
                    unset($brief['fields'][$field]['was']);
                }
            }
            if (is_array($data['replaced'] ?? null) && ($message = (int)(new Query())->from(ChatApi::RUN)->where(['id' => (int)($data['run'] ?? 0)])->select('message_id')->scalar())) {
                // For «Вернуть как было»: the brief goes back with the site.
                foreach (array_slice($data['replaced'], 0, 5) as $one) {
                    if (is_array($one) && in_array($one['field'] ?? null, self::PLACED, true) && is_string($one['was'] ?? null) && is_string($one['now'] ?? null)) {
                        $brief['replaced'][] = ['message' => $message, 'field' => $one['field'], 'was' => mb_substr($one['was'], 0, 300), 'now' => mb_substr($one['now'], 0, 300)];
                    }
                }
                $brief['replaced'] = array_slice($brief['replaced'] ?? [], -20);
            }
            if (is_array($data['art'] ?? null)) {
                $brief['art'] = self::art($data['art']) ?? $brief['art'] ?? null;
            }
            if (isset($data['plain'])) {
                $brief['plain'] = (bool)$data['plain'];
            }
            if (!SiteSets::free($set) && self::ready($brief) && (!empty($data['build']) || !empty($data['again']) || $brief['look'])) {
                $brief = self::look($project, $brief, !empty($data['pictures']));
            }
            if (!empty($data['build']) && self::ready($brief)) {
                $brief['state'] = 'build';
            } elseif (!empty($data['made']) && $brief['state'] === 'build') {
                [$brief['state'], $brief['built']] = ['made', true];
                $brief['fields'] = self::settled($brief['fields']);
            }
            return [$brief, $told];
        });
        // The window takes the card anew by this event.
        ChatApi::event(['chat_id' => $chat['id'], 'id' => (int)($data['run'] ?? 0)] + $data, 'brief', 'Бриф сайта обновлён');
        ($data['paused'] ?? null) === 'style' && ($brief['paused'] ?? null) === 'style' && self::tellStyle($chat, $brief['styles']['round']);
        !empty($data['build']) && $brief['state'] === 'build' && isset($data['run']) && (SitePasses::config() !== null || SiteLevel::offered($chat)) && SitePasses::mark((int)$data['run'], SiteLevel::offered($chat) ? SiteLevel::title($brief, (string)$chat['engine'], (string)($chat['model'] ?? '')) : null);
        return ['brief' => self::known(self::forModel($brief, $set), !empty($data['pictures'])), 'told' => $told];
    }

    // ---------- the window ----------

    /** For the chat: rows, ready, missing — words of what is needed, state, revision, canSave; null — no brief is gathered yet or it is not for this chat. */
    public static function view(array $chat): ?array
    {
        $row = self::offered($chat) ? self::row((int)$chat['ai_project_id']) : null;
        if ($row === null || $row['data']['kind'] === null) {
            return null;
        }
        $can = true;
        try {
            Projects::require((int)$chat['ai_project_id'], Projects::EDIT);
        } catch (HttpException $e) {
            $can = false;
        }
        $missing = self::missing($row['data']);
        return ['rows' => self::card($row['data']), 'ready' => !$missing['blocking'], 'missing' => array_column($missing['blocking'], 'why'), 'state' => $row['data']['state'], 'revision' => $row['revision'], 'canSave' => $can,
            'open' => self::rules($row['data'])['open'], 'price' => $row['data']['state'] === 'made' ? null : SiteBuild::price((int)$chat['ai_project_id'], Space::of($chat)), 'working' => ChatApi::working((int)$chat['id'])]
            + (($row['data']['questions']['run'] ?? 0) && ChatApi::working((int)$chat['id']) && (int)(ChatApi::activeRun((int)$chat['id'])['id'] ?? 0) === (int)$row['data']['questions']['run'] ? ['questions' => $row['data']['questions']['items']] : [])
            + self::waiting($row['data'], (int)$chat['id'])
            + (SiteLevel::offered($chat) && ($row['data']['state'] !== 'made' || !empty($row['data']['paused'])) ? ['level' => SiteLevel::view($chat, $row['data'])] : [])
            // Ready and still being polished: he may say that it is enough, once.
            + ($row['data']['state'] === 'made' && SiteLevel::offered($chat) && ($going = ChatApi::activeRun((int)$chat['id'])) && !Reverts::is($going) && SitePasses::builds($going) && (int)($row['data']['enough'] ?? 0) !== (int)$going['id'] ? ['polishing' => true] : [])
            // Ready: the site may be given to the client from here (SiteHandovers).
            + ($row['data']['state'] === 'made' && ($handover = SiteHandovers::ofProject((int)$chat['ai_project_id'])) ? ['handover' => $handover] : [])
            // The words of the card about the time: only the first site takes that long (SitePasses).
            + (SitePasses::config() !== null && empty($row['data']['built']) ? ['minutes' => SiteLevel::offered($chat) ? SiteLevel::usual($row['data']) : '30–50'] : []);
    }

    /** What waits for him: `paused`, with `styles` to choose from; `styleIn` — in another chat of the project, where the build is. */
    private static function waiting(array $brief, int $chat): array
    {
        if (empty($brief['paused']) || ChatApi::working($chat)) {
            return [];
        }
        $shown = $brief['paused'] === 'style' ? $brief['styles'] ?? null : null;
        if ($shown === null) {
            return ['paused' => true];
        }
        return $shown['chat'] === $chat ? ['paused' => true, 'styles' => $shown['items']] : (ChatApi::working($shown['chat']) ? [] : ['styleIn' => $shown['chat']]);
    }

    /** A line of the card corrected by the person: his word, above everything. An empty text — there is none. During a run the assistant is told of it. */
    public static function save(int $chatId, int $revision, string $field, $value): array
    {
        $chat = ChatApi::find($chatId);
        $project = (int)$chat['ai_project_id'];
        Projects::ofChat($chat, Projects::EDIT);
        if (!self::offered($chat)) {
            throw new ConflictHttpException('У проекта больше нет сайта.');
        }
        if ($field === self::LEVEL) {
            if (!SiteLevel::offered($chat)) {
                throw new BadRequestHttpException();
            }
            $level = SiteLevel::accept($value, (int)Yii::$app->user->id);
            self::change($project, $revision, static fn(array $brief): array => [['level' => $level] + $brief, []]);
            return ['brief' => self::view(ChatApi::find($chatId))];
        }
        if ($field === self::STYLE) {
            self::style($chat, $revision, $value);
            return ['brief' => self::view(ChatApi::find($chatId))];
        }
        if ($field === self::ENOUGH) {
            $run = ChatApi::activeRun($chatId);
            if (!$run || !SiteLevel::offered($chat) || !SitePasses::builds($run) || self::get($project)['state'] !== 'made') {
                throw new ConflictHttpException('Доводка уже закончилась.');
            }
            self::change($project, null, static fn(array $brief): array => [['enough' => (int)$run['id']] + $brief, []]);
            ChatApi::event($run, 'step', 'Хватит: заканчиваю на последнем удачном виде');
            return ['brief' => self::view(ChatApi::find($chatId))];
        }
        if ($field === self::ANSWERS) {
            return self::answer($chat, $value);
        }
        $value = is_string($value) && trim($value) === '' ? null : $value;
        self::change($project, $revision, static function (array $brief) use ($project, $field, $value): array {
            [$brief, $told] = self::merge($brief, $field === 'kind' ? ['kind' => $value] : ['set' => [['field' => $field, 'value' => $value, 'from' => 'said']]]);
            if ($told) {
                throw new BadRequestHttpException($told[0]);
            }
            return [$brief['look'] && self::ready($brief) ? self::look($project, $brief) : $brief, []];
        });
        $run = ChatApi::activeRun($chatId);
        if ($run && !Reverts::is($run)) {
            $brief = self::get($project);
            ChatApi::steer($chatId, (int)$run['id'], 'Поправил бриф: ' . ($field === 'kind' ? 'вид сайта' : self::title($field)) . ' — ' . mb_substr($field === 'kind' ? SiteKinds::of($brief['kind'])['title'] : self::show($field, $brief['fields'][$field]['v']), 0, 1200), true);
        }
        return ['brief' => self::view(ChatApi::find($chatId))];
    }

    /** For the executor, with every heartbeat of a build: ['enough' => true] or nothing. */
    public static function enough(array $run, array $chat): array
    {
        return SitePasses::config() !== null && SitePasses::builds($run) && (int)(self::get((int)$chat['ai_project_id'])['enough'] ?? 0) === (int)$run['id'] ? ['enough' => true] : [];
    }

    /** The answer to the questions asked during a build: his own words for the run, once. Taken by a build the studio pays for too — it was asked for. */
    private static function answer(array $chat, $value): array
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 1200) {
            throw new BadRequestHttpException('Напишите ответ, до 1200 символов.');
        }
        $run = ChatApi::activeRun((int)$chat['id']);
        [, $asked] = self::change((int)$chat['ai_project_id'], null, static function (array $brief) use ($run): array {
            $asked = $brief['questions'] ?? null;
            if (!$run || !$asked || $asked['run'] !== (int)$run['id'] || $run['cancel_requested_at']) {
                throw new ConflictHttpException('Сборка уже закончилась. Напишите об этом обычным сообщением.');
            }
            return [['questions' => null] + $brief, $asked['items']];
        });
        ChatApi::steer((int)$chat['id'], (int)$run['id'], 'Ответ на вопросы (' . implode(' ', $asked) . "):\n" . $text, true);
        return ['brief' => self::view(ChatApi::find((int)$chat['id']))];
    }

    /** «Собрать сайт»: $strong — a paid one on the strong model, by his own choice; $each — «спрашивая о каждом шаге»; otherwise the changes of this one run are confirmed for the person (Approval::once). */
    public static function build(int $chatId, int $revision, bool $each, bool $strong = false): array
    {
        $chat = ChatApi::find($chatId);
        Projects::ofChat($chat, Projects::EDIT);
        $row = self::offered($chat) ? self::row((int)$chat['ai_project_id']) : null;
        if ($row === null || $row['revision'] !== $revision) {
            throw new ConflictHttpException('Бриф только что изменился. Посмотрите его ещё раз и повторите.');
        }
        if (!self::ready($row['data'])) {
            throw new ConflictHttpException('Для сборки не хватает: ' . implode('; ', array_column(self::missing($row['data'])['blocking'], 'why')) . '.');
        }
        $ask = SiteBuild::refusal((int)$chat['ai_project_id'], Space::of($chat));
        if ($ask !== null && UnitGate::refusal((int)$chat['site_id'], $chat, (string)$chat['engine'], (string)($chat['model'] ?? ''))['reason'] !== null) {
            throw new ConflictHttpException($ask);
        }
        // Pressed twice — one run; pressed again after a run that has failed — a new one.
        $last = (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId])->andWhere(['not in', 'status', ChatApi::ACTIVE])->max('id');
        $user = (int)Yii::$app->user->id;
        $chosen = SiteLevel::offered($chat) ? SiteLevel::engine($row['data'], $user) : null;
        $on = $chosen ?? ['engine' => (string)$chat['engine'], 'model' => (string)($chat['model'] ?? '')];
        return ChatApi::send(['chatId' => $chatId, 'message' => 'Собери сайт по брифу.', 'model' => (string)(Space::isClient() ? '' : $chat['model']), 'effort' => (string)$chat['effort'],
            'clientKey' => substr(hash('sha256', 'brief|' . $chatId . '|' . $revision . '|' . $last), 0, 40)], [], $each ? 'each' : 'auto', $chosen ?? $strong, SiteLevel::offered($chat) && !$each ? ['level' => SiteLevel::title($row['data'], $on['engine'], $on['model'])] : []);
    }

    /** The site is made by several confirmed runs, none of which could tell it (SiteBuild::settle). */
    public static function made(int $project): void
    {
        self::change($project, null, static fn(array $brief): array => [['state' => 'made', 'built' => true, 'fields' => self::settled($brief['fields'])] + $brief, []]);
    }

    /** The site has just been made by these values: there are no former ones on it. */
    private static function settled(array $fields): array
    {
        return array_map(static fn(array $f): array => array_diff_key($f, ['was' => 1]), $fields);
    }

    /** «Вернуть как было» has put the site back as it was before this message (Reverts): the values changed all over it go back too, unless the person has named others since. */
    public static function back(int $project, int $message): void
    {
        $mine = static fn(array $one): bool => $one['message'] === $message;
        if (!array_filter(self::get($project)['replaced'] ?? [], $mine)) {
            return;
        }
        self::change($project, null, static function (array $brief) use ($mine): array {
            foreach (array_reverse(array_filter($brief['replaced'], $mine)) as $one) {
                if (($brief['fields'][$one['field']]['v'] ?? null) === $one['now']) {
                    $brief['fields'][$one['field']] = ['v' => $one['was']] + array_diff_key($brief['fields'][$one['field']], ['was' => 1, 'note' => 1]);
                }
            }
            $brief['replaced'] = array_values(array_filter($brief['replaced'], static fn(array $one): bool => !$mine($one)));
            return [$brief, []];
        });
    }

    /** Is it a step of a build where every change is asked for: then the rest of it may be confirmed at once (ChatApi::confirm). */
    public static function steps(int $messageId, int $project): bool
    {
        if (self::get($project)['state'] !== 'build') {
            return false;
        }
        foreach ((new Query())->from(ChatApi::RUN)->where(['message_id' => $messageId])->select('state')->column() as $state) {
            if ((json_decode((string)$state, true)['brief'] ?? null) === 'each') {
                return true;
            }
        }
        return false;
    }

    // ---------- the end ----------

    /** Briefs of projects that are gone for good: personal data does not outlive its project. @return int removed */
    public static function sweep(): int
    {
        $entries = (new Query())->from(['t' => Workspace::TRASH])->where('t.ai_project_id = b.ai_project_id');
        $gone = (new Query())->from(['b' => self::TABLE])->leftJoin(['p' => Projects::TABLE], 'p.id = b.ai_project_id')->where(['or', ['p.id' => null], ['and', ['p.state' => Projects::DELETED],
            ['not exists', (clone $entries)->andWhere(['t.state' => 'trashed'])], ['or', ['exists', (clone $entries)->andWhere(['t.state' => 'purged'])], ['<', 'p.state_at', time() - self::KEEP_DAYS * 86400]]]])
            ->select(['b.ai_project_id', 'b.site_id'])->all();
        foreach ($gone as $row) {
            self::forget((int)$row['site_id'], (int)$row['ai_project_id']);
        }
        return count($gone);
    }

    public static function forget(int $site, int $project): void
    {
        SiteLook::drop($site, $project);
        Yii::$app->db->createCommand()->delete(self::TABLE, ['ai_project_id' => $project])->execute();
    }
}
