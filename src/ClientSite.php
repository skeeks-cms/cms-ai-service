<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\models\CmsOauthRefreshToken;
use skeeks\cms\oauth2\services\OauthClientService;
use Yii;
use yii\base\InvalidArgumentException;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\web\UnauthorizedHttpException;

/**
 * The site with the chat of clients (skeeks-ai.ru) at the sign-in server of this CRM (platform-plan crm/ai-client.md, section 3;
 * step К1-2). It is one constant client of skeeks/cms-oauth2-server, made by a console command; people sign in and agree on the
 * server's own screens, the site gets a key of the person for the resource RESOURCE with the only scope SCOPE.
 *
 * The key opens the interface of the chat (ClientApiController) and nothing else, and nothing else opens the interface: the
 * token must be of this resource, with this scope and issued to this client. Clients register themselves at the sign-in server, so a
 * token of another application is refused here though the person has agreed to it.
 */
final class ClientSite
{
    public const CLIENT_ID = 'skeeks-ai-site';
    public const RESOURCE = 'skeeks-ai';
    public const ROUTE = '/ai-client';
    public const SCOPE = 'skeeks-ai.chat';

    /**
     * The words of the sign-in server's short consent screen for this site (skeeks/cms-oauth2-server, `ownApps`): the site is the
     * owner's own, its client is made by the console command, so a person is not shown the screen for unknown applications.
     * The server shows it only for the addresses of params cmsAi.client.site.redirectUris (the same as `cms-ai-client/site
     * --redirect`), this resource and this scope; with no addresses in the params the ordinary screen stays.
     *
     * Every sentence is what the code does: the key opens ClientApiController only (token()); a client's run never gets the CRM
     * (RunCredentials::allowed); the words about employees are the ones of the chat window (cms-ai-client, client.js);
     * «Выйти» of the site withdraws the keys of the session (logout()).
     *
     * $own — words and addresses of an application of an Extension, over these: a key given to it does only what its `operations` name (allows()), whoever the person is.
     */
    public static function ownApp(array $params, array $own = []): array
    {
        return $own + [
            'title' => 'Войти в SkeekS AI',
            'modalLogin' => !$own,
            'access' => [
                'Сайт {site} получит доступ к вашим чатам, проектам и файлам SkeekS AI и сможет давать поручения помощнику от вашего имени.',
                'К другим данным {server} у сайта доступа не будет.',
            ],
            'notes' => ['Сотрудники SkeekS могут видеть вашу переписку и файлы, чтобы помогать вам и улучшать сервис.'],
            'revoke' => 'Закрыть доступ можно в любой момент: «Выйти» в меню сайта {site}.',
            'redirectUris' => array_values(array_filter(array_map('strval', (array)($params['cmsAi']['client']['site']['redirectUris'] ?? [])))),
            'resource' => self::RESOURCE,
            'scopes' => [self::SCOPE],
            // http://localhost of a development stand; a production site is https only.
            'allowLocalHttp' => defined('SKEEKS_LOCAL_STAND') && SKEEKS_LOCAL_STAND === true,
        ];
    }

    /** Sites whose keys open the interface: number => [name, operations — the only ones, null — all]. Ours and those of the extensions; no other client opens it. */
    public static function apps(): array
    {
        return [self::CLIENT_ID => ['name' => 'SkeekS AI', 'operations' => null]] + Extension::merged('apps');
    }

    public static function resourceUri(): string
    {
        return rtrim(Url::to([self::ROUTE], true), '/');
    }

    /** The live token of a request to the interface; anything else is 401, whatever is wrong with it. */
    public static function token(?string $authorization): CmsOauthAccessToken
    {
        $token = preg_match('/^Bearer\s+(\S+)$/iD', (string)$authorization, $m) ? CmsOauthAccessToken::findActiveByToken($m[1]) : null;
        // A token without a resource is of the time before resources: it is for REST and MCP only.
        if (!$token || !$token->resource || !$token->isForResource(self::resourceUri()) || !$token->hasScope(self::SCOPE)
            || !$token->client || !isset(self::apps()[$token->client->client_id]) || !(int)$token->client->is_active || !$token->cmsUser || !$token->cmsUser->is_active) {
            throw new UnauthorizedHttpException('Войдите снова.');
        }
        return $token;
    }

    /** May the key do this: one of an application of an Extension opens only what it is for, even when the door is open to the person. «Выйти» is everybody's. */
    public static function allows(CmsOauthAccessToken $token, string $operation): bool
    {
        $only = self::apps()[$token->client->client_id]['operations'] ?? null;
        return $only === null || $operation === 'logout' || in_array($operation, $only, true);
    }

    /** «Выйти»: this session of the person — its keys, the ones to renew it included; his other sessions go on. */
    public static function logout(CmsOauthAccessToken $token): void
    {
        $now = time();
        $family = $token->hasAttribute('refresh_token_family') ? (string)$token->refresh_token_family : '';
        CmsOauthAccessToken::getDb()->transaction(static function () use ($token, $family, $now): void {
            $own = ['client_id' => $token->client_id, 'cms_user_id' => $token->cms_user_id, 'revoked_at' => null];
            CmsOauthAccessToken::updateAll(['revoked_at' => $now], $own + ($family !== '' ? ['refresh_token_family' => $family] : ['id' => $token->id]));
            $family !== '' && CmsOauthRefreshToken::updateAll(['revoked_at' => $now], $own + ['family_id' => $family]);
        });
    }

    // ---------- the console ----------

    public static function client(string $id = self::CLIENT_ID): ?CmsOauthClient
    {
        return isset(self::apps()[$id]) ? CmsOauthClient::find()->andWhere(['client_id' => $id])->one() : null;
    }

    /**
     * Makes the client or changes it: the addresses it returns to (null — as they are), a new secret. Returns the secret when it has been
     * made — the only time it is known, the database keeps its hash. A changed secret or address does not end the sessions.
     *
     * @param string[]|null $redirectUris exact addresses; https only, http — a computer's own address on a stand
     */
    public static function save(?array $redirectUris, bool $newSecret, string $id = self::CLIENT_ID): ?string
    {
        if (!isset(self::apps()[$id])) {
            throw new InvalidArgumentException('Нет такого сайта: ' . $id . '. Есть: ' . implode(', ', array_keys(self::apps())) . '.');
        }
        $client = self::client($id);
        if ($redirectUris === null && !$client) {
            throw new InvalidArgumentException('Укажите адрес возврата: --redirect=https://…');
        }
        $service = new OauthClientService(['server' => Yii::$app->get('oauth2Server')]);
        foreach ($redirectUris ?? [] as $uri) {
            $stand = defined('SKEEKS_LOCAL_STAND') && SKEEKS_LOCAL_STAND === true;
            if (!$service->isAllowedRedirectUri($uri) || (!$stand && !str_starts_with($uri, 'https://'))) {
                throw new InvalidArgumentException('Адрес возврата должен начинаться с https:// и быть без логина и решётки: ' . $uri);
            }
        }
        $client ??= new CmsOauthClient(['client_id' => $id, 'name' => self::apps()[$id]['name'], 'created_at' => time(), 'is_active' => 1]);
        $secret = $client->isNewRecord || $newSecret ? Yii::$app->security->generateRandomString(48) : null;
        if ($redirectUris !== null) {
            $client->redirect_uris = Json::encode(array_values(array_unique($redirectUris)));
        }
        if ($secret !== null) {
            $client->secret_hash = password_hash($secret, PASSWORD_DEFAULT);
        }
        // Fixed: whatever other resources appear at the server, this client never asks for them.
        $client->scopes = Json::encode([self::SCOPE]);
        $client->scope_mode = CmsOauthClient::SCOPE_MODE_FIXED;
        $client->updated_at = time();
        if (!$client->save()) {
            throw new \RuntimeException('Клиент сервера входа не сохранён: ' . implode(' ', $client->getFirstErrors()));
        }
        return $secret;
    }
}
