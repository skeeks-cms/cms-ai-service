<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Whether SkeekS AI works on this installation and who may use it.
 *
 * The installation turns SkeekS AI on with project params (none of them is a secret):
 *
 *     'cmsAi' => [
 *         'executorUrl' => 'https://…:18764',          // the executor service of this installation
 *         'engines' => ['codex', 'opencode'],          // engine profiles the executor offers
 *         'bridgeKeyFile' => '@root/frontend/runtime/skeeks-ai-bridge.key', // default
 *         'models' => [...], 'engineModels' => [...], 'engineEfforts' => [...], 'engineContext' => [...],
 *     ]
 *
 * The shared key between the site and the executor is read from the environment variable
 * SKEEKS_AI_BRIDGE_KEY or from bridgeKeyFile; it never lives in params. Without an executor
 * address, an engine or the key SkeekS AI is off: no panel, no button, no runs, no AI tools.
 *
 * Rights (RBAC, registered by this package, given to administrators by rbac/init):
 * PERMISSION — the panel and every chat operation; enginePermission($engine) — new chats and
 * runs on that engine profile. Both are required to give an order.
 * A profile with people named in params cmsAi.engineUsers (engineUsers()) has no permission at all: the list decides.
 */
final class AiAccess
{
    public const PERMISSION = 'cmsAi/use';
    public const ENGINE_PERMISSION_PREFIX = 'cmsAi/engine/';
    public const DEFAULT_KEY_FILE = '@root/frontend/runtime/skeeks-ai-bridge.key';
    public const KEY_ENV = 'SKEEKS_AI_BRIDGE_KEY';

    /**
     * Engine profiles from params cmsAi.engines: a list ['codex', 'opencode'] or a map
     * ['codex' => true, 'opencode' => false]; false or null switches a profile off.
     * The pilot format with user ID lists ['opencode' => [1]] is read as "on": who may use
     * the engine is decided by its permission now.
     *
     * The test engine of the executor (`test`, `test-<profile>`: directives in the message, no model) is never offered to
     * employees: it is a profile only with the explicit switch `cmsAi.testEngine => true` (a stand set up for checks).
     *
     * @return string[]
     */
    public static function engineKeys(?array $params = null): array
    {
        $ai = $params === null ? (Yii::$app->params['cmsAi'] ?? []) : ($params['cmsAi'] ?? []);
        $engines = $ai['engines'] ?? [];
        $tests = ($ai['testEngine'] ?? false) === true;
        $result = [];
        foreach ((array)$engines as $key => $value) {
            $engine = is_int($key) ? $value : $key;
            if (!is_string($engine) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $engine)) {
                continue;
            }
            if (!is_int($key) && ($value === false || $value === null)) {
                continue;
            }
            if (!$tests && self::isTestEngine($engine)) {
                continue;
            }
            $result[] = $engine;
        }
        return array_values(array_unique($result));
    }

    /**
     * A profile given to people by name — one person's own subscription, params cmsAi.engineUsers = ['antigravity' => [12]]:
     * only they (CmsUser ids) see it and work on it, whatever their role; rbac/init gives it to nobody, neither a client nor the
     * first site of the studio gets it. Null — an ordinary profile. A value that is not a list of numbers opens it to nobody.
     *
     * @return int[]|null
     */
    public static function engineUsers(string $engine, ?array $params = null): ?array
    {
        $ai = $params === null ? (Yii::$app->params['cmsAi'] ?? []) : ($params['cmsAi'] ?? []);
        $all = $ai['engineUsers'] ?? [];
        if (!is_array($all)) {
            return [];
        }
        if (!array_key_exists($engine, $all)) {
            return null;
        }
        return is_array($all[$engine]) ? array_values(array_filter($all[$engine], static fn($id): bool => is_int($id) && $id > 0)) : [];
    }

    /** Profiles not kept for named people: the only ones for permissions, clients and the studio's own work. @return string[] */
    public static function commonEngineKeys(?array $params = null): array
    {
        return array_values(array_filter(self::engineKeys($params), static fn(string $engine): bool => self::engineUsers($engine, $params) === null));
    }

    /** Whether the person may know of the profile at all: its limits and notifications; the right to work on it is engines(). */
    public static function seesEngine(string $engine, int $userId): bool
    {
        $users = self::engineUsers($engine);
        return $users === null || in_array($userId, $users, true);
    }

    /** The executor's test engine and its profiles: `test`, `test-<profile>`. */
    public static function isTestEngine(string $engine): bool
    {
        return $engine === 'test' || str_starts_with($engine, 'test-');
    }

    public static function enginePermission(string $engine): string
    {
        return self::ENGINE_PERMISSION_PREFIX . $engine;
    }

    public static function executorUrl(): string
    {
        return trim((string)(Yii::$app->params['cmsAi']['executorUrl'] ?? ''));
    }

    /**
     * Base address of the executor service (its points are /runs, /runs/{id}, /health/ready).
     * The pilot form ending with /agent-turn is accepted and means the same executor.
     */
    public static function executorBase(): string
    {
        $url = rtrim(self::executorUrl(), '/');
        if ($url !== '' && ($problem = self::executorTransportProblem($url)) !== null) {
            // The bridge key is never sent this way: runs close with «not set up», the log says why.
            Yii::error('SkeekS AI: ' . $problem, __METHOD__);
            return '';
        }
        return preg_replace('~/agent-turn$~D', '', $url) ?? $url;
    }

    /**
     * Why the bridge key must not go to this executor address, or null. The key and the run's access travel as
     * headers, so an executor on another machine is reached over HTTPS only; its certificate is checked by curl
     * against the system's CA list (the default, not switched off anywhere). Plain http is accepted for this
     * machine, Docker's host and private networks: a stand, an SSH tunnel.
     */
    public static function executorTransportProblem(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return 'адрес исполнителя cmsAi.executorUrl должен иметь вид https://узел:порт';
        }
        if ($scheme === 'https' || in_array($host, ['localhost', 'host.docker.internal'], true)) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        return 'исполнитель ' . $host . ' не на этой машине и не во внутренней сети: ключ связи по открытому http не отправляется, нужен https://';
    }

    /** The key shared with the executor, or '' when it is not configured. */
    public static function bridgeKey(): string
    {
        $env = getenv(self::KEY_ENV);
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }
        $file = Yii::getAlias((string)(Yii::$app->params['cmsAi']['bridgeKeyFile'] ?? self::DEFAULT_KEY_FILE), false);
        if (!$file || !is_file($file) || !is_readable($file)) {
            return '';
        }
        return trim((string)file_get_contents($file));
    }

    /** SkeekS AI is set up on this installation: executor, at least one engine and the key. */
    public static function configured(): bool
    {
        return self::executorUrl() !== '' && self::engineKeys() !== [] && self::bridgeKey() !== '';
    }

    /** The signed-in user may use SkeekS AI here: in the studio by the permission, in a client's space by Clients. */
    public static function allowed(): bool
    {
        if (Space::isClient()) {
            try {
                Clients::ensure();
                return true;
            } catch (\yii\web\HttpException $e) {
                return false;
            }
        }
        $user = Yii::$app->has('user') ? Yii::$app->user : null;
        return $user !== null && !$user->isGuest && self::configured() && $user->can(self::PERMISSION);
    }

    /**
     * For every entry point: 404 while SkeekS AI is off (nothing to find on this site),
     * 403 for a guest or a user without the permission. In a client's space the permission means nothing: Clients decides.
     */
    public static function ensure(): void
    {
        if (Space::isClient()) {
            Clients::ensure();
            return;
        }
        if (!self::configured()) {
            throw new NotFoundHttpException();
        }
        $user = Yii::$app->user;
        if ($user->isGuest || !$user->can(self::PERMISSION)) {
            throw new ForbiddenHttpException('Нет доступа к SkeekS AI.');
        }
    }

    /**
     * Engine profiles the user may choose: configured ones with their permission or named for the user (engineUsers); in a client's space — those behind the
     * names offered to clients (ClientModels).
     *
     * @return string[]
     */
    public static function engines(int $userId): array
    {
        if ($userId <= 0 || !self::configured()) {
            return [];
        }
        if (Space::isClient()) {
            return ClientModels::engines();
        }
        $auth = Yii::$app->authManager;
        $current = Yii::$app->has('user') && !Yii::$app->user->isGuest && (int)Yii::$app->user->id === $userId;
        $result = [];
        foreach (self::engineKeys() as $engine) {
            if (self::engineUsers($engine) !== null) {
                self::seesEngine($engine, $userId) && $result[] = $engine;
                continue;
            }
            $permission = self::enginePermission($engine);
            if ($current ? Yii::$app->user->can($permission) : $auth->checkAccess($userId, $permission)) {
                $result[] = $engine;
            }
        }
        return $result;
    }

    /**
     * Engine profiles of params cmsAi.engines whose permission does not exist yet: rbac/init was not run after the
     * profile was added. Such a profile is in no one's list (engines()); the permission is never created here on the
     * fly — permissions are written only by rbac/init from rbacConfig(), and who gets them is the administrators' choice.
     *
     * @return string[]
     */
    public static function enginesWithoutPermission(): array
    {
        $auth = Yii::$app->authManager;
        return array_values(array_filter(self::commonEngineKeys(), static fn(string $engine) => $auth->getPermission(self::enginePermission($engine)) === null));
    }

    /**
     * RBAC items for authManager.config (read by rbac/init): the SkeekS AI permission and one
     * permission per configured engine profile (but those of engineUsers), all given to administrators. Run rbac/init
     * again after adding an engine to params or opening SkeekS AI to clients (ClientView::PERMISSION exists only then).
     */
    public static function rbacConfig(array $params): array
    {
        $permissions = [[
            'name' => self::PERMISSION,
            'description' => 'SkeekS AI: открывать панель, вести свои чаты и давать поручения',
        ]];
        if (($params['cmsAi']['client']['enabled'] ?? false) === true) {
            $permissions[] = [
                'name' => ClientView::PERMISSION,
                'description' => 'SkeekS AI: смотреть переписку и файлы клиентов (только чтение, каждое открытие записывается)',
            ];
        }
        foreach (self::commonEngineKeys($params) as $engine) {
            $permissions[] = [
                'name' => self::enginePermission($engine),
                'description' => 'SkeekS AI: движок «' . $engine . '» для новых чатов и поручений',
            ];
        }
        return [
            'roles' => [[
                'name' => CmsManager::ROLE_ADMIN,
                'child' => ['permissions' => array_column($permissions, 'name')],
            ]],
            'permissions' => $permissions,
        ];
    }
}
