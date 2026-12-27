<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\SiteHandovers;
use skeeks\cms\backend\BackendController;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/** «Передал сам» and «Сообщение дошло» of a ready site (SiteHandovers::byHand): a POST from the card of the deal or from the window, back to where it was pressed. */
final class AdminSiteHandoverController extends BackendController
{
    public function init()
    {
        $this->name = 'Передача сайта клиенту';
        $this->permissionName = CmsManager::PERMISSION_ADMIN_ACCESS;
        parent::init();
    }

    public function actionByHand(int $lead)
    {
        $request = Yii::$app->request;
        if (!$request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $deal = SiteHandovers::available() ? SiteHandovers::lead($lead) : null;
        if (!$deal) {
            throw new NotFoundHttpException('Сделка не найдена или вам недоступна.');
        }
        $why = SiteHandovers::byHand($deal);
        Yii::$app->session->setFlash($why === null ? 'success' : 'error', $why ?? 'Записано: сайт передан клиенту');
        // Only back to this very site.
        $back = (string)$request->referrer;
        return $this->redirect(str_starts_with($back, $request->hostInfo . '/') ? $back : $deal->url ?? '/');
    }
}
