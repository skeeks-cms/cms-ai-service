<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * Warnings of the unit account for people (platform-plan crm/ai-units.md, sections 6.1 and 6.2; step У2-5).
 *
 * Two thresholds, both parameters of the project:
 *
 * - the balance is below a share of the units granted in the current term (warnShare, 0.2 by default);
 * - the term ends within warnDays days (3 by default): the remainder will burn.
 *
 *     'cmsAi' => ['units' => ['warnShare' => 0.2, 'warnDays' => 3]]
 *
 * The window shows the warning as a line above the composer while the account accepts orders (a refusal says more and
 * wins). Notifications to the person responsible for the service use the same thresholds.
 */
final class UnitNotice
{
    public const WARN_SHARE = 0.2;
    public const WARN_DAYS = 3;

    public static function warnShare(): float
    {
        $value = Yii::$app->params['cmsAi']['units']['warnShare'] ?? null;
        return is_numeric($value) && (float)$value >= 0 && (float)$value <= 1 ? (float)$value : self::WARN_SHARE;
    }

    public static function warnDays(): int
    {
        $value = Yii::$app->params['cmsAi']['units']['warnDays'] ?? null;
        return is_numeric($value) && (int)$value >= 0 ? (int)$value : self::WARN_DAYS;
    }

    /** The balance (UnitGate::summary) is positive but below the share of the granted units of the term. */
    public static function low(array $summary): bool
    {
        $granted = (int)($summary['granted'] ?? 0);
        $balance = (int)($summary['balance'] ?? 0);
        return $granted > 0 && $balance > 0 && $balance < $granted * self::warnShare();
    }

    /** The term ends within warnDays days (and has not ended yet). */
    public static function expiring(array $summary, ?int $now = null): bool
    {
        $now ??= time();
        $end = $summary['termEnd'] ?? null;
        return $end !== null && (int)$end > $now && (int)$end - $now <= self::warnDays() * 86400;
    }

    /** The line above the composer, or null: «Осталось 1,6 млн юнитов из 10 млн. Срок услуги — до 20 января». */
    public static function warning(array $summary, ?int $now = null): ?string
    {
        $lines = [];
        $end = $summary['termEndText'] ?? null;
        if (self::expiring($summary, $now)) {
            $lines[] = 'Услуга SkeekS AI действует до ' . $end . ', неизрасходованные юниты сгорят.';
        }
        if (self::low($summary)) {
            $lines[] = 'Осталось ' . self::number((int)$summary['balance']) . ' юнитов из ' . self::number((int)$summary['granted']) . '.'
                . ($end !== null && !self::expiring($summary, $now) ? ' Срок услуги — до ' . $end . '.' : '');
        }
        return $lines ? implode(' ', array_reverse($lines)) : null;
    }

    /** Numbers as the window writes them: «950», «33 тыс.», «8,4 млн». */
    public static function number(int $n): string
    {
        $abs = abs($n);
        $short = static fn(float $v): string => str_replace('.', ',', rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.'));
        $text = $abs >= 1000000 ? $short($abs / 1000000) . ' млн' : ($abs >= 1000 ? $short($abs / 1000) . ' тыс.' : (string)$abs);
        return ($n < 0 ? '−' : '') . $text;
    }
}
