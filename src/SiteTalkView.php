<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\ai\service\assets\SiteTalkAsset;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use Yii;
use yii\helpers\Html;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

/** «Разговоры на SkeekS Сайт» above the list of the section «SkeekS AI» (SiteTalk): the switch and the numbers of the last days, for administrators only. */
final class SiteTalkView
{
    public const SWITCH = 'site-talk-switch';
    private const ROUTE = '/cmsAiService/admin-ai-unit-account/';
    private const REASONS = ['form_limit' => 'предел', 'form_cost' => 'расход', 'form_engine' => 'помощник', 'form_answer' => 'негодный ответ', 'form_off' => 'выключено'];
    private const PAUSES = ['balance' => 'на счёте поставщика кончились деньги', 'key' => 'поставщик не принял ключ', 'old' => 'исполнитель не умеет вести разговор'];

    /** The block; '' — not for this person or this CRM has no site with the talk. */
    public static function render(): string
    {
        if (!Projects::isAdmin() || !Clients::enabled() || !SiteTalk::installed() || !ClientSite::client(ClientSite::SITE_CLIENT_ID)) {
            return '';
        }
        SiteTalkAsset::register(Yii::$app->view);
        $switch = SiteTalk::switched();
        $on = (bool)(int)$switch['is_on'];
        $paused = $on && (int)$switch['pause_until'] > time();
        $who = $switch['updated_at'] === null ? '' : ($on ? 'Включил ' : 'Выключил ') . UnitGate::date((int)$switch['updated_at']) . ' в ' . UnitAccount::format('H:i', (int)$switch['updated_at']) . ' — ' . (UnitCrm::userNames([(int)$switch['updated_by']])[(int)$switch['updated_by']] ?? 'сотрудник');
        $head = Html::tag('span', $paused ? 'Пауза до ' . UnitAccount::format('H:i', (int)$switch['pause_until']) : ($on ? 'Включены' : 'Выключены'), ['class' => 'sx-status sx-status--' . ($paused ? 'warning' : ($on ? 'success' : 'neutral'))])
            . ($paused ? Html::tag('small', Html::encode('Гости видят форму: ' . (self::PAUSES[$switch['pause_reason']] ?? 'помощник не отвечает')), ['class' => 'sx-text--muted']) : '')
            . Html::beginForm((string)BackendUrlHelper::createByParams([self::ROUTE . self::SWITCH])->setBackendParamsByCurrentRequest()->url, 'post')
            . Html::hiddenInput('on', $on ? '0' : '1') . Html::submitButton($on ? 'Выключить' : 'Включить', ['class' => 'btn btn-default btn-sm', 'title' => $on ? 'Гости сразу увидят обычную форму. Написанное останется у них.' : 'Гости смогут разговаривать с помощником сразу, без выкладки.'])
            . Html::endForm() . ($who !== '' ? Html::tag('small', Html::encode($who), ['class' => 'sx-text--muted']) : '');
        return BackendSurfaceWidget::widget([
            'title' => 'Разговоры на SkeekS Сайт',
            'hint' => 'Помощник расспрашивает гостя о сайте до входа. Переписка хранится сутки, здесь только цифры.',
            'content' => Html::tag('div', $head, ['class' => 'sx-site-talk__head']) . self::table(SiteTalk::days()) . self::orders(),
            'options' => ['class' => 'sx-site-talk'],
        ]);
    }

    /** The second switch: «Собрать сайт» in the cards of deals (SiteOrders). */
    private static function orders(): string
    {
        if (!SiteOrders::installed()) {
            return '';
        }
        $switch = SiteOrders::switched();
        $on = (bool)(int)$switch['is_on'];
        $who = $switch['updated_at'] === null ? '' : ($on ? 'Включил ' : 'Выключил ') . UnitGate::date((int)$switch['updated_at']) . ' — ' . (UnitCrm::userNames([(int)$switch['updated_by']])[(int)$switch['updated_by']] ?? 'сотрудник');
        return Html::tag('div', Html::tag('strong', '«Собрать сайт» в сделках') . Html::tag('span', $on ? 'Включена' : 'Выключена', ['class' => 'sx-status sx-status--' . ($on ? 'success' : 'neutral')])
            . Html::beginForm((string)BackendUrlHelper::createByParams([self::ROUTE . self::SWITCH])->setBackendParamsByCurrentRequest()->url, 'post')
            . Html::hiddenInput('what', 'orders') . Html::hiddenInput('on', $on ? '0' : '1')
            . Html::submitButton($on ? 'Выключить' : 'Включить', ['class' => 'btn btn-default btn-sm', 'title' => $on ? 'Кнопка пропадёт из сделок. Уже созданные сайты и чаты останутся.' : 'Сотрудники с правом создавать сайты смогут собрать сайт по брифу из сделки.'])
            . Html::endForm() . ($who !== '' ? Html::tag('small', Html::encode($who), ['class' => 'sx-text--muted']) : ''), ['class' => 'sx-site-talk__head sx-site-talk__orders']);
    }

    private static function table(array $days): string
    {
        if (!$days) {
            return Html::tag('p', 'Разговоров ещё не было.', ['class' => 'sx-text--muted']);
        }
        $rows = '';
        foreach ($days as $day) {
            $forms = [];
            foreach (self::REASONS as $name => $title) {
                (int)$day[$name] > 0 && $forms[] = $title . ' ' . (int)$day[$name];
            }
            $cells = [(string)(int)$day['started'], (string)(int)$day['ready'], (string)(int)$day['sent'], (string)(int)($day['looks'] ?? 0), $forms ? implode(', ', $forms) : '—', (string)(int)$day['refused'],
                self::money((int)$day['spent']) . ' из ' . self::money((int)round(SiteTalk::setting('dayCost') * 1000000))];
            $rows .= Html::tag('tr', Html::tag('th', Html::encode(UnitGate::date((int)UnitAccount::parseDay($day['day']))), ['scope' => 'row']) . implode('', array_map(static fn(string $c): string => Html::tag('td', Html::encode($c)), $cells)));
        }
        $titles = ['День', 'Начато', 'Собран бриф', 'Отправлено', 'Открыто образцов', 'Перешло к форме', 'Отказано по пределу посетителя', 'Расход'];
        return Html::tag('div', Html::tag('table', Html::tag('thead', Html::tag('tr', implode('', array_map(static fn(string $t): string => Html::tag('th', $t, ['scope' => 'col']), $titles)))) . Html::tag('tbody', $rows), ['class' => 'sx-site-talk__table']),
            ['class' => 'sx-site-talk__days', 'tabindex' => 0, 'role' => 'region', 'aria-label' => 'Разговоры по дням']);
    }

    private static function money(int $millionths): string
    {
        return number_format($millionths / 1000000, $millionths > 0 && $millionths < 10000 ? 4 : 2, ',', ' ') . ' $';
    }

    /** «Включить», «Выключить»: at once, from the next request of a guest; who and when stays beside the button. */
    public static function switchAction(): array
    {
        return [
            'class' => \skeeks\cms\backend\ViewBackendAction::class,
            'name' => 'Разговоры на SkeekS Сайт',
            'isVisible' => false,
            'accessCallback' => static fn() => Projects::isAdmin(),
            'callback' => static function ($action) {
                if (!Projects::isAdmin()) {
                    throw new ForbiddenHttpException();
                }
                if (!Yii::$app->request->isPost) {
                    throw new MethodNotAllowedHttpException();
                }
                $on = Yii::$app->request->post('on') === '1';
                if (Yii::$app->request->post('what') === 'orders') {
                    SiteOrders::turn($on, (int)Yii::$app->user->id);
                    Yii::$app->session->setFlash('success', $on ? 'Кнопка «Собрать сайт» в сделках включена.' : 'Кнопка «Собрать сайт» в сделках выключена.');
                    return $action->controller->redirect((string)BackendUrlHelper::createByParams([self::ROUTE . 'index'])->setBackendParamsByCurrentRequest()->url);
                }
                SiteTalk::turn($on, (int)Yii::$app->user->id);
                Yii::$app->session->setFlash('success', $on ? 'Разговоры на SkeekS Сайт включены.' : 'Разговоры на SkeekS Сайт выключены, гости видят обычную форму.');
                return $action->controller->redirect((string)BackendUrlHelper::createByParams([self::ROUTE . 'index'])->setBackendParamsByCurrentRequest()->url);
            },
        ];
    }
}
