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
    public const REFRESH = 'engine-limit-refresh';
    /** What a button has done is said in the block itself: the list of the section shows no flash messages. */
    private const FLASH = 'sx-ai-limits';
    private const REASONS = [
        'login' => 'программа не вошла в аккаунт на машине исполнения', 'key' => 'поставщик не принял ключ', 'rate' => 'поставщик просит спрашивать реже',
        'network' => 'поставщик не ответил', 'timeout' => 'ответ не пришёл вовремя', 'answer' => 'ответ не разобран', 'program' => 'программа на машине исполнения этого не умеет или не запустилась',
        'old' => 'исполнитель прежней версии, его нужно обновить', 'offline' => 'исполнитель не ответил', 'absent' => 'на машине исполнения этого подключения нет',
    ];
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
        $states = EngineCheck::states();
        $own = EngineCheck::own();
        $cards = '';
        foreach ($engines as $engine) {
            $cards .= self::card($engine, $states[$engine['engine']] ?? null, $own[$engine['engine']]);
        }
        $said = Yii::$app->has('session') ? Yii::$app->session->getFlash(self::FLASH) : null;
        $note = is_array($said) ? Html::tag('p', Html::encode($said[1]), ['class' => 'sx-ai-limits__note is-' . ($said[0] === 'error' ? 'error' : 'success'), 'role' => 'status']) : '';
        return BackendSurfaceWidget::widget([
            'title' => 'Лимиты подключений',
            'hint' => 'Лимиты поставщиков проверяются раз в 15 минут и по кнопке. Статистика шлюза разделена по подключениям.',
            'actions' => EngineCheck::installed() ? self::button(self::REFRESH, 'Обновить', 'Спросить поставщиков сейчас. Не чаще раза в минуту.') : '',
            'responsive' => true,
            'content' => $note . Html::tag('div', $cards, ['class' => 'sx-ai-limits']),
            'options' => ['class' => 'sx-ai-limits-block'],
        ]);
    }

    /** Every connection by one pattern: its name and state, what the supplier has told, our own work, when it was. */
    private static function card(array $engine, ?array $state, array $own): string
    {
        $rows = '';
        foreach ($own['periods'] as $period) {
            $rows .= Html::tag('tr', Html::tag('th', $period['title'], ['scope' => 'row']) . Html::tag('td', self::number($period['runs'])) . Html::tag('td', self::number($period['tokens'])));
        }
        $table = Html::tag('table', Html::tag('thead', Html::tag('tr', Html::tag('th', 'У нас прошло', ['scope' => 'col']) . Html::tag('th', 'Поручений', ['scope' => 'col']) . Html::tag('th', 'Токенов', ['scope' => 'col']))) . Html::tag('tbody', $rows));
        $facts = [['Последнее поручение', $own['last'] === null ? 'ещё не было' : self::at($own['last'])], ['Последний отказ по лимиту', $own['refused'] === null ? 'не было' : self::at($own['refused'])]];
        $list = implode('', array_map(static fn(array $f): string => Html::tag('div', Html::tag('dt', $f[0]) . Html::tag('dd', Html::encode($f[1]))), $facts));
        $separate = EngineCheck::viaGateway() && !empty(Gateway::params()['connections'][$engine['engine']]);
        return Html::tag('section', Html::tag('div', Html::tag('h3', Html::encode($engine['title'])) . ($separate ? '' : self::money($state)) . self::spent($engine), ['class' => 'sx-ai-limits__head'])
            . ($separate ? '' : Html::tag('div', self::told($engine, $state) . self::checked($engine, $state), ['class' => 'sx-ai-limits__told']))
            . self::connections($engine['engine'], $state['connections'] ?? [])
            . ($separate && isset($state['balance']) ? self::cost($engine, $state) : '')
            . $table . Html::tag('dl', $list), ['class' => 'sx-ai-limits__engine', 'data-engine' => $engine['engine']]);
    }

    /** Connection attribution is only possible for requests marked by the gateway. */
    private static function connections(string $engine, array $snapshots): string
    {
        $configured = Gateway::params()['connections'][$engine] ?? [];
        if (!$configured || !isset(Yii::$app->db->getTableSchema(Gateway::TABLE)->columns['connection_id'])) {
            return '';
        }
        $now = time();
        $html = '';
        foreach ($configured as $gateway => $accounts) {
            $select = ['g.connection_id'];
            $periods = [18000 => '5 часов', 86400 => 'Сутки', 604800 => 'Неделя'];
            foreach ($periods as $seconds => $label) {
                $from = $now - $seconds;
                $select['requests' . $seconds] = "SUM(g.at >= $from)";
                $select['tokens' . $seconds] = "SUM(IF(g.at >= $from, g.tokens_input + g.tokens_output, 0))";
            }
            $rows = (new \yii\db\Query())->select($select)->from(['g' => Gateway::TABLE])
                ->leftJoin(['r' => ChatApi::RUN], 'r.id = g.run_id')
                ->where(['g.gateway' => $gateway, 'g.connection_id' => array_keys($accounts)])
                ->andWhere(['>=', 'g.at', $now - 604800])
                ->andWhere(['or', ['g.run_id' => 0], ['not', ['r.id' => null]]])
                ->groupBy('g.connection_id')->indexBy('connection_id')->all();
            foreach ($accounts as $id => $title) {
                if (EngineCheck::viaGateway()) {
                    $item = $snapshots[$gateway . '/' . $id] ?? [];
                    $balance = EngineCheck::balance($item['balance'] ?? null);
                    $state = ['balance' => $balance, 'level' => $balance ? EngineCheck::level($balance) : 0, 'checkedAt' => $item['at'] ?? 0] + $item;
                    $windows = [];
                    foreach ($item['windows'] ?? [] as $w) {
                        $windows[] = ['title' => ($w['period'] ?? null) === 'month' ? 'Месяц' : EngineLimits::periodTitle($w['window']),
                            'codePercent' => $w['codePercent'] ?? null, 'receivedAt' => $w['at'], 'resetsAt' => $w['resetsAt'],
                            'used' => $now >= ($w['resetsAt'] ?? $w['at'] + $w['window'] * 60) ? null : $w['usedPercent']];
                    }
                    $data = ['engine' => $engine, 'windows' => $windows];
                    $html .= Html::tag('h4', Html::encode($title) . self::money($state))
                        . Html::tag('div', self::told($data, $state) . self::checked($data, $state), ['class' => 'sx-ai-limits__told']);
                    $title = 'Период';
                }
                $body = '';
                foreach ($periods as $seconds => $label) {
                    $body .= Html::tag('tr', Html::tag('th', $label, ['scope' => 'row'])
                        . Html::tag('td', self::number((int)($rows[$id]['requests' . $seconds] ?? 0)))
                        . Html::tag('td', self::number((int)($rows[$id]['tokens' . $seconds] ?? 0))));
                }
                $html .= Html::tag('table', Html::tag('thead', Html::tag('tr', Html::tag('th', Html::encode($title))
                    . Html::tag('th', 'Запросов') . Html::tag('th', 'Токенов'))) . Html::tag('tbody', $body));
            }
        }
        return $html . Html::tag('small', 'Ниже — все поручения движка, включая период до подключения шлюза.', ['class' => 'sx-text--muted']);
    }

    /** The word about money beside the name; a spent limit has its own (spent()). */
    private static function money(?array $state): string
    {
        return ($state['level'] ?? 0) === 0 ? '' : Html::tag('span', $state['level'] === 2 ? 'Нет денег на счёте' : 'Деньги заканчиваются', ['class' => 'sx-status sx-status--' . ($state['level'] === 2 ? 'danger' : 'warning')]);
    }

    /** What the supplier has told; when it tells nothing — these words and not our figures instead. */
    private static function told(array $engine, ?array $state): string
    {
        $windows = $engine['windows'] ? Html::tag('ul', implode('', array_map([self::class, 'window'], $engine['windows']))) : '';
        if (($state['balance'] ?? null) === null) {
            return $windows !== '' ? $windows : Html::tag('p', ($state['status'] ?? null) === 'unsupported' ? 'Остаток поставщик не сообщает. Ниже — наша работа с этим подключением, а не остаток.' : 'Данных ещё нет.', ['class' => 'sx-text--muted']);
        }
        return Html::tag('p', Html::tag('strong', Html::encode(EngineCheck::amounts($state['balance']))) . ' на счёте у поставщика', ['class' => 'sx-ai-limits__balance'])
            . (EngineCheck::viaGateway() ? '' : self::cost($engine, $state)) . $windows;
    }

    private static function cost(array $engine, array $state): string
    {
        $spent = '';
        foreach (EngineCheck::money($engine['engine'], $state['talk']) as $one) {
            $more = array_filter([$one['talks'] === null ? '' : 'из них разговоры гостей ' . EngineCheck::amount('USD', $one['talks']), $one['unpriced'] ? 'без цены ' . $one['unpriced'] . ' ' . UnitCrm::plural($one['unpriced'], 'поручение', 'поручения', 'поручений') : '']);
            $spent .= Html::tag('div', Html::tag('dt', $one['title']) . Html::tag('dd', Html::encode(EngineCheck::amount('USD', $one['total'])) . ($more ? Html::tag('small', Html::encode(implode(', ', $more)), ['class' => 'sx-text--muted']) : '')));
        }
        return Html::tag('p', 'Наш расход по движку, по ценам каталога моделей', ['class' => 'sx-text--muted']) . Html::tag('dl', $spent);
    }

    /** When it was told, whether it is old, why the last check has brought nothing. */
    private static function checked(array $engine, ?array $state): string
    {
        $at = max([$state['balanceAt'] ?? 0, ...array_column($engine['windows'], 'receivedAt')]);
        $text = $at > 0 ? ($at < time() - EngineCheck::STALE ? Html::tag('span', 'Устарело', ['class' => 'sx-status sx-status--warning']) . ' ' : '') . 'Получено ' . Html::encode(self::at($at)) . '.' : '';
        if (($state['status'] ?? null) === 'failed') {
            $reason = EngineCheck::viaGateway() ? (['offline' => 'шлюз не ответил', 'absent' => 'на шлюзе нет подключения', 'program' => 'не удалось запустить проверку на шлюзе', 'login' => 'нужен вход в аккаунт'][$state['reason']] ?? null) : null;
            $text .= ' Проверка ' . Html::encode(self::at($state['checkedAt']) . ' не удалась: ' . ($reason ?? self::REASONS[$state['reason']] ?? 'ответ не разобран')) . '.';
        } elseif (($state['status'] ?? null) === 'busy') {
            $text .= ' Исполнитель занят поручениями, проверим позже.';
        } elseif (($state['status'] ?? null) === 'unsupported' && $at === 0) {
            return '';
        }
        return $text === '' ? '' : Html::tag('small', trim($text), ['class' => 'sx-text--muted']);
    }

    private static function button(string $action, string $title, string $hint, array $fields = []): string
    {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= Html::hiddenInput($name, $value);
        }
        return Html::beginForm((string)BackendUrlHelper::createByParams([self::ROUTE . $action])->setBackendParamsByCurrentRequest()->url, 'post')
            . $inputs . Html::submitButton($title, ['class' => 'btn btn-default btn-sm', 'title' => $hint]) . Html::endForm();
    }

    /** «1 234», «56,7 тыс.», «12,3 млн». */
    private static function number(int $value): string
    {
        foreach ([[1000000000, 'млрд'], [1000000, 'млн'], [10000, 'тыс.']] as [$from, $word]) {
            if ($value >= $from) {
                $size = $from === 10000 ? 1000 : $from;
                return str_replace(',0', '', number_format($value / $size, 1, ',', "\u{a0}")) . "\u{a0}" . $word;
            }
        }
        return number_format($value, 0, ',', "\u{a0}");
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
            . self::button(self::LIFT, 'Снять запрет', 'Снова принимать поручения, не дожидаясь этого времени. Если лимит ещё не обновился, следующее поручение получит отказ.', ['engine' => $engine['engine']]) . $lifted;
    }

    private static function window(array $window): string
    {
        $name = Html::tag('span', Html::encode($window['title']));
        if ($window['used'] === null) {
            return Html::tag('li', $name . Html::tag('span', 'Обновился, свежих данных ещё нет'));
        }
        $warn = EngineLimits::warnPercent();
        $split = '';
        if (isset($window['codePercent'])) {
            $code = $window['codePercent'];
            $other = round($window['used'] - $code, 2);
            $split = Html::tag('small', 'Из месячного лимита на Kimi Code ушло ' . str_replace('.', ',', (string)$code)
                . ' %, на остальное — ' . str_replace('.', ',', (string)$other) . ' %', ['class' => 'sx-text--muted']);
        }
        $tone = $window['used'] >= 100 ? 'danger' : ($warn > 0 && $window['used'] >= $warn ? 'warning' : 'success');
        return Html::tag('li', $name
            . Html::tag('span', 'Израсходовано ' . str_replace('.', ',', (string)$window['used']) . ' %'
                . Html::tag('span', Html::tag('i', '', ['style' => 'width:' . $window['used'] . '%']), ['class' => 'sx-ai-limits__bar is-' . $tone, 'aria-hidden' => 'true']))
            . $split
            . Html::tag('small', $window['resetsAt'] === null ? ($window['used'] > 0 ? 'Когда обновится, неизвестно' : 'Не тронут') : 'Обновится ' . Html::encode(self::at($window['resetsAt'])), ['class' => 'sx-text--muted']));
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
                    Yii::$app->session->setFlash(self::FLASH, ['success', 'Подключение «' . EngineLimits::title($engine) . '» снова принимает поручения.']);
                }
                return $action->controller->redirect((string)BackendUrlHelper::createByParams([self::ROUTE . 'index'])->setBackendParamsByCurrentRequest()->url);
            },
        ];
    }

    /** «Обновить»: asks at once; what the former check has just brought is fresh enough. */
    public static function refreshAction(): array
    {
        return [
            'class' => \skeeks\cms\backend\ViewBackendAction::class,
            'name' => 'Обновить лимиты',
            'isVisible' => false,
            'accessCallback' => static fn() => Projects::isAdmin(),
            'callback' => static function ($action) {
                if (!Projects::isAdmin()) {
                    throw new ForbiddenHttpException();
                }
                if (!Yii::$app->request->isPost) {
                    throw new MethodNotAllowedHttpException();
                }
                if (EngineCheck::wait() > 0) {
                    [$tone, $text] = ['success', 'Проверка была меньше минуты назад. Следующая — чуть позже.'];
                } else {
                    // The answer may take half a minute: other pages of the person must not wait for it.
                    Yii::$app->session->close();
                    $states = EngineCheck::run(true);
                    if (EngineCheck::viaGateway() && array_diff($states, ['ok', 'unsupported'])) {
                        [$tone, $text] = ['error', 'Часть подключений проверить не удалось. Время получения данных указано в отчёте.'];
                    } else {
                        [$tone, $text] = array_intersect(['old', 'offline'], $states) ? ['error', 'Исполнитель не ответил на проверку, показаны прежние данные.'] : ['success', in_array('busy', $states, true) ? 'Исполнитель занят поручениями: часть подключений проверим позже.' : 'Лимиты подключений проверены.'];
                    }
                }
                Yii::$app->session->setFlash(self::FLASH, [$tone, $text]);
                return $action->controller->redirect((string)BackendUrlHelper::createByParams([self::ROUTE . 'index'])->setBackendParamsByCurrentRequest()->url);
            },
        ];
    }
}
