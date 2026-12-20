<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * Models of SkeekS AI and their official API prices (USD per million tokens) as a cost reference.
 * params cmsAi.models = [
 *     '<model id>' => ['title' => '…', 'engine' => 'codex', 'input' => 0.0, 'cached' => 0.0, 'output' => 0.0],
 * ]
 * params cmsAi.engineModels = ['codex' => '<model id used when the engine does not report one>'].
 * A model's 'engine' is the engine key (`codex`, `claude`) or a whole profile (`claude-kimi`). A profile that has
 * models of its own offers only them: a profile of another provider (Kimi through the Claude program) must not
 * list the models of the engine's family, the provider refuses them. engineModels, engineEfforts and engineContext
 * are looked up by the profile first, then by the engine key.
 * params cmsAi.engineTitles = ['claude-kimi' => 'Kimi'] — the name of a profile in the window.
 * Prices are filled by the provider from the vendors' official price lists; an unknown price gives no estimate.
 */
final class ModelCatalog
{
    public static function models(): array
    {
        return Yii::$app->params['cmsAi']['models'] ?? [];
    }

    /** The model of a run: reported by the engine, else the configured default of the engine. */
    public static function resolve(string $engine, string $reported): string
    {
        if ($reported !== '') {
            return mb_substr($reported, 0, 100);
        }
        return (string)self::setting('engineModels', $engine, '');
    }

    /** Models of an engine available to this installation: [['id' => …, 'title' => …]]. */
    public static function forEngine(string $engine): array
    {
        $own = $family = [];
        $engineKey = self::family($engine);
        foreach (self::models() as $id => $model) {
            if (!empty($model['hidden'])) {
                continue;
            }
            $item = ['id' => (string)$id, 'title' => (string)($model['title'] ?? $id),
                'efforts' => array_values(array_intersect(self::EFFORTS, (array)($model['efforts'] ?? [])))];
            if (($model['engine'] ?? '') === $engine) {
                $own[] = $item;
            } elseif (($model['engine'] ?? '') === $engineKey) {
                $family[] = $item;
            }
        }
        // The profile's own models, when it has any, are the whole list (a family key is its own profile).
        return $engine !== $engineKey && $own ? $own : array_merge($own, $family);
    }

    /** The engine key of a profile: `claude-kimi` → `claude`. */
    public static function family(string $engine): string
    {
        return (string)preg_replace('/-.*$/', '', $engine);
    }

    /** A setting of the installation by the profile, else by the engine key; $default when neither is set. */
    private static function setting(string $name, string $engine, $default)
    {
        $values = (array)(Yii::$app->params['cmsAi'][$name] ?? []);
        foreach ([$engine, self::family($engine)] as $key) {
            if (array_key_exists($key, $values)) {
                return $values[$key];
            }
        }
        return $default;
    }

    /**
     * Names of engine profiles for the window (params cmsAi.engineTitles), only of the given profiles.
     *
     * @param string[] $engines
     * @return array<string,string>
     */
    public static function engineTitles(array $engines): array
    {
        $result = [];
        foreach ((array)(Yii::$app->params['cmsAi']['engineTitles'] ?? []) as $engine => $title) {
            if (in_array($engine, $engines, true) && is_string($title) && trim($title) !== '') {
                $result[$engine] = mb_substr(trim($title), 0, 60);
            }
        }
        return $result;
    }

    /** Reasoning levels the executor may pass; the model list narrows them. */
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /** Efforts of a model of the engine, or of the engine default (params cmsAi.engineEfforts). */
    public static function efforts(string $engine, string $model): array
    {
        if ($model !== '') {
            foreach (self::forEngine($engine) as $item) {
                if ($item['id'] === $model) {
                    return $item['efforts'];
                }
            }
            return [];
        }
        return array_values(array_intersect(self::EFFORTS, (array)self::setting('engineEfforts', $engine, [])));
    }

    public static function allowed(string $engine, string $model): bool
    {
        return in_array($model, array_column(self::forEngine($engine), 'id'), true);
    }

    /** Context window of a model in tokens (params: model 'context', else cmsAi.engineContext[engine]); 0 if unknown. */
    public static function contextWindow(string $engine, string $model): int
    {
        if ($model !== '' && isset(self::models()[$model]['context'])) {
            return (int)self::models()[$model]['context'];
        }
        return (int)self::setting('engineContext', $engine, 0);
    }

    public static function title(string $model): string
    {
        return (string)(self::models()[$model]['title'] ?? $model);
    }

    /**
     * Reference cost in USD: the engine's own figure when it reported one for every call,
     * else the catalog price; [null, null] when neither is known.
     *
     * @return array [float|null $usd, string|null $source]
     */
    public static function estimate(string $model, int $input, int $cached, int $output, ?float $engineCost): array
    {
        if ($engineCost !== null) {
            return [round($engineCost, 6), 'engine'];
        }
        $price = self::models()[$model] ?? null;
        if (!$price || !isset($price['input'], $price['output'])) {
            return [null, null];
        }
        $cachedPrice = $price['cached'] ?? $price['input'];
        $usd = (max(0, $input - $cached) * $price['input'] + $cached * $cachedPrice + $output * $price['output']) / 1000000;
        return [round($usd, 6), 'catalog'];
    }
}
