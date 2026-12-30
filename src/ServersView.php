<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\ai\service\assets\EngineLimitsAsset;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use Yii;
use yii\db\Expression;
use yii\db\Query;
use yii\helpers\Html;

/** «Серверы» above the list of the section «SkeekS AI» (Servers, ServerCheck): for administrators, only when there are several. Reads what the last check has told, asks nobody. */
final class ServersView
{
    public static function render(?int $now = null): string
    {
        if (!Projects::isAdmin() || !AiAccess::configured() || (!Servers::many() && !Gateway::configured())) {
            return '';
        }
        $now ??= time();
        EngineLimitsAsset::register(Yii::$app->view);
        $states = Servers::states();
        $services = Servers::services();
        $runs = (new Query())->from(ChatApi::RUN)->where(['status' => ChatApi::ACTIVE])->groupBy('code')->indexBy('code')
            ->select(['code' => new Expression('COALESCE([[server]], :main)', [':main' => Servers::MAIN]), 'going' => new Expression('SUM([[deliveries]] > 0)'), 'waiting' => new Expression('SUM([[deliveries]] = 0)')])->all();
        $cards = '';
        foreach (Servers::all() as $code => $server) {
            $state = $states[$code] ?? null;
            $facts = $state['facts'] ?? [];
            [$word, $tone] = self::state($code, $state, $now);
            $disk = $state === null ? '' : Servers::disk($state);
            $rows = [
                'Страна' => Servers::countryName($server['country']),
                'Модели' => ($server['models'] ?? $server['engines']) === null ? 'все' : implode(', ', $server['models'] ?? $server['engines']),
                'Подключение' => $server['gateway'] === null ? 'на самом сервере' : 'через шлюз ' . $server['gateway'] . (isset(Gateway::urls()[$server['gateway']]) ? '' : ' (его нет в настройках)'),
                'Услуг' => (string)($services[$code] ?? 0) . ($server['accepts'] ? '' : ', новых не принимает'),
                'Поручений' => (int)($runs[$code]['going'] ?? 0) . ' идёт, ' . (int)($runs[$code]['waiting'] ?? 0) . ' ждёт',
                'Мест клиентам' => (string)Servers::places($code),
                'Диск' => $disk === '' ? 'нет данных' : 'занят на ' . str_replace('.', ',', (string)$facts['disk']) . ' %, предел ' . $facts['diskLimit'] . ' %',
                'Резервная копия' => !isset($facts['backup']) ? 'нет данных' : ($facts['backup'] > 0 ? UnitAccount::format('d.m.Y H:i', $facts['backup']) : 'нет'),
                'Картинки' => $state === null ? 'нет данных' : (!empty($facts['images']) ? 'создаются' : 'недоступны'),
                'Программы' => !isset($facts['noTools']) ? 'нет данных' : ($facts['noTools'] ? 'не хватает: ' . implode(', ', $facts['noTools']) : 'весь набор'),
                'Версия' => ($facts['version'] ?? '') ?: 'нет данных',
            ];
            $list = '';
            foreach ($rows as $title => $value) {
                $list .= Html::tag('div', Html::tag('dt', $title) . Html::tag('dd', Html::encode($value)));
            }
            $cards .= Html::tag('section', Html::tag('div', Html::tag('h3', Html::encode($server['name'])) . Html::tag('span', $word, ['class' => 'sx-status sx-status--' . $tone]), ['class' => 'sx-ai-limits__head'])
                . Html::tag('dl', $list) . Html::tag('small', $state === null || !$state['checked_at'] ? 'Ещё не проверялся.' : 'Проверен ' . Html::encode(UnitAccount::format('d.m.Y H:i', $state['checked_at'])) . '.', ['class' => 'sx-text--muted']),
                ['class' => 'sx-ai-limits__engine', 'data-server' => $code]);
        }
        foreach (Gateway::configured() ? array_keys(Gateway::urls()) : [] as $name) {
            $state = $states['gw:' . $name] ?? null;
            $facts = $state['facts'] ?? [];
            [$word, $tone] = $state === null || !$state['checked_at'] ? ['Не проверен', 'warning'] : ($state['failed_since'] > 0 ? ['Не отвечает', 'danger'] : ['Работает', 'success']);
            $cards .= Html::tag('section', Html::tag('div', Html::tag('h3', 'Шлюз моделей ' . Html::encode($name)) . Html::tag('span', $word, ['class' => 'sx-status sx-status--' . $tone]), ['class' => 'sx-ai-limits__head'])
                . Html::tag('dl', Html::tag('div', Html::tag('dt', 'Расход сегодня') . Html::tag('dd', !isset($facts['today']) ? 'нет данных' : Html::encode(EngineCheck::amount('USD', $facts['today'] / 1000000) . ' из ' . EngineCheck::amount('USD', $facts['limit'] / 1000000))))
                    . Html::tag('div', Html::tag('dt', 'Версия') . Html::tag('dd', Html::encode(($facts['version'] ?? '') ?: 'нет данных')))), ['class' => 'sx-ai-limits__engine', 'data-server' => 'gw:' . $name]);
        }
        return BackendSurfaceWidget::widget(['title' => 'Серверы', 'hint' => 'Услуга клиента живёт на одном сервере. Проверяются раз в 5 минут.', 'responsive' => true,
            'content' => Html::tag('div', $cards, ['class' => 'sx-ai-limits']), 'options' => ['class' => 'sx-ai-limits-block']]);
    }

    /** @return array{0:string,1:string} the word and its tone */
    private static function state(string $code, ?array $state, int $now): array
    {
        if (Servers::base($code) === '') {
            return ['Не настроен', 'danger'];
        }
        if ($state === null || !$state['checked_at']) {
            return ['Не проверен', 'warning'];
        }
        if ($state['failed_since'] > 0) {
            if (isset($state['facts']['missedAt'])) {
                return in_array('down', $state['told'], true) ? ['Не отвечает', 'danger'] : ['Проверим повторно', 'warning'];
            }
            return in_array('key', $state['told'], true) ? ['Не принимает ключ', 'danger'] : ['Не отвечает', 'danger'];
        }
        if ($state['checked_at'] < $now - Servers::STALE) {
            return ['Давно не проверялся', 'warning'];
        }
        return match (Servers::disk($state)) {
            'full' => ['Место закончилось', 'danger'],
            'near' => ['Место заканчивается', 'warning'],
            default => ['Работает', 'success'],
        };
    }
}
