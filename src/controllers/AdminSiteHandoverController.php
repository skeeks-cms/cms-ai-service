<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\SiteHandovers;
use skeeks\cms\ai\service\SiteRemoval;
use skeeks\cms\backend\BackendController;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/** «Передал сам» and «Сообщение дошло» of a ready site (SiteHandovers::byHand): a POST from the card of the deal or from the window, back to where it was pressed. And the window «Удалить сайт» (SiteRemoval): a GET shows, only a POST removes. */
final class AdminSiteHandoverController extends BackendController
{
    public function init()
    {
        $this->name = 'Передача сайта клиенту';
        $this->permissionName = CmsManager::PERMISSION_ADMIN_ACCESS;
        parent::init();
    }

    public function actionRemove(int $lead)
    {
        $request = Yii::$app->request;
        $deal = SiteHandovers::available() ? SiteHandovers::lead($lead) : null;
        if (!$deal) {
            throw new NotFoundHttpException('Сделка не найдена или вам недоступна.');
        }
        return $this->renderContent(SiteRemoval::window($deal, $request->isPost ? SiteRemoval::start($deal, (int)$request->post('end'), (string)$request->post('url')) ?? true : null));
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
