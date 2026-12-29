<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\ClientPhone;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\assets\AuthProtectionAsset;
use skeeks\cms\auth\AuthCodeException;
use skeeks\cms\auth\AuthCodeGuard;
use Yii;
use yii\base\UserException;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Url;
use yii\web\Controller;
use yii\web\JqueryAsset;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * «Подтвердить телефон» of a client who has signed in without one: a page of the CRM, because the codes are protected by the address and the
 * browser of the visitor, which the interface of the chat does not see. The site opens it as it opens the sign-in, in a small window or in the page itself,
 * and gets the person back at its own /ai/phone (docs/client-api.md).
 *
 *   GET  /ai-phone?person=<number>&window=<word>
 *   POST /ai-phone/send, /ai-phone/check — JSON {ok, phone|back|error}
 */
final class ClientPhoneController extends Controller
{
    public $layout = false;

    public function behaviors()
    {
        return [
            'access' => ['class' => AccessControl::class, 'rules' => [['allow' => true, 'roles' => ['@']]], 'denyCallback' => static function () {
                $user = Yii::$app->user;
                if (Yii::$app->request->isPost) {
                    throw new NotFoundHttpException();
                }
                $user->setReturnUrl(Yii::$app->request->url);
                if (is_array($user->loginUrl)) {
                    $user->loginUrl['for'] = 'app';
                }
                return $user->loginRequired();
            }],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['index' => ['get'], 'send' => ['post'], 'check' => ['post']]],
        ];
    }

    public function beforeAction($action)
    {
        if (!Clients::enabled() || self::site() === null) {
            throw new NotFoundHttpException();
        }
        Yii::$app->response->headers->set('Cache-Control', 'no-store')->set('Referrer-Policy', 'no-referrer')->set('X-Frame-Options', 'DENY')->set('X-Robots-Tag', 'noindex');
        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $nonce = Yii::$app->security->generateRandomString(24);
        $assets = Yii::$app->assetManager;
        $url = static function (string $class) use ($assets): array {
            $bundle = $assets->getBundle($class);
            return array_map(static fn($file): string => $assets->getAssetUrl($bundle, is_array($file) ? (string)reset($file) : (string)$file), $bundle->js);
        };
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_HTML;
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        $person = Yii::$app->request->get('person');
        // The content, not the data: counters of the site are added to the data.
        $response->content = $this->renderFile(dirname(__DIR__) . '/views/client-phone/index.php', [
            'nonce' => $nonce, 'scripts' => array_merge($url(JqueryAsset::class), $url(AuthProtectionAsset::class)), 'user' => Yii::$app->user->identity, 'site' => (string)parse_url(self::site(), PHP_URL_HOST),
            'other' => is_string($person) && ctype_digit($person) && (int)$person !== (int)Yii::$app->user->id, 'back' => self::back('closed'),
            'protection' => ['challengeUrl' => Url::to(['/cms/auth/challenge']), 'param' => AuthCodeGuard::PROOF_PARAM, 'urls' => [Url::to(['send'])]],
            'send' => Url::to(['send']), 'check' => Url::to(['check', 'window' => self::word()]),
        ]);
        return $response;
    }

    public function actionSend(): Response
    {
        return $this->answer(static fn(): array => ['phone' => ClientPhone::send(self::post('phone'), Yii::$app->request)]);
    }

    public function actionCheck(): Response
    {
        return $this->answer(static function (): array {
            ClientPhone::confirm(self::post('code'));
            return ['back' => self::back('phone')];
        });
    }

    private function answer(callable $do): Response
    {
        try {
            return $this->asJson(['ok' => true] + $do());
        } catch (AuthCodeException|UserException $e) {
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private static function post(string $name): string
    {
        return is_string($value = Yii::$app->request->post($name)) ? $value : '';
    }

    /** The word of the page that waits for the small window; '' — the page itself has come here. */
    private static function word(): string
    {
        return is_string($word = Yii::$app->request->get('window')) && preg_match('/^[0-9a-f]{32}$/D', $word) ? $word : '';
    }

    /** The chat's own site from the params, never an address of the request. */
    private static function site(): ?string
    {
        $url = ClientSite::ownApp(Yii::$app->params)['redirectUris'][0] ?? '';
        return preg_match('~^(https?://[^/]+)/~', $url, $m) ? $m[1] : null;
    }

    private static function back(string $how): string
    {
        return self::site() . '/ai/phone?' . http_build_query(array_filter(['how' => $how, 'window' => self::word()]));
    }
}
