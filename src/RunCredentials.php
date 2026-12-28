<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthClient;
use Yii;
use yii\db\Query;
use yii\helpers\Json;

/**
 * Keys of one run on this installation (platform-plan crm/ai-quick-sites.md, section 2).
 *
 * - The key of the target `crm`: a short-lived REST token of the authenticated employee, instead of the interactive OAuth
 *   sign-in of the pilot service. It is bound to the REST resource and the employee, the API still checks his current rights.
 * - The link key: opens the bridge (ai-chat-store) for this run and nothing else. It is no OAuth token, so REST and MCP of
 *   the CRM do not know it. Made anew for every hand-over; only its sha256 is kept, in the run.
 */
final class RunCredentials
{
    public const CLIENT_ID = 'skeeks-ai-service';
    public const LIFETIME = 3600;

    /**
     * May the run have a key of the CRM: the one place that tells, asked when the run is made (ChatApi::createRun), at every
     * hand-over (RunJobHandler) and whenever the bridge reads the CRM (accessToken). Never in the mode «Подтверждать за меня»
     * and never for a client, whoever has written the order. Nor in a project an Extension has closed it in: words of a stranger are there.
     *
     * @param array $rows the run and, when it is at hand, its chat: one row of a client's is enough
     */
    public static function allowed(array ...$rows): bool
    {
        foreach ($rows as $row) {
            if (Space::of($row) !== null) {
                return false;
            }
        }
        if (Approval::ofRun($rows[0])) {
            return false;
        }
        foreach ($rows as $row) {
            $project = $row['ai_project_id'] ?? (isset($row['chat_id']) ? (new Query())->from(ChatApi::CHAT)->where(['id' => (int)$row['chat_id']])->select('ai_project_id')->scalar() : null);
            if ($project && Extension::any('closesCrm', (int)$project)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Issues a token in a web request of the employee; the resource URI needs the request host.
     * A run's token lives for its time limit plus an hour of waiting in the queue (ChatApi::createRun).
     */
    public static function issue(int $userId, int $lifetime = self::LIFETIME): string
    {
        // The executor calls the REST API, not the first (MCP) resource of the OAuth server.
        $rest = rtrim(\yii\helpers\Url::to(Yii::$app->cmsMcp->restResourceRoute, true), '/');
        $resource = Yii::$app->oauth2Server->getResource($rest);
        $plain = Yii::$app->security->generateRandomString(64);
        $token = new CmsOauthAccessToken([
            'created_at' => time(),
            'client_id' => self::client()->id,
            'cms_user_id' => $userId,
            'token_hash' => CmsOauthAccessToken::hashToken($plain),
            'scopes' => Json::encode(array_values($resource['scopes'])),
            'resource' => $resource['uri'],
            'expires_at' => time() + max(60, $lifetime),
        ]);
        if (!$token->save()) {
            throw new \RuntimeException('Не удалось выдать доступ для поручения.');
        }
        return $plain;
    }

    /** A new link key of the run; the hash to keep with the lease of this hand-over. @return array{0:string,1:string} */
    public static function link(): array
    {
        $plain = Yii::$app->security->generateRandomString(64);
        return [$plain, hash('sha256', $plain)];
    }

    /**
     * The run whose link key it is, in any state; null — not a link key. The key also says whose data the request works with: from
     * here on it is in the space of the run (Space), whatever the bridge does next.
     */
    public static function linkedRun(string $plain): ?array
    {
        $run = $plain === '' ? null : ((new \yii\db\Query())->from(ChatApi::RUN)->where(['link_hash' => hash('sha256', $plain)])->one() ?: null);
        if ($run) {
            Space::enter(Space::of($run));
        }
        return $run;
    }

    /** The live CRM token of a run, for operations of the bridge that read the CRM; null — the run has none. */
    public static function accessToken(array $run): ?CmsOauthAccessToken
    {
        $plain = self::allowed($run) ? self::decrypt($run['credential'] ?? null) : null;
        $token = $plain === null ? null : CmsOauthAccessToken::findActiveByToken($plain);
        return $token && (int)$token->cms_user_id === (int)$run['created_by'] ? $token : null;
    }

    /** Origin of the REST resource the token was issued for: the target of the run (the executor calls it). */
    public static function resourceOrigin(string $plain): ?string
    {
        $resource = CmsOauthAccessToken::find()->andWhere(['token_hash' => CmsOauthAccessToken::hashToken($plain)])->select('resource')->scalar();
        $parts = is_string($resource) ? parse_url($resource) : false;
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function revoke(string $plain): void
    {
        CmsOauthAccessToken::updateAll(['revoked_at' => time()], [
            'token_hash' => CmsOauthAccessToken::hashToken($plain), 'revoked_at' => null,
        ]);
    }

    public static function encrypt(string $plain): string
    {
        return Yii::$app->security->encryptByKey($plain, self::key());
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        $plain = Yii::$app->security->decryptByKey($cipher, self::key());
        return is_string($plain) && $plain !== '' ? $plain : null;
    }

    /** The key shared with the executor (AiAccess::bridgeKey()); web, console and workers read the same source. */
    public static function key(): string
    {
        $key = AiAccess::bridgeKey();
        if ($key === '') {
            throw new \RuntimeException('Подключение SkeekS AI не настроено.');
        }
        return $key;
    }

    /** One installation client instead of a dynamic registration on every service start. */
    private static function client(): CmsOauthClient
    {
        $client = CmsOauthClient::find()->andWhere(['client_id' => self::CLIENT_ID])->one();
        if ($client) {
            return $client;
        }
        $client = new CmsOauthClient([
            'client_id' => self::CLIENT_ID,
            'secret_hash' => password_hash(Yii::$app->security->generateRandomString(48), PASSWORD_DEFAULT),
            'name' => 'SkeekS AI',
            'redirect_uris' => Json::encode([]),
            'scopes' => Json::encode([]),
            'scope_mode' => CmsOauthClient::SCOPE_MODE_DYNAMIC,
            'is_active' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        if (!$client->save()) {
            throw new \RuntimeException('Не удалось зарегистрировать клиент SkeekS AI.');
        }
        return $client;
    }
}
