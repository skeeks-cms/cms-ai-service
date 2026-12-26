<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;

/**
 * How strong a site is made, chosen by an employee on the card of the brief (the owner, 26.12.2026): the model with its effort for «Собрать сайт» and one of
 *
 *   quick   in one go, as before the passes;
 *   strong  in passes (SitePasses), up to 2 rounds of polish, the second only for what is bad;
 *   max     in passes, up to 5 rounds, light findings too, while a round makes the site better;
 *
 * and, when he wants, his own number of rounds, pictures, minutes and «покажи каждый заход и жди меня». Kept with the brief of the project ('level'). A client never sees or chooses it: his site is made
 * «strong» with the ordinary guards. In a build of an employee nothing is counted but the time, the memory and whether a round has helped (`unbounded` for the executor).
 */
final class SiteLevel
{
    public const QUICK = 'quick';
    public const STRONG = 'strong';
    public const MAX = 'max';
    /** rounds: from – to, for the estimate; light — light findings are worth a round. */
    private const LEVELS = [
        self::QUICK => ['title' => 'Быстро', 'about' => 'в один заход, без взгляда со стороны', 'rounds' => [0, 0], 'light' => false, 'minutes' => 45],
        self::STRONG => ['title' => 'Сильный', 'about' => 'в несколько заходов, до двух кругов доводки', 'rounds' => [1, 2], 'light' => false, 'minutes' => 90],
        self::MAX => ['title' => 'Максимум', 'about' => 'до пяти кругов доводки, пока сайт становится лучше', 'rounds' => [2, 5], 'light' => true, 'minutes' => 120],
    ];
    /**
     * What a build takes, by the trials of 26.12.2026 on gpt-6.3-astra: tokens (new input, cached, output), pictures and minutes from – to. The units follow the price of the model chosen; another
     * model works another way, so it is a guess and is called one. The first whole build (one round, a site of one page) took 18 minutes and 6.24 million units, less than the trials of its passes had
     * promised: one build moves the lower end only (the minutes here, SPREAD), the upper one stays until there are more.
     */
    private const COST = ['one' => [90000, 1500000, 35000, 5, [6, 12]], 'core' => [180000, 3000000, 60000, 8, [12, 30]], 'round' => [100000, 2700000, 40000, 3, [6, 12]],
        // «Показать варианты»: three pictures, one of which would have been made anyway, and a session more. A guess by the price of a picture and the calls of the other passes, not a trial.
        'style' => [25000, 250000, 6000, 2, [2, 4]]];
    /** How the style of the pictures is found: by the assistant, asking nothing, or by the employee from three (the owner, 26.12.2026). */
    private const STYLES = ['own' => ['title' => 'Помощник выберет сам', 'about' => 'без вопросов, сборка не останавливается'], 'ask' => ['title' => 'Показать варианты и спросить меня', 'about' => 'три пробы первой картинки, сборка подождёт вашего выбора']];
    /** The units of a build in passes from – to, as a part of COST: the lower end by the first whole build. In one go the trials differed by a tenth. */
    private const SPREAD = [0.64, 1.1];
    /** The share of the limit is told only from figures of our own: a window that is hardly begun says nothing. */
    private const LEAST_USED = 10;

    /** Is there a choice in this chat: an employee, a site by the brief. */
    public static function offered(array $chat): bool
    {
        return !Space::isClient() && Space::of($chat) === null && SiteBrief::byBrief($chat);
    }

    /** @return array{level:string,engine:?string,model:string,effort:string,rounds:?int,pictures:?int,minutes:?int,watch:bool} */
    public static function of(array $brief): array
    {
        $kept = (array)($brief['level'] ?? []);
        $level = isset(self::LEVELS[$kept['level'] ?? '']) ? $kept['level'] : self::STRONG;
        return ['level' => SitePasses::config() === null ? self::QUICK : $level, 'engine' => $kept['engine'] ?? null, 'model' => (string)($kept['model'] ?? ''), 'effort' => (string)($kept['effort'] ?? ''),
            'rounds' => $kept['rounds'] ?? null, 'pictures' => $kept['pictures'] ?? null, 'minutes' => $kept['minutes'] ?? null, 'watch' => !empty($kept['watch']), 'style' => ($kept['style'] ?? null) === 'ask' ? 'ask' : 'own'];
    }

    /** What the employee has sent from the card, checked: nothing is taken for granted, an unknown key is dropped. */
    public static function accept($value, int $user): array
    {
        if (!is_array($value) || !isset(self::LEVELS[$value['level'] ?? ''])) {
            throw new BadRequestHttpException('Выберите, насколько сильный сайт собирать.');
        }
        $engine = $value['engine'] ?? null;
        $model = (string)($value['model'] ?? '');
        $effort = (string)($value['effort'] ?? '');
        if ($engine !== null && (!is_string($engine) || !in_array($engine, AiAccess::engines($user), true) || ($model !== '' && !ModelCatalog::allowed($engine, $model)) || ($effort !== '' && !in_array($effort, ModelCatalog::efforts($engine, $model), true)))) {
            throw new BadRequestHttpException('Эта модель или глубина рассуждений вам недоступна.');
        }
        $number = static function (string $key, int $from, int $to, string $title) use ($value): ?int {
            $given = $value[$key] ?? null;
            if ($given === null || $given === '') {
                return null;
            }
            if (!is_numeric($given) || (int)$given != $given || $given < $from || $given > $to) {
                throw new BadRequestHttpException("$title: от $from до $to.");
            }
            return (int)$given;
        };
        return ['level' => $value['level'], 'engine' => $engine, 'model' => $engine === null ? '' : $model, 'effort' => $engine === null ? '' : $effort, 'rounds' => $number('rounds', 0, 8, 'Кругов доводки'), 'pictures' => $number('pictures', 0, 100, 'Картинок'),
            'minutes' => $number('minutes', 30, 120, 'Минут'), 'watch' => !empty($value['watch']), 'style' => ($value['style'] ?? null) === 'ask' ? 'ask' : 'own'];
    }

    /**
     * Is there anything to choose the style of: a site made in passes with pictures of the assistant. Not for photos of his own, not when he has named the manner or shown a sample: he has told it already.
     */
    public static function styled(array $brief): bool
    {
        return self::of($brief)['level'] !== self::QUICK && SiteBrief::styleOpen($brief);
    }

    /** He is shown three first pictures and the build waits for him. */
    public static function asks(array $brief): bool
    {
        return self::of($brief)['style'] === 'ask' && self::styled($brief);
    }

    /** Minutes a build may take by the choice of the employee. */
    public static function minutes(array $brief): int
    {
        $level = self::of($brief);
        return $level['minutes'] ?? self::LEVELS[$level['level']]['minutes'];
    }

    /** «18–54»: minutes of the card while the site is being made. */
    public static function usual(array $brief): string
    {
        $level = self::of($brief);
        $quick = $level['level'] === self::QUICK;
        $rounds = self::LEVELS[$level['level']]['rounds'];
        $most = $level['rounds'] ?? $rounds[1];
        [$from, $to] = $quick ? self::COST['one'][4] : [self::COST['core'][4][0] + min($rounds[0], $most) * self::COST['round'][4][0], self::COST['core'][4][1] + $most * self::COST['round'][4][1]];
        if (self::asks($brief)) {
            [$from, $to] = [$from + self::COST['style'][4][0], $to + self::COST['style'][4][1]];
        }
        $limit = self::minutes($brief);
        return min($from, $limit) . '–' . min($to, $limit);
    }

    /** For the executor, beside `on`: rounds, light, watch, pictures. */
    public static function forRun(array $brief): array
    {
        $level = self::of($brief);
        $rule = self::LEVELS[$level['level']];
        return ['rounds' => $level['rounds'] ?? $rule['rounds'][1], 'light' => $rule['light'], 'watch' => $level['watch']] + (self::asks($brief) ? ['style' => 'ask'] : []) + ($level['pictures'] !== null ? ['pictures' => $level['pictures']] : []);
    }

    /** The engine of «Собрать сайт», null — the one of the chat. A model taken from him since is not used in silence. */
    public static function engine(array $brief, int $user): ?array
    {
        $level = self::of($brief);
        if ($level['engine'] === null) {
            return null;
        }
        self::accept(['level' => $level['level'], 'engine' => $level['engine'], 'model' => $level['model'], 'effort' => $level['effort']], $user);
        return ['engine' => $level['engine'], 'model' => $level['model'], 'effort' => $level['effort']];
    }

    /** «Сильный · GPT-6.3 Astra»: for the progress of the run and for «Расход». */
    public static function title(array $brief, string $engine, string $model): string
    {
        $level = self::of($brief);
        $own = array_filter([$level['rounds'] !== null ? 'кругов до ' . $level['rounds'] : null, $level['pictures'] !== null ? 'картинок до ' . $level['pictures'] : null, $level['watch'] ? 'с показом заходов' : null, self::asks($brief) ? 'с выбором стиля' : null]);
        return self::LEVELS[$level['level']]['title'] . ($own ? ' (' . implode(', ', $own) . ')' : '') . ' · ' . ($model !== '' ? ModelCatalog::title($model) : EngineLimits::title($engine));
    }

    /** For the card: what is chosen, what there is to choose from and an honest guess. */
    public static function view(array $chat, array $brief): array
    {
        $level = self::of($brief);
        $engine = $level['engine'] ?? (string)$chat['engine'];
        $model = $level['engine'] === null ? (string)($chat['model'] ?? '') : $level['model'];
        $levels = [];
        foreach (SitePasses::config() === null ? [self::QUICK => self::LEVELS[self::QUICK]] : self::LEVELS as $code => $rule) {
            $levels[] = ['code' => $code, 'title' => $rule['title'], 'about' => $rule['about']];
        }
        $engines = AiAccess::engines((int)Yii::$app->user->id);
        $styles = self::styled($brief) ? array_map(static fn(string $code, array $s): array => ['code' => $code] + $s, array_keys(self::STYLES), self::STYLES) : [];
        return $level + ($styles ? ['styles' => $styles] : []) + ['levels' => $levels, 'defaults' => ['rounds' => self::LEVELS[$level['level']]['rounds'][1], 'minutes' => self::LEVELS[$level['level']]['minutes']],
            'models' => array_merge(...array_map(static fn(string $key): array => array_map(static fn(array $m): array => ['engine' => $key, 'model' => $m['id'], 'title' => $m['title'] . (count($engines) > 1 ? ' · ' . EngineLimits::title($key) : ''), 'efforts' => $m['efforts']], ModelCatalog::forEngine($key)), $engines ?: ['-'])),
            'guess' => self::guess(['style' => self::asks($brief) ? 'ask' : 'own'] + $level, $engine, $model)];
    }

    /** The line under the choice: minutes, units, a share of the five-hour limit of the connection. */
    public static function guess(array $level, string $engine, string $model): string
    {
        $rule = self::LEVELS[$level['level']];
        $quick = $level['level'] === self::QUICK;
        $most = $level['rounds'] ?? $rule['rounds'][1];
        $rounds = $quick ? [0, 0] : [min($rule['rounds'][0], $most), $most];
        $limit = $level['minutes'] ?? $rule['minutes'];
        $rates = RunUnits::rates(ModelCatalog::resolve($engine, $model));
        $per = RunUnits::config()['perImage'];
        $style = !$quick && ($level['style'] ?? null) === 'ask' ? 1 : 0;
        $sum = static function (int $n) use ($quick, $style, $rates, $engine, $per, $level): array {
            $minutes = [0, 0];
            $units = 0;
            $images = 0;
            foreach ($quick ? ['one' => 1] : ['core' => 1, 'round' => $n, 'style' => $style] as $part => $times) {
                [$input, $cached, $output, $pictures, $time] = self::COST[$part];
                $units += $rates === null ? 0 : $times * RunUnits::tokenUnits($input + $cached, $cached, $output, $rates, RunUnits::factor($engine));
                $images += $times * $pictures;
                $minutes = [$minutes[0] + $times * $time[0], $minutes[1] + $times * $time[1]];
            }
            return ['units' => $units + $per * min($images, $level['pictures'] ?? $images), 'minutes' => $minutes];
        };
        [$low, $high] = [$sum($rounds[0]), $sum($rounds[1])];
        $to = min($high['minutes'][1], $limit);
        $text = 'Примерно ' . min($low['minutes'][0], $limit) . '–' . $to . ' ' . UnitCrm::plural((int)$to, 'минута', 'минуты', 'минут');
        if ($rates === null) {
            return $text . '. Расход этой модели не посчитать: для неё не задана цена.';
        }
        $spread = $quick ? [0.9, 1.1] : self::SPREAD;
        [$from, $to] = [$low['units'] * $spread[0], $high['units'] * $spread[1]];
        $text .= ', ' . self::millions($from) . '–' . self::millions($to) . ' млн юнитов';
        $window = self::window($engine);
        if ($window === null) {
            return $text . '. Сколько это от пятичасового лимита, пока неизвестно.';
        }
        [$whole, $used] = $window;
        $share = [(int)round($from / $whole * 100), (int)round($to / $whole * 100)];
        return $text . ', ' . $share[0] . '–' . $share[1] . ' % пятичасового лимита' . ($used === null ? '' : ' (свободно ' . max(0, 100 - (int)ceil($used)) . ' %)') . '.' . ($used !== null && $share[1] > 100 - $used ? ' Лимита может не хватить: тогда сборка прервётся, а «Собрать сайт» после обновления лимита продолжит её с того же места.' : '');
    }

    /** «3,1 млн юнитов»: what a run has taken so far, by the tokens the executor tells in the middle of it; null — nothing to tell or it is not for this person. */
    public static function spent(array $run, $usage): ?string
    {
        if (!is_array($usage) || Space::of($run) !== null) {
            return null;
        }
        $model = ModelCatalog::resolve((string)$run['engine'], is_string($usage['model'] ?? null) && $usage['model'] !== '' ? $usage['model'] : (string)($run['model'] ?? ''));
        $rates = RunUnits::rates($model);
        $int = static fn(string $key): int => max(0, (int)($usage[$key] ?? 0));
        $long = RunBridge::longCalls($usage['long'] ?? null, $model, $int('input'), $int('cached'), $int('output'));
        return $rates === null ? null : self::millions(RunUnits::tokenUnits($int('input'), $int('cached'), $int('output'), $rates, RunUnits::factor((string)$run['engine']), $long, RunUnits::longRates($model)) + $int('images') * RunUnits::config()['perImage']) . ' млн юнитов';
    }

    /** For an order «собери» in the chat: what it would be made on, and what is chosen on the card when that is stronger. */
    public static function chat(array $chat, array $brief): array
    {
        $engine = (string)$chat['engine'];
        $model = (string)($chat['model'] ?? '');
        $level = self::of($brief);
        $rank = static function (string $engine, string $model, string $effort): array {
            $rates = RunUnits::rates(ModelCatalog::resolve($engine, $model));
            return [$rates['output'] ?? null, (int)array_search($effort, ModelCatalog::EFFORTS, true)];
        };
        $offer = null;
        if ($level['engine'] !== null && [$level['engine'], $level['model'], $level['effort']] !== [$engine, $model, (string)($chat['effort'] ?? '')]) {
            [$chosen, $here] = [$rank($level['engine'], $level['model'], $level['effort']), $rank($engine, $model, (string)($chat['effort'] ?? ''))];
            // A model without a price cannot be compared: he has chosen it for the build, so it is his button.
            $offer = $chosen[0] === null || $here[0] === null || $chosen > $here ? self::title($brief, $level['engine'], $level['model']) : null;
        }
        return ['title' => self::title($brief, $engine, $model), 'offer' => $offer];
    }

    private static function millions(float $units): string
    {
        $value = $units / 1000000;
        return str_replace('.', ',', $value >= 10 ? (string)round($value) : (string)round($value, 1));
    }

    /**
     * How many units the whole five-hour limit of a connection is worth: [units, used per cent now (null — renewed)]; null — cannot be told. By our own runs in this very period and what the provider says of
     * it; somebody else working on the same account makes the figure smaller than it is, so the share told is rather too large.
     */
    public static function window(string $engine, ?int $now = null): ?array
    {
        $now ??= time();
        $row = (new Query())->from(EngineLimits::TABLE)->where(['engine' => $engine, 'period' => 300])->one();
        $given = Yii::$app->params['cmsAi']['engineLimits']['fiveHourUnits'][$engine] ?? null;
        $given = is_numeric($given) && $given > 0 ? (float)$given : null;
        $resets = $row && $row['resets_at'] !== null ? (int)$row['resets_at'] : null;
        $live = $row && $row['used_percent'] !== null && $resets !== null && $resets > $now;
        $used = $live ? (float)$row['used_percent'] : null;
        if ($live && $used >= self::LEAST_USED) {
            $units = (float)(new Query())->from(ChatApi::RUN)->where(['engine' => $engine])->andWhere(['>', 'finished_at', $resets - 18000])->andWhere(['<=', 'finished_at', (int)$row['received_at']])->sum('units');
            if ($units >= 1000000) {
                return [$units / $used * 100, $used];
            }
        }
        return $given === null ? null : [$given, $used];
    }
}
