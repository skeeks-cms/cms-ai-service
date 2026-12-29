<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * Models as a client sees them (platform-plan crm/ai-client.md, section 8, decision 3): a plain name and nothing of the engine
 * behind it. params cmsAi.client.models — code => [title, engine, model, effort], in the order they are shown; the first or
 * cmsAi.client.defaultModel is chosen for a new chat. A row whose engine, model or effort this installation does not have is left out.
 *
 * A chat keeps its engine profile, as every chat; of the names those of the same engine can be chosen in it.
 *
 * A model may be marked as not for a project whose site is open to the person (it does not cope with one); by default every model is for it:
 *
 *     'fast' => ['title' => 'Быстрая', …, 'site' => false],
 *
 * Such a model stays in the list with the reason and is refused by the service (ensure()). A new chat takes a fitting one by itself. A
 * chat that already works with it is never moved to another in silence: the window offers the fitting one and says so, an order without a
 * model or with the former one is refused. An employee in the CRM is only told (hints()).
 *
 * A model that does not see pictures names another one of its engine for them:
 *
 *     'standard' => ['title' => 'SkeekS AI', 'engine' => 'claude-deepseek', 'model' => 'deepseek-v4-pro', 'pictures' => 'deepseek-flash'],
 *
 * A chat with a picture of the person, sent now or before, works on that one from there on: he asks about it in later messages too, and a
 * model that gets «unsupported image» instead makes the answer up. The name he sees is the same, the units go by the price of the model that works.
 */
final class ClientModels
{
    /** A chat begun on a connection that is not offered any more (Clients::worksOn too): it can be read, nothing new runs in it. */
    public const GONE = 'Этот чат начат на прежней модели, она больше не работает. Читать его можно, а новое поручение отправьте в новом чате.';

    /** @return array<string,array{title:string,engine:string,model:string,effort:string,site:bool,pictures:string}> */
    public static function all(): array
    {
        // Only what the server of the service has: another model could only be refused there.
        $server = Servers::known(Space::current());
        return $server === null ? self::configured() : array_filter(self::configured(), static fn(array $m): bool => Servers::has($server, $m['engine'], $m['model']));
    }

    /** The same of the settings alone, whatever server the service is on. */
    public static function configured(): array
    {
        $result = [];
        $engines = AiAccess::commonEngineKeys();
        foreach ((array)(Clients::params()['models'] ?? []) as $code => $row) {
            $row = (array)$row + ['title' => '', 'engine' => '', 'model' => '', 'effort' => ''];
            if (!is_string($code) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $code) || trim((string)$row['title']) === '' || !in_array($row['engine'], $engines, true) || !Clients::worksOn($row['engine'])
                || ($row['model'] !== '' && !ModelCatalog::allowed($row['engine'], $row['model']))
                || ($row['effort'] !== '' && !in_array($row['effort'], ModelCatalog::efforts($row['engine'], $row['model']), true))) {
                continue;
            }
            $result[$code] = ['title' => trim((string)$row['title']), 'engine' => (string)$row['engine'], 'model' => (string)$row['model'], 'effort' => (string)$row['effort'],
                'site' => ($row['site'] ?? true) !== false, 'pictures' => self::seeing($code, $row)];
        }
        return $result;
    }

    /** The model for chats with pictures; one this installation does not have is a mistake of the settings, told in the log. */
    private static function seeing(string $code, array $row): string
    {
        $model = is_string($row['pictures'] ?? null) ? $row['pictures'] : '';
        if ($model !== '' && !ModelCatalog::allowed($row['engine'], $model)) {
            Yii::error('SkeekS AI: cmsAi.client.models.' . $code . '.pictures is not a model of ' . $row['engine'] . '.', self::class);
            return '';
        }
        return $model;
    }

    /** $chosen (resolve()) for an order with these files in this chat (null — a new one): the seeing model when a picture is among the person's files. */
    public static function forFiles(array $chosen, ?array $chat, array $files): array
    {
        if ($chosen['pictures'] === '' || $chosen['pictures'] === $chosen['model']) {
            return $chosen;
        }
        $names = array_map(static fn(array $f): string => (string)($f['name'] ?? ''), $files);
        if ($chat !== null) {
            $names = array_merge($names, (new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')
                ->where(['m.chat_id' => $chat['id'], 'm.role' => 'user'])->select('a.name')->column());
        }
        foreach ($names as $name) {
            if (Workspace::inline(Workspace::mime($name))) {
                return ['model' => $chosen['pictures'], 'effort' => ''] + $chosen;
            }
        }
        return $chosen;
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

    /** Is the site of the chat's project (null — of $project) open to the person; asked only when some model is not for a site. */
    private static function siteOpen(?array $chat, ?int $project): bool
    {
        $project = $chat !== null ? (int)$chat['ai_project_id'] : $project;
        return $project && in_array(false, array_column(self::all(), 'site'), true)
            && ($state = ProjectTargets::state($project, (int)\Yii::$app->user->id)) !== null && $state['closed'] === null;
    }

    /** The name the window has chosen: the chat's own or the default one, or, when that one is not for this chat, a fitting one; null — none. */
    private static function offered(?array $chat, bool $site): ?string
    {
        $all = self::all();
        $code = self::codeOf($chat);
        if ($code === null || !$site || $all[$code]['site']) {
            return $code;
        }
        $fit = array_filter($all, static fn(array $m): bool => ($chat === null || $m['engine'] === $chat['engine']) && $m['site']);
        $default = (string)(Clients::params()['defaultModel'] ?? '');
        return isset($fit[$default]) ? $default : array_key_first($fit);
    }

    /** Why a model is closed: in full, and in two words for the list. */
    private static function reason(?string $offered): array
    {
        return ['reason' => $offered === null ? 'Для работы с сайтом эта модель не подходит.' : 'Для работы с сайтом выберите «' . self::all()[$offered]['title'] . '».', 'note' => 'не для сайта'];
    }

    /** Refuses an order with a model that is not for this chat (null — a new one in $project). A repeat of an accepted order is not asked about. */
    public static function ensure(string $code, ?array $chat, ?int $project = null): void
    {
        if (!self::all()[$code]['site'] && self::siteOpen($chat, $project)) {
            throw new ConflictHttpException(self::reason(self::offered($chat, true))['reason']);
        }
    }

    /** What a new chat runs on, $site — the site of its project is open: [engine, model], null — no model for it. */
    public static function start(bool $site): ?array
    {
        $code = self::offered(null, $site);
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
        $code = $code !== '' ? $code : (string)($chat === null ? self::offered(null, self::siteOpen(null, $project)) : self::codeOf($chat));
        $model = self::all()[$code] ?? null;
        if ($code === '') {
            throw new ConflictHttpException($chat === null ? 'SkeekS AI сейчас недоступен. Попробуйте позже.' : self::GONE);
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
    private static function choice(?array $chat, bool $site, ?string $offered): array
    {
        $result = [];
        foreach (self::all() as $code => $m) {
            $same = $chat === null || $m['engine'] === $chat['engine'];
            $closed = $same && $site && !$m['site'];
            $result[] = ['code' => $code, 'title' => $m['title'], 'available' => $same && !$closed] + ($closed ? self::reason($offered) : []);
        }
        return $result;
    }

    /** What of the state of a chat (ChatApi::chat, blank) a client gets: a list of what is given, so a new field stays closed until it is here. */
    private const STATE = ['chatId', 'title', 'limitNotice', 'engineLimits', 'units', 'approval', 'actions', 'project', 'projectNotice', 'moving', 'movingTo', 'history', 'files', 'pending',
        'proposal', 'memoryProposal', 'brief', 'run', 'events', 'steps', 'runStats', 'context', 'resume', 'lastEventId', 'workspace'];

    public static function state(array $state, ?array $chat): array
    {
        $target = $state['project']['target'] ?? null;
        $site = is_array($target) && ($target['closed'] ?? null) === null;
        $own = self::codeOf($chat);
        $offered = self::offered($chat, $site);
        $result = array_intersect_key($state, array_flip(self::STATE)) + ['models' => self::choice($chat, $site, $offered), 'model' => $offered ?? $own, 'modelNotice' => null];
        if ($chat !== null && $own === null) {
            $result['modelNotice'] = self::GONE;
        }
        if ($chat !== null && $own !== null && $own !== $offered) {
            // The chat has worked with another one: it is said, not changed in silence.
            $result['modelNotice'] = 'Для работы с сайтом «' . self::all()[$own]['title'] . '» не подходит.'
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
