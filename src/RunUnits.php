<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * Units of a run (platform-plan crm/ai-units.md, section 3; step У2-1). One unit is a millionth of a dollar of cost at
 * the official API price: 1 000 000 units = 1 USD, so the weight of a token is the model's price in USD per million
 * tokens from the model catalog (params cmsAi.models: input, cached, output — ModelCatalog).
 *
 *     units = ceil(((I − C) × input + C × cached + O × output) × factor) + images × perImage + browserCalls × perBrowserCall
 *
 * Tokens of calls the supplier counts at another price for their size (ModelCatalog::long, cms_ai_run.long_*) go by that price, the rest by the ordinary one.
 *
 * I — the whole input (the cache included), C — its cached part, O — output (reasoning included), as cms_ai_run keeps
 * them. Project params, all optional:
 *
 *     'cmsAi' => ['units' => [
 *         'factors' => ['codex' => 1.0, 'claude-kimi' => 1.15], // correction of a profile (by profile, then engine), 1 by default
 *         'perMinute' => 40000,      // a run that worked without reporting tokens: units per minute of work…
 *         'minimum' => 10000,        // …and at least this much
 *         'perImage' => 100000,      // per picture made by the executor's shared generator (cms_ai_run.images)
 *         'perBrowserCall' => 0,     // per browser call (screenshots are already counted in tokens)
 *     ]]
 *
 * Special cases decided here (section 3.5): a run that never started (no «started» event, or failed/stopped with no
 * tokens, no model call and no tool call) costs 0 — `not_started`; an answer the CRM could not save
 * (RunBridge::ANSWER_UNSAVED) costs 0 — `unsaved`; a run that worked without tokens is estimated by time — `time`; a
 * model without a rate gives no units — `unpriced` (null: «Для этой модели не задан расход в юнитах»).
 *
 * Arithmetic is exact in integers: rates and the factor are taken with six decimals (micro-units), the token part is
 * rounded up once, so a run is never off by a unit and a repeated calculation gives the same number.
 */
final class RunUnits
{
    public const DEFAULTS = ['perMinute' => 40000, 'minimum' => 10000, 'perImage' => 100000, 'perBrowserCall' => 0];
    public const BASES = ['tokens', 'time', 'not_started', 'unsaved', 'unpriced'];

    /** Confirmed actions the executor does without the engine. */
    private const PROGRAM = ['site_sections_off', 'site_replace'];
    private const MICRO = 1000000;
    private const PICO = 1000000000000;
    /** Tokens of one run beyond this are clamped (no integer overflow inside the transaction that closes a run). */
    private const MAX_TOKENS = 1000000000000;

    /** params cmsAi.units with the defaults; non-numeric or negative values fall back to the default. */
    public static function config(): array
    {
        $units = (array)(Yii::$app->params['cmsAi']['units'] ?? []);
        $result = ['factors' => (array)($units['factors'] ?? [])];
        foreach (self::DEFAULTS as $key => $default) {
            $value = $units[$key] ?? null;
            $result[$key] = is_numeric($value) && (int)$value >= 0 ? (int)$value : $default;
        }
        return $result;
    }

    /** The correction of a profile in micro-units (1.0 → 1 000 000): by the profile, then by the engine key; 1 otherwise. */
    public static function factor(string $engine): int
    {
        $factors = self::config()['factors'];
        foreach ([$engine, ModelCatalog::family($engine)] as $key) {
            if (isset($factors[$key]) && is_numeric($factors[$key]) && (float)$factors[$key] > 0) {
                return (int)round((float)$factors[$key] * self::MICRO);
            }
        }
        return self::MICRO;
    }

    /**
     * Rates of a model in micro-units per token (a price of 2 USD per million → 2 000 000 = 2 units per token), or null
     * when the catalog has no usable row: input and output are required, cached defaults to input.
     *
     * @return array{input:int,cached:int,output:int}|null
     */
    public static function rates(string $model): ?array
    {
        $row = $model === '' ? null : (ModelCatalog::models()[$model] ?? null);
        return is_array($row) ? self::ratesOf($row) : null;
    }

    /** The same of a call larger than ModelCatalog::long()['from']; null — it has no price of its own. */
    public static function longRates(string $model): ?array
    {
        $row = ModelCatalog::long($model);
        return $row === null ? null : self::ratesOf($row);
    }

    private static function ratesOf(array $row): ?array
    {
        $rate = static fn($v) => is_numeric($v) && (float)$v >= 0 ? (int)round((float)$v * self::MICRO) : null;
        $input = $rate($row['input'] ?? null);
        $output = $rate($row['output'] ?? null);
        if ($input === null || $output === null) {
            return null;
        }
        $cached = array_key_exists('cached', $row) ? $rate($row['cached']) : $input;
        return $cached === null ? null : ['input' => $input, 'cached' => $cached, 'output' => $output];
    }

    /**
     * ceil(((input − cached) × rateInput + cached × rateCached + output × rateOutput) × factor) in whole units, exactly:
     * rates and the factor are micro-units. $long — the part of these tokens that goes by $longRates: input, cached, output.
     */
    public static function tokenUnits(int $input, int $cached, int $output, array $rates, int $factor, array $long = [], ?array $longRates = null): int
    {
        $clamp = static fn(int $v) => max(0, min(self::MAX_TOKENS, $v));
        $input = $clamp($input);
        $cached = min($input, $clamp($cached));
        $output = $clamp($output);
        $whole = 0;
        $fraction = 0; // micro-units
        $parts = [[$input - $cached, $rates['input']], [$cached, $rates['cached']], [$output, $rates['output']]];
        if ($longRates !== null && $long) {
            // Never more than there is: the parts are reported apart from the totals.
            $ownOutput = min($output, $clamp((int)$long['output']));
            $ownCached = min($cached, $clamp((int)$long['cached']));
            $ownFresh = min($input - $cached, max(0, $clamp((int)$long['input']) - $clamp((int)$long['cached'])));
            $parts = [[$input - $cached - $ownFresh, $rates['input']], [$cached - $ownCached, $rates['cached']], [$output - $ownOutput, $rates['output']],
                [$ownFresh, $longRates['input']], [$ownCached, $longRates['cached']], [$ownOutput, $longRates['output']]];
        }
        foreach ($parts as [$tokens, $rate]) {
            $whole += $tokens * intdiv($rate, self::MICRO);
            $fraction += $tokens * ($rate % self::MICRO);
        }
        $whole += intdiv($fraction, self::MICRO);
        $fraction %= self::MICRO;
        // (whole + fraction / 10^6) × (factor / 10^6), rounded up.
        $factorWhole = intdiv($factor, self::MICRO);
        $factorPart = $factor % self::MICRO;
        $units = $whole * $factorWhole + intdiv($whole * $factorPart, self::MICRO);
        $pico = ($whole * $factorPart) % self::MICRO * self::MICRO; // remainder in 10^-12 units
        $fractionPico = $fraction * $factor;
        $units += intdiv($fractionPico, self::PICO);
        $pico += $fractionPico % self::PICO;
        return $units + intdiv($pico, self::PICO) + ($pico % self::PICO > 0 ? 1 : 0);
    }

    /**
     * Units of a closed run from its row and facts (no database access).
     *
     * @param array $run a cms_ai_run row: engine, model, status, tokens_*, model_calls, tool_calls, finished_at
     * @param array $facts started (int|null — time of the «started» event), unsaved (bool), images, browserCalls (int)
     * @return array units (int|null), basis, model, rates (micro-units or null), factor (micro), images, seconds
     */
    public static function calculate(array $run, array $facts): array
    {
        $config = self::config();
        $model = (string)($run['model'] ?? '');
        $rates = self::rates($model);
        $factor = self::factor((string)$run['engine']);
        $images = max(0, (int)($facts['images'] ?? 0));
        $browser = max(0, (int)($facts['browserCalls'] ?? 0));
        $result = ['units' => 0, 'basis' => 'not_started', 'model' => $model, 'rates' => $rates, 'factor' => $factor,
            'images' => $images, 'seconds' => null];
        if (!empty($facts['unsaved'])) {
            return ['basis' => 'unsaved'] + $result;
        }
        $started = $facts['started'] ?? null;
        if ($started === null) {
            return $result;
        }
        $input = (int)$run['tokens_input'];
        $cached = (int)$run['tokens_cached'];
        $output = (int)$run['tokens_output'];
        $extra = $images * $config['perImage'] + $browser * $config['perBrowserCall'];
        if ($input + $output > 0) {
            if ($rates === null) {
                return ['units' => null, 'basis' => 'unpriced'] + $result;
            }
            return ['units' => self::tokenUnits($input, $cached, $output, $rates, $factor, self::longOf($run), self::longRates($model)) + $extra, 'basis' => 'tokens',
                'longCalls' => self::longRates($model) === null ? 0 : (int)($run['long_calls'] ?? 0)] + $result;
        }
        // No tokens: an engine that refused before its first call, or a run stopped before any work, spent nothing.
        if ((int)$run['model_calls'] === 0 && (int)$run['tool_calls'] === 0 && in_array($run['status'], ['failed', 'canceled'], true)) {
            return $result;
        }
        // Done by the program alone after the button (self::PROGRAM): there was no model to pay for.
        if (!empty($facts['program'])) {
            return $result;
        }
        $seconds = max(0, (int)($run['finished_at'] ?? $run['updated_at'] ?? time()) - (int)$started);
        $byTime = intdiv($seconds * $config['perMinute'] + 59, 60);
        return ['units' => max($config['minimum'], $byTime) + $extra, 'basis' => 'time', 'seconds' => $seconds] + $result;
    }

    /** The tokens of the run's long calls; [] — none (or code installed before m270102_100000). */
    private static function longOf(array $run): array
    {
        return (int)($run['long_calls'] ?? 0) > 0 ? ['input' => (int)$run['long_input'], 'cached' => (int)$run['long_cached'], 'output' => (int)$run['long_output']] : [];
    }

    /**
     * Facts of a run from the database: when it started (the first «started» event), whether its answer was not saved
     * (the closing assistant message is RunBridge::ANSWER_UNSAVED, unless the caller knows it), pictures made (the run's
     * `images`, reported with the executor's usage; 0 before the migration m261221_220000 or from an older executor) and
     * browser calls (not reported by the executor: 0).
     */
    public static function facts(array $run, ?bool $unsaved = null): array
    {
        $started = (new Query())->from(ChatApi::EVENT)->where(['run_id' => $run['id'], 'type' => 'started'])->min('created_at');
        if ($unsaved === null) {
            $unsaved = ($run['units_basis'] ?? null) === 'unsaved' || ($run['finished_at'] !== null && (new Query())->from(ChatApi::MESSAGE)
                ->where(['chat_id' => $run['chat_id'], 'role' => 'assistant', 'text' => RunBridge::ANSWER_UNSAVED])
                ->andWhere(['between', 'created_at', (int)$run['created_at'], (int)$run['finished_at']])->exists());
        }
        return ['started' => $started === null || $started === false ? null : (int)$started, 'unsaved' => $unsaved,
            'program' => (int)($run['model_calls'] ?? 0) === 0 && in_array(json_decode((string)($run['confirmation'] ?? ''), true)['tool'] ?? null, self::PROGRAM, true),
            'images' => max(0, (int)($run['images'] ?? 0)), 'browserCalls' => 0];
    }

    /**
     * Writes units and units_basis of a closed run (ChatApi::finish, inside its transaction, after the run is closed and
     * its usage saved; `cms-ai-units/recalc` for older runs). Returns the calculation.
     */
    public static function settle(int $runId, ?bool $unsaved = null): array
    {
        $run = ChatApi::findRun($runId);
        $result = self::calculate($run, self::facts($run, $unsaved));
        // Code installed before its migration (m261221_180000) must still close runs: the units wait for recalc.
        if (!array_key_exists('units', $run)) {
            return $result;
        }
        Yii::$app->db->createCommand()->update(ChatApi::RUN, ['units' => $result['units'], 'units_basis' => $result['basis']],
            ['id' => $runId])->execute();
        return $result;
    }

    /** Micro-units as a decimal string with six places: 100000 → "0.100000" (journal rates). */
    public static function decimal(int $micro): string
    {
        return intdiv($micro, self::MICRO) . '.' . str_pad((string)($micro % self::MICRO), 6, '0', STR_PAD_LEFT);
    }
}
