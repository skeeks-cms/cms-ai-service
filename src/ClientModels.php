<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * Models as a client sees them (platform-plan crm/ai-client.md, section 8, decision 3): a plain name and nothing of the engine
 * behind it. params cmsAi.client.models — code => [title, engine, model, effort], in the order they are shown; the first or
 * cmsAi.client.defaultModel is chosen for a new chat. A row whose engine, model or effort this installation does not have is left out.
 *
 * A chat keeps its engine profile, as every chat; of the names those of the same engine can be chosen in it.
 */
final class ClientModels
{
    /** @return array<string,array{title:string,engine:string,model:string,effort:string}> */
    public static function all(): array
    {
        $result = [];
        $engines = AiAccess::engineKeys();
        foreach ((array)(Clients::params()['models'] ?? []) as $code => $row) {
            $row = (array)$row + ['title' => '', 'engine' => '', 'model' => '', 'effort' => ''];
            if (!is_string($code) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $code) || trim((string)$row['title']) === '' || !in_array($row['engine'], $engines, true)
                || ($row['model'] !== '' && !ModelCatalog::allowed($row['engine'], $row['model']))
                || ($row['effort'] !== '' && !in_array($row['effort'], ModelCatalog::efforts($row['engine'], $row['model']), true))) {
                continue;
            }
            $result[$code] = ['title' => trim((string)$row['title']), 'engine' => (string)$row['engine'], 'model' => (string)$row['model'], 'effort' => (string)$row['effort']];
        }
        return $result;
    }

    /** @return string[] */
    public static function engines(): array
    {
        return array_values(array_unique(array_column(self::all(), 'engine')));
    }

    /** The code a chat works with (null — a new chat), null — none of the names fits it any more. */
    public static function codeOf(?array $chat): ?string
    {
        $all = self::all();
        $default = (string)(Clients::params()['defaultModel'] ?? '');
        if ($chat === null) {
            return isset($all[$default]) ? $default : (array_key_first($all));
        }
        $same = array_filter($all, static fn(array $m): bool => $m['engine'] === $chat['engine']);
        foreach ($same as $code => $m) {
            if ($m['model'] === (string)($chat['model'] ?? '') && $m['effort'] === (string)($chat['effort'] ?? '')) {
                return $code;
            }
        }
        return isset($same[$default]) ? $default : array_key_first($same);
    }

    /** What an order with this name runs on; the empty name — the chat's own or the default. */
    public static function resolve(string $code, ?array $chat): array
    {
        $code = $code !== '' ? $code : (string)self::codeOf($chat);
        $model = self::all()[$code] ?? null;
        if ($code === '') {
            throw new ConflictHttpException($chat === null ? 'SkeekS AI сейчас недоступен. Попробуйте позже.' : 'Модель этого чата больше не предлагается. Начните новый чат.');
        }
        if ($model === null) {
            throw new BadRequestHttpException('Выберите модель из списка.');
        }
        if ($chat !== null && $model['engine'] !== $chat['engine']) {
            throw new ConflictHttpException('В этом чате модель «' . $model['title'] . '» недоступна. Начните новый чат, чтобы работать с ней.');
        }
        return $model;
    }

    /** The choice for the window: [code, title, available — in this chat]. */
    public static function choice(?array $chat): array
    {
        $result = [];
        foreach (self::all() as $code => $m) {
            $result[] = ['code' => $code, 'title' => $m['title'], 'available' => $chat === null || $m['engine'] === $chat['engine']];
        }
        return $result;
    }

    /** What of the state of a chat (ChatApi::chat, blank) a client gets: a list of what is given, so a new field stays closed until it is here. */
    private const STATE = ['chatId', 'title', 'limitNotice', 'units', 'approval', 'actions', 'project', 'projectNotice', 'moving', 'movingTo', 'history', 'files', 'pending',
        'proposal', 'run', 'events', 'steps', 'runStats', 'context', 'lastEventId', 'workspace'];

    public static function state(array $state, ?array $chat): array
    {
        $result = array_intersect_key($state, array_flip(self::STATE)) + ['models' => self::choice($chat), 'model' => self::codeOf($chat)];
        if (is_array($result['project'] ?? null)) {
            unset($result['project']['links']);
        }
        if (is_array($result['context'] ?? null)) {
            $result['context'] = array_intersect_key($result['context'], ['known' => 1, 'percent' => 1, 'compacting' => 1]);
        }
        return $result;
    }
}
