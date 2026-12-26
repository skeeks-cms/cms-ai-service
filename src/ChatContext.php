<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * The window of a chat as it is: how much its model holds, when the program folds the history up and whether the chat has grown so large that it is worth
 * a word. The numbers are the executor's (agentFinish.usage.context: window, compactAt, source), told by the program or taken from the supplier's
 * description; the catalog of the installation answers only when nobody has told anything.
 *
 *     'cmsAi' => ['context' => ['hintTokens' => 300000]]   // from here on an employee is told; 0 — never
 */
final class ChatContext
{
    public const HINT_TOKENS = 300000;
    /** Whose number it is, for the panel. */
    private const SOURCES = ['engine' => 'Размер окна сообщил движок.', 'docs' => 'Размер окна — из описания модели у поставщика: программа его не сообщает.',
        'settings' => 'Размер окна задан в настройках исполнителя.', 'catalog' => 'Размер окна — из настроек CRM.'];
    /** Programs that can be asked to fold the history up (skeeks-ai-runner, src/folder/context.mjs). */
    private const FOLDING = ['codex', 'claude', 'antigravity'];

    /** @return array{window:int,source:?string,note:string,compactAt:int} */
    public static function window(array $context, string $engine, string $model): array
    {
        $window = (int)($context['window'] ?? 0);
        $source = $window > 0 ? (isset(self::SOURCES[$context['source'] ?? '']) ? $context['source'] : 'engine') : null;
        if ($window <= 0 && ($window = ModelCatalog::contextWindow($engine, $model)) > 0) {
            $source = 'catalog';
        }
        $at = (int)($context['compactAt'] ?? 0);
        // An executor that does not tell the point: the end of the window, as before.
        return ['window' => $window, 'source' => $source, 'note' => self::SOURCES[$source] ?? '', 'compactAt' => $window <= 0 ? 0 : ($at > 0 && $at <= $window ? $at : (int)floor($window * 0.95))];
    }

    public static function folds(string $engine): bool
    {
        return in_array(ModelCatalog::family($engine), self::FOLDING, true);
    }

    /** For an employee whose chat has grown: ['text', 'compact' — the history can be folded up here]; null — nothing to say. Nothing is refused. */
    public static function hint(int $used, string $engine): ?array
    {
        $from = ((array)(Yii::$app->params['cmsAi']['context'] ?? []))['hintTokens'] ?? self::HINT_TOKENS;
        $from = is_numeric($from) && (int)$from >= 0 ? (int)$from : self::HINT_TOKENS;
        if ($from === 0 || $used < $from || Space::isClient()) {
            return null;
        }
        $folds = self::folds($engine);
        return ['compact' => $folds, 'text' => 'Чат стал большим: помощник каждый раз перечитывает его целиком, поэтому ответы дольше и дороже. '
            . ($folds ? 'Можно сжать переписку или начать новый чат.' : 'Новую тему лучше начать в новом чате.')];
    }
}
