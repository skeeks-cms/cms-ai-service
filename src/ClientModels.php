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
 *
 * What a model is not for is said in its row, everything is allowed by default:
 *
 *     'fast' => ['title' => 'Быстрая', …, 'site' => false],   // not in a project whose site is open: it does not cope with one
 *     'strong' => ['title' => 'Сильная', …, 'gift' => false,  // not for a service that has had nothing but the free units of a new person
 *         'letIn' => false],                                 // nor for one an employee let in («Впустить») with nothing added since
 *
 * Such a model stays in the list with the reason and is refused by the service (ensure()). A new chat takes a fitting one by itself. A
 * chat that already works with it is never moved to another in silence: the window offers the fitting one and says so, an order without a
 * model or with the former one is refused. An employee in the CRM is only told (hints()).
 */
final class ClientModels
{
    /** @return array<string,array{title:string,engine:string,model:string,effort:string,site:bool,gift:bool,letIn:bool}> */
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
            $result[$code] = ['title' => trim((string)$row['title']), 'engine' => (string)$row['engine'], 'model' => (string)$row['model'], 'effort' => (string)$row['effort'],
                'site' => ($row['site'] ?? true) !== false, 'gift' => ($row['gift'] ?? true) !== false, 'letIn' => ($row['letIn'] ?? true) !== false];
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

    /**
     * What the rules of the models depend on: `site` — the project's site is open to the person, `units` — where the units of the payer come
     * from (UnitAccount::origin). Each is asked only when some model has a rule for it.
     */
    private static function facts(?array $chat, ?int $project, ?bool $site = null): array
    {
        $all = self::all();
        $ruled = static fn(string $rule): bool => in_array(false, array_column($all, $rule), true);
        $facts = ['site' => false, 'units' => null];
        $project = $chat !== null ? (int)$chat['ai_project_id'] : $project;
        if ($ruled('site')) {
            $facts['site'] = $site ?? ($project && ($state = ProjectTargets::state($project, (int)\Yii::$app->user->id)) !== null && $state['closed'] === null);
        }
        if ($ruled('gift') || $ruled('letIn')) {
            // The personal profile without a service gets the gift with its first message.
            $account = Space::current() === Space::PERSONAL ? null : UnitGate::accountFor((int)($chat['site_id'] ?? 0), $chat);
            $facts['units'] = Space::current() === Space::PERSONAL ? UnitAccount::GIFT : ($account === null ? null : UnitAccount::origin($account));
        }
        return $facts;
    }

    /** Why the model is not for this chat: `site`, `units`; null — it is. */
    private static function closed(array $model, array $facts): ?string
    {
        if ($facts['site'] && !$model['site']) {
            return 'site';
        }
        return ($facts['units'] === UnitAccount::GIFT && !$model['gift']) || ($facts['units'] === UnitAccount::LET_IN && !$model['letIn']) ? 'units' : null;
    }

    /** The name the window has chosen: the chat's own or the default one, or, when that one is not for this chat, a fitting one; null — none. */
    private static function offered(?array $chat, array $facts): ?string
    {
        $all = self::all();
        $code = self::codeOf($chat);
        if ($code === null || self::closed($all[$code], $facts) === null) {
            return $code;
        }
        $fit = array_filter($all, static fn(array $m): bool => ($chat === null || $m['engine'] === $chat['engine']) && self::closed($m, $facts) === null);
        $default = (string)(Clients::params()['defaultModel'] ?? '');
        return isset($fit[$default]) ? $default : array_key_first($fit);
    }

    /** The reason in full and in two words for the list. */
    private static function reason(string $why, ?string $offered): array
    {
        $instead = $offered === null ? null : self::all()[$offered]['title'];
        return $why === 'site'
            ? ['reason' => $instead === null ? 'Для работы с сайтом эта модель не подходит.' : 'Для работы с сайтом нужна «' . $instead . '».', 'note' => 'не для сайта']
            : ['reason' => 'Эта модель доступна после выбора тарифа.' . ($instead === null ? '' : ' Сейчас можно работать на «' . $instead . '».'), 'note' => 'с тарифом'];
    }

    /** Refuses an order with a model that is not for this chat (null — a new one in $project). A repeat of an accepted order is not asked about. */
    public static function ensure(string $code, ?array $chat, ?int $project = null): void
    {
        $facts = self::facts($chat, $project);
        $why = self::closed(self::all()[$code], $facts);
        if ($why !== null) {
            throw new ConflictHttpException(self::reason($why, self::offered($chat, $facts))['reason']);
        }
    }

    /** What a new chat in the project runs on: [engine, model], null — no model for it. */
    public static function start(?int $project, ?bool $site = null): ?array
    {
        $code = self::offered(null, self::facts(null, $project, $site));
        return $code === null ? null : [self::all()[$code]['engine'], self::all()[$code]['model']];
    }

    /**
     * For the window of an employee in a project whose site is open: [engine, model ('' — the default one), effort (null — any), text] of the
     * models clients do not get for a site. A word of advice only.
     */
    public static function hints(array $engines): array
    {
        $all = self::all();
        $result = [];
        foreach (array_filter($all, static fn(array $m): bool => !$m['site'] && in_array($m['engine'], $engines, true)) as $m) {
            $fit = array_filter($all, static fn(array $o): bool => $o['site'] && $o['engine'] === $m['engine']);
            $id = ModelCatalog::resolve($m['engine'], $m['model']);
            // One model under two names differs by its effort only.
            $twin = (bool)array_filter($fit, static fn(array $o): bool => ModelCatalog::resolve($o['engine'], $o['model']) === $id);
            $default = (string)(Clients::params()['defaultModel'] ?? '');
            $better = $twin || !$fit ? null : ModelCatalog::title(ModelCatalog::resolve($m['engine'], ($fit[$default] ?? reset($fit))['model']));
            foreach (array_unique([$id, ModelCatalog::resolve($m['engine'], '') === $id ? '' : $id]) as $model) {
                $result[] = ['engine' => $m['engine'], 'model' => $model, 'effort' => $twin ? $m['effort'] : null,
                    'text' => 'С сайтом эта модель справляется хуже.' . ($better !== null ? ' Лучше подойдёт «' . $better . '».' : ($twin ? ' Лучше выбрать более глубокие рассуждения.' : ''))];
            }
        }
        return $result;
    }

    /** What an order with this name runs on; the empty name — the chat's own, in a new chat (of $project) the default that is for it. */
    public static function resolve(string $code, ?array $chat, ?int $project = null): array
    {
        $code = $code !== '' ? $code : (string)($chat === null ? self::offered(null, self::facts(null, $project)) : self::codeOf($chat));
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
        return ['code' => $code] + $model;
    }

    /** The choice for the window: [code, title, available — in this chat], of a model that is not for it also `reason` and `note`. */
    private static function choice(?array $chat, array $facts, ?string $offered): array
    {
        $result = [];
        foreach (self::all() as $code => $m) {
            $same = $chat === null || $m['engine'] === $chat['engine'];
            $why = $same ? self::closed($m, $facts) : null;
            $result[] = ['code' => $code, 'title' => $m['title'], 'available' => $same && $why === null] + ($why === null ? [] : self::reason($why, $offered));
        }
        return $result;
    }

    /** What of the state of a chat (ChatApi::chat, blank) a client gets: a list of what is given, so a new field stays closed until it is here. */
    private const STATE = ['chatId', 'title', 'limitNotice', 'units', 'approval', 'actions', 'project', 'projectNotice', 'moving', 'movingTo', 'history', 'files', 'pending',
        'proposal', 'run', 'events', 'steps', 'runStats', 'context', 'resume', 'lastEventId', 'workspace'];

    public static function state(array $state, ?array $chat): array
    {
        $target = $state['project']['target'] ?? null;
        $facts = self::facts($chat, null, is_array($target) && ($target['closed'] ?? null) === null);
        $own = self::codeOf($chat);
        $offered = self::offered($chat, $facts);
        $result = array_intersect_key($state, array_flip(self::STATE)) + ['models' => self::choice($chat, $facts, $offered), 'model' => $offered ?? $own, 'modelNotice' => null];
        if ($chat !== null && $own !== null && $own !== $offered) {
            // The chat has worked with another one: it is said, not changed in silence.
            $why = self::closed(self::all()[$own], $facts);
            $title = self::all()[$own]['title'];
            $result['modelNotice'] = ($why === 'site' ? 'Для работы с сайтом «' . $title . '» не подходит.' : 'Модель «' . $title . '» доступна после выбора тарифа.')
                . ($offered === null ? ' Начните новый чат.' : ' Следующее поручение выполнит «' . self::all()[$offered]['title'] . '».');
        }
        if (is_array($result['project'] ?? null)) {
            unset($result['project']['links']);
        }
        if (is_array($result['context'] ?? null)) {
            $result['context'] = array_intersect_key($result['context'], ['known' => 1, 'percent' => 1, 'compacting' => 1]);
        }
        return $result;
    }
}
