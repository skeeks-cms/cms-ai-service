<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\auth\AuthCodeGuard;
use skeeks\cms\models\CmsUserPhone;
use skeeks\cms\validators\PhoneValidator;
use Yii;
use yii\base\DynamicModel;
use yii\base\UserException;
use yii\web\Request;

/**
 * A telephone confirmed by a person who is signed in without one (he came by email): without it there are no free units (Gifts). Codes go under the
 * protection of login codes of skeeks/cms — the browser check, the limits of a number, an address and the whole site — so this way costs an
 * attacker the same as the sign-in. The number is written only after the code, and a number of another account is never moved.
 */
final class ClientPhone
{
    private const SESSION = 'sx_ai_phone';
    /** A code to the same number is not sent again sooner. */
    public const PAUSE = 60;

    /** Sends a code; the number as it is written in the CRM. */
    public static function send(string $phone, Request $request): string
    {
        $model = new DynamicModel(['phone' => $phone]);
        $model->addRule('phone', 'required')->addRule('phone', 'string', ['max' => 30])->addRule('phone', PhoneValidator::class);
        if (!$model->validate()) {
            throw new UserException('Проверьте номер телефона.');
        }
        $phone = (string)$model->phone;
        $guard = self::guard();
        $proof = $guard->requireProof(AuthCodeGuard::CHANNEL_SMS, $request);
        $was = (array)Yii::$app->session->get(self::SESSION);
        if (($was['phone'] ?? null) === $phone && ($was['code'] ?? '') !== '' && time() - (int)$was['at'] < self::PAUSE) {
            return $phone;
        }
        $send = $guard->reserve(AuthCodeGuard::CHANNEL_SMS, $phone, $proof);
        $code = (string)random_int(1000, 9999);
        $message = Yii::$app->cms->smsProvider->send($phone, 'Ваш код подтверждения: ' . $code . '. Наберите его в поле ввода.');
        if ($message->isError) {
            $guard->markError($send);
            Yii::warning('SkeekS AI: the code was not sent, message ' . $message->id, self::class);
            throw new UserException('Не удалось отправить код. Попробуйте ещё раз через несколько минут.');
        }
        Yii::$app->session->set(self::SESSION, ['phone' => $phone, 'code' => $code, 'at' => time(), 'user' => (int)Yii::$app->user->id, 'send_id' => $send, 'attempts' => 0]);
        return $phone;
    }

    /** The right code writes the number as confirmed; it works once. */
    public static function confirm(string $code): void
    {
        $user = (int)Yii::$app->user->id;
        $guard = self::guard();
        $data = (array)Yii::$app->session->get(self::SESSION);
        if (($data['user'] ?? null) !== $user || ($data['code'] ?? '') === '' || time() - (int)$data['at'] > (int)$guard->settings()->codeMinutes * 60) {
            throw new UserException('Код устарел. Запросите новый.');
        }
        $allowed = $guard->useAttempt($data);
        if (!$allowed || !hash_equals($data['code'], trim($code))) {
            if (!$allowed) {
                $data['code'] = '';
            }
            Yii::$app->session->set(self::SESSION, $data);
            throw new UserException($allowed ? 'Код не подошёл. Проверьте его.' : 'Слишком много попыток. Запросите новый код.');
        }
        Yii::$app->session->remove(self::SESSION);
        $phone = CmsUserPhone::find()->cmsSite()->andWhere(['value' => $data['phone']])->one();
        if ($phone && (int)$phone->cms_user_id !== $user) {
            // Said only to somebody who holds the telephone.
            throw new UserException('Этот телефон записан у другой учётной записи SkeekS. Выйдите из чата и войдите по этому телефону.');
        }
        $phone ??= new CmsUserPhone(['cms_user_id' => $user, 'value' => $data['phone']]);
        $phone->is_approved = 1;
        if (!$phone->save()) {
            Yii::warning('SkeekS AI: the confirmed phone was not saved: ' . implode(' ', $phone->getFirstErrors()), self::class);
            throw new UserException('Не удалось сохранить телефон. Попробуйте ещё раз.');
        }
    }

    private static function guard(): AuthCodeGuard
    {
        return Yii::$app->authCodeGuard;
    }
}
