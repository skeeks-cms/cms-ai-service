<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\ai\service\assets\EngineLimitsAsset;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use Yii;
use yii\helpers\Html;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

/** «Лимиты подключений» above the list of the section «SkeekS AI» (EngineLimits), for administrators only. */
final class EngineLimitsView
{
    public const LIFT = 'engine-limit-lift';
    private const ROUTE = '/cmsAiService/admin-ai-unit-account/';

    /** The block; '' — not for this person or nothing is connected. */
    public static function render(): string
    {
        $engines = Projects::isAdmin() && AiAccess::configured()
            ? array_filter(EngineLimits::overview(), static fn(array $e): bool => AiAccess::seesEngine($e['engine'], (int)Yii::$app->user->id)) : [];
        if (!$engines) {
            return '';
        }
        EngineLimitsAsset::register(Yii::$app->view);
        $rows = '';
        foreach ($engines as $engine) {
            $rows .= Html::tag('section', Html::tag('div', Html::tag('strong', Html::encode($engine['title'])) . self::spent($engine), ['class' => 'sx-ai-limits__head'])
                . ($engine['windows'] ? Html::tag('ul', implode('', array_map([self::class, 'window'], $engine['windows']))) : Html::tag('p', 'Данных нет', ['class' => 'sx-text--muted'])),
                ['class' => 'sx-ai-limits__engine', 'data-engine' => $engine['engine']]);
        }
        return BackendSurfaceWidget::widget([
            'title' => 'Лимиты подключений',
            'hint' => 'Общие для сотрудников и клиентов, с юнитами не связаны. Данные приходят вместе с ответами помощника.',
            'content' => Html::tag('div', $rows, ['class' => 'sx-ai-limits']),
            'options' => ['class' => 'sx-ai-limits-block'],
        ]);
    }

    private static function spent(array $engine): string
    {
        $lifted = $engine['lifted'] === null ? '' : Html::tag('small', ($engine['spent'] ? 'Прошлый запрет снят ' : 'Запрет снят ') . Html::encode(self::at($engine['lifted']['at']) . ', ' . (UnitCrm::userNames([$engine['lifted']['user']])[$engine['lifted']['user']] ?? '')), ['class' => 'sx-text--muted']);
        if (!$engine['spent']) {
            return $lifted;
        }
        $bans = '';
        foreach ($engine['spent'] as $ban) {
            $bans .= Html::tag('span', $ban['model'] === null ? 'Лимит исчерпан' : 'Лимит модели исчерпан', ['class' => 'sx-status sx-status--danger'])
                . Html::tag('small', Html::encode(($ban['model'] === null ? 'Новые поручения' : '«' . $ban['model'] . '»') . ' — ' . EngineLimits::when($ban['until'])), ['class' => 'sx-text--muted']);
        }
        return $bans
            . Html::beginForm((string)BackendUrlHelper::createByParams([self::ROUTE . self::LIFT])->setBackendParamsByCurrentRequest()->url, 'post')
            . Html::hiddenInput('engine', $engine['engine'])
            . Html::submitButton('Снять запрет', ['class' => 'btn btn-default btn-sm', 'title' => 'Снова принимать поручения, не дожидаясь этого времени. Если лимит ещё не обновился, следующее поручение получит отказ.'])
            . Html::endForm() . $lifted;
    }

    private static function window(array $window): string
    {
        $received = 'Получено ' . Html::encode(self::at($window['receivedAt']));
        if ($window['used'] === null) {
            return Html::tag('li', Html::tag('span', Html::encode($window['title'])) . Html::tag('span', 'Обновился, свежих данных ещё нет') . Html::tag('small', $received, ['class' => 'sx-text--muted']));
        }
        $warn = EngineLimits::warnPercent();
        $tone = $window['used'] >= 100 ? 'danger' : ($warn > 0 && $window['used'] >= $warn ? 'warning' : 'success');
        $text = str_replace('.', ',', (string)$window['used']) . ' %';
        return Html::tag('li', Html::tag('span', Html::encode($window['title']))
            . Html::tag('span', 'Израсходовано ' . $text
                . Html::tag('span', Html::tag('i', '', ['style' => 'width:' . $window['used'] . '%']), ['class' => 'sx-ai-limits__bar is-' . $tone, 'aria-hidden' => 'true']))
            . Html::tag('small', ($window['resetsAt'] === null ? 'Когда обновится, неизвестно' : 'Обновится ' . Html::encode(self::at($window['resetsAt']))) . '. ' . $received, ['class' => 'sx-text--muted']));
    }

    private static function at(int $time): string
    {
        return (UnitAccount::format('Y-m-d', $time) === UnitAccount::format('Y-m-d', time()) ? 'сегодня' : UnitGate::date($time)) . ' в ' . UnitAccount::format('H:i', $time);
    }

    /** «Снять запрет»: orders are taken again; who has done it stays in the journal. */
    public static function liftAction(): array
    {
        return [
            'class' => \skeeks\cms\backend\ViewBackendAction::class,
            'name' => 'Снять запрет',
            'isVisible' => false,
            'accessCallback' => static fn() => Projects::isAdmin(),
            'callback' => static function ($action) {
                if (!Projects::isAdmin()) {
                    throw new ForbiddenHttpException();
                }
                if (!Yii::$app->request->isPost) {
                    throw new MethodNotAllowedHttpException();
                }
                $engine = (string)Yii::$app->request->post('engine');
                if (in_array($engine, AiAccess::engineKeys(), true) && AiAccess::seesEngine($engine, (int)Yii::$app->user->id) && EngineLimits::lift($engine, (int)Yii::$app->user->id)) {
                    Yii::$app->session->setFlash('success', 'Подключение «' . EngineLimits::title($engine) . '» снова принимает поручения.');
                }
                return $action->controller->redirect((string)BackendUrlHelper::createByParams([self::ROUTE . 'index'])->setBackendParamsByCurrentRequest()->url);
            },
        ];
    }
}
