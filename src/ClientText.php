<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Words a client never gets: names of engines and models, the executor, the CRM, advice to call an administrator. A text of the
 * service or of the executor that has them is replaced as a whole — half a sentence without its subject helps nobody. What the
 * assistant itself has answered and what stands in «…» (a page, a file) is not touched.
 */
final class ClientText
{
    public const FAILED = 'Не получилось выполнить поручение. Повторите его чуть позже, а если не поможет, напишите нам.';
    public const STEP = 'Продолжаю работу';
    public const REFUSED = 'Не получилось. Повторите чуть позже, а если не поможет, напишите нам.';
    private const WORDS = '/исполнител|движ(ок|к)|(?<![\p{L}\p{N}])CRM(?![\p{L}\p{N}])|администратор|сотрудник|подписк|лимит\p{L}* подключени|usage limit|codex|claude|opencode|HTTP \d|skeeks-ai-runner/iu';

    public static function plain(string $text, string $instead): string
    {
        return self::technical($text) ? $instead : $text;
    }

    public static function technical(string $text): bool
    {
        $bare = (string)preg_replace('/«[^«»]*»/u', '«»', $text);
        if (preg_match(self::WORDS, $bare)) {
            return true;
        }
        foreach (ModelCatalog::models() as $id => $model) {
            foreach ([(string)$id, (string)($model['title'] ?? '')] as $name) {
                if ($name !== '' && mb_stripos($bare, $name) !== false) {
                    return true;
                }
            }
        }
        return false;
    }
}
