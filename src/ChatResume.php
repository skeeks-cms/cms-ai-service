<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * What it costs to go on in a chat nobody has written to for a while (platform-plan crm/ai-client.md, «Короткое начало поручения»). While
 * the work goes on the provider keeps the beginning of the conversation and reads it again for a tenth of the price; after a break it is
 * read anew at the full one. A short answer of the strongest model in a long chat cost 414 thousand units that way.
 *
 * The window says it under the composer before a message is sent and offers a new chat; nothing is refused here. The estimate is the size
 * of the last call of the model (cms_ai_run.context.lastInput) at the input price of the model that is chosen, without the cache; a chat larger than the bound of
 * the ordinary price — at the price of such a call (ModelCatalog::long).
 *
 *     'cmsAi' => ['resume' => [
 *         'minutes' => 60,     // the break after which it is said; 0 — never
 *         'units' => 100000,   // always worth saying from here on
 *         'share' => 0.1,      // or from this share of the balance…
 *         'floor' => 40000,    // …but not below this: a new chat costs 16–33 thousand itself, there would be nothing to save
 *     ]]
 *
 * An hour: providers promise to keep the beginning for minutes and at most for about an hour, so after an hour the full price is the rule and
 * before it the line would often be wrong.
 */
final class ChatResume
{
    public const DEFAULTS = ['minutes' => 60, 'units' => 100000, 'share' => 0.1, 'floor' => 40000];

    /** @return array{minutes:float,units:float,share:float,floor:float} */
    public static function config(): array
    {
        $own = Yii::$app->params['cmsAi']['resume'] ?? [];
        $result = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = is_array($own) ? ($own[$key] ?? null) : null;
            $result[$key] = is_numeric($value) && (float)$value >= 0 ? (float)$value : (float)$default;
        }
        return $result;
    }

    /**
     * For the window: `after` — seconds from now until it is true (the page may be left open), `costs` — [model => [units, text]], only of those
     * models that are dear enough. Null — nothing to say. $models — [key of the window => model of the catalog].
     */
    public static function of(array $chat, array $models, ?int $now = null): ?array
    {
        $config = self::config();
        if (!UnitGate::enabled() || $config['minutes'] <= 0) {
            return null;
        }
        $runs = (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat['id'], 'kind' => null])->andWhere(['not in', 'status', ChatApi::ACTIVE]);
        $context = json_decode((string)(clone $runs)->andWhere(['not', ['context' => null]])->orderBy(['id' => SORT_DESC])->select('context')->limit(1)->scalar(), true);
        $size = (int)($context['lastInput'] ?? 0);
        $last = (int)$runs->max('finished_at');
        if ($size <= 0 || $last <= 0) {
            return null;
        }
        $account = UnitGate::accountFor((int)$chat['site_id'], $chat);
        $balance = $account === null ? 0 : (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $account])->select('balance')->scalar();
        $enough = $config['units'];
        if ($balance > 0 && $config['share'] > 0) {
            $enough = min($enough, max($config['floor'], $config['share'] * $balance));
        }
        $costs = [];
        foreach ($models as $key => $model) {
            $rates = RunUnits::rates($model);
            $rates = $rates !== null && $size > (ModelCatalog::long($model)['from'] ?? PHP_INT_MAX) ? RunUnits::longRates($model) : $rates;
            $units = $rates === null ? 0 : RunUnits::tokenUnits($size, 0, 0, $rates, RunUnits::factor((string)$chat['engine']));
            if ($units > 0 && $units >= $enough) {
                $costs[$key] = ['units' => $units, 'text' => UnitNotice::number(self::rounded($units))];
            }
        }
        return $costs ? ['after' => max(0, $last + (int)round($config['minutes'] * 60) - ($now ?? time())), 'costs' => $costs] : null;
    }

    /** An estimate is not told to the unit: two digits, «110 тыс.». */
    private static function rounded(int $units): int
    {
        return (int)round($units, 1 - (int)floor(log10($units)));
    }
}
