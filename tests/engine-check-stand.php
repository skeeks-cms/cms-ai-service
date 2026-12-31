<?php
/**
 * Checks of the connections without a run (EngineCheck) in process on the local stand: an executor of any kind — silent, of a former version,
 * telling rubbish, an old message after a new one; money in another currency; a check closes and opens nothing; the warning about money once; our
 * own runs, tokens and cost apart from what is left; cards for administrators only; the button and the job.
 *
 * No executor: its answers are written here (ExecutorClient::$transport). One transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/engine-check-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\EngineCheck;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\EngineLimitsView;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Extension;
use skeeks\cms\ai\service\UnitAccount;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

$params['executorUrl'] = 'http://127.0.0.1:1';
$params['engines'] = ['codex', 'claude-kimi', 'claude-deepseek', 'antigravity'];
$params['engineTitles'] = ['codex' => 'Codex', 'claude-kimi' => 'Kimi', 'claude-deepseek' => 'DeepSeek', 'antigravity' => 'Gemini'];
$params['engineUsers'] = ['antigravity' => [1]];
unset($params['engineLimits']);
$params['units'] = [];
$package = (static fn(array $params): array => require dirname(__DIR__) . "/src/config/common.php")(["cmsAi" => $params]);
Yii::$app->notifications->kinds = $package["components"]["notifications"]["kinds"] + (array)Yii::$app->notifications->kinds;

/** Talks somebody else holds on the same connection. */
final class Spender extends Extension
{
    public array $days = [];

    public function spent(string $day): ?float
    {
        return (float)array_sum(array_filter($this->days, static fn(string $d): bool => $d >= $day, ARRAY_FILTER_USE_KEY));
    }
}
$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what, $detail = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ($detail === null ? '' : "\n" . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))));
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$now = time();
$reply = [200, null];
$asked = [];
ExecutorClient::$transport = static function (string $method, string $path, array $headers, ?string $body) use (&$reply, &$asked): array {
    $asked[] = [$method, $path, json_decode((string)$body, true)];
    return [$reply[0], [], is_string($reply[1]) ? $reply[1] : json_encode($reply[1])];
};
$money = static fn(string $total, string $currency = 'USD', bool $available = true): array => ['available' => $available, 'amounts' => [['currency' => $currency, 'total' => $total]]];
$w = static fn(int $window, $used, ?int $resets, ?int $at = null): array => ['window' => $window, 'usedPercent' => $used, 'resetsAt' => $resets, 'at' => $at ?? $now];
$say = static function (array $connections, ?int $at = null) use (&$reply): void {
    $reply = [200, ['version' => 1, 'connections' => array_map(static fn($c) => is_array($c) ? $c + ['at' => $at ?? time()] : $c, $connections)]];
};
$row = static fn(string $engine): ?array => (new Query())->from(EngineCheck::TABLE)->where(['engine' => $engine])->one() ?: null;
$window = static fn(string $engine, int $period): ?array => (new Query())->from(EngineLimits::TABLE)->where(['engine' => $engine, 'period' => $period])->one() ?: null;
$told = static fn(string $kind = EngineCheck::KIND_BALANCE): array => (new Query())->from('{{%cms_web_notify}}')->where(['kind' => $kind])->andWhere(['>=', 'created_at', $now - 5])->select('name')->groupBy('event_key')->orderBy('MIN(id)')->column();
$clear = static function () use ($db): void {
    foreach ([EngineCheck::TABLE, EngineLimits::TABLE, EngineLimits::LOG] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
};
$card = static function (string $engine): string {
    preg_match('~<section class="sx-ai-limits__engine" data-engine="' . $engine . '">.*?</section>~s', EngineLimitsView::render(), $m);
    return str_replace("\u{a0}", ' ', html_entity_decode(trim(preg_replace('/\s+/u', ' ', preg_replace('/<[^>]+>/', ' ', $m[0] ?? '')))));
};
$exit = 0;
try {
    $clear();
    $as(1);
    // ---------- a good answer ----------
    // Somebody holds talks on the connection that is told to do so, though nothing is spent yet.
    Yii::$app->params['cmsAiExtensions'] = ['kinds' => ['spender' => ['class' => Spender::class]]];
    $say(['codex' => ['status' => 'ok', 'windows' => [$w(300, 7, $now + 3600), $w(10080, 41, $now + 90000)]], 'claude-kimi' => ['status' => 'unsupported'],
        'claude-deepseek' => ['status' => 'ok', 'balance' => $money('12.34'), 'talk' => true], 'antigravity' => ['status' => 'ok', 'windows' => [$w(300, 37.6, $now + 3000), $w(10080, 0, null)]], 'stranger' => ['status' => 'ok', 'balance' => $money('1')]]);
    $states = EngineCheck::run();
    $ok($states === ['codex' => 'ok', 'claude-kimi' => 'unsupported', 'claude-deepseek' => 'ok', 'antigravity' => 'ok'] && $asked === [['POST', '/limits', ['version' => 1, 'fresh' => false]]], 'one question for all connections of the installation, a stranger is left out', [$states, $asked]);
    $ok((float)$window('codex', 300)['used_percent'] === 7.0 && (float)$window('antigravity', 300)['used_percent'] === 37.6 && json_decode($row('claude-deepseek')['balance'], true) === ['available' => true, 'amounts' => ['USD' => '12.34']], 'per cents go where those of runs go, money — as it was told');
    $html = [];
    foreach ($params['engines'] as $engine) {
        $html[$engine] = $card($engine);
    }
    $ok(str_contains($html['codex'], 'Израсходовано 7 %') && str_contains($html['codex'], 'Израсходовано 41 %') && str_contains($html['codex'], 'Получено сегодня в '), 'Codex: both periods and when it was told', $html['codex']);
    $ok(str_contains($html['antigravity'], 'Израсходовано 37,6 %') && str_contains($html['antigravity'], 'Не тронут'), 'Gemini: the same card, an untouched week has no time', $html['antigravity']);
    $ok(str_contains($html['claude-deepseek'], '12,34 $ на счёте у поставщика') && str_contains($html['claude-deepseek'], 'Наш расход') && str_contains($html['claude-deepseek'], 'разговоры гостей') && !str_contains($html['claude-deepseek'], 'Деньги заканчиваются') && !str_contains($html['claude-deepseek'], 'Израсходовано'), 'DeepSeek: money, not per cents', $html['claude-deepseek']);
    $ok(str_contains($html['claude-kimi'], 'Остаток поставщик не сообщает') && !str_contains($html['claude-kimi'], '%') && !str_contains($html['claude-kimi'], 'Получено'), 'Kimi: said as it is, no figure passes for what is left', $html['claude-kimi']);
    $ok(count(array_filter($html, static fn(string $c): bool => str_contains($c, 'У нас прошло Поручений Токенов 5 часов ') && str_contains($c, 'Сутки ') && str_contains($c, 'Неделя ') && str_contains($c, 'Последнее поручение ') && str_contains($c, 'Последний отказ по лимиту '))) === 4, 'every card has the same parts');
    $ok(!$told() && !$told(EngineLimits::KIND_LOW), 'enough of everything: nobody is told anything');

    // ---------- answers that are no good ----------
    $before = [$row('claude-deepseek')['balance'], $window('codex', 300)];
    $kept = static fn(): bool => [$row('claude-deepseek')['balance'], $window('codex', 300)] === $before;
    foreach (['silence' => [0, null, 'offline'], 'an error' => [500, 'oops', 'offline'], 'a restart' => [503, ['reason' => 'draining'], 'offline'], 'a former version' => [404, ['error' => 'Не найдено.'], 'old'], 'not JSON' => [200, '<html>', 'offline'], 'a list' => [200, [1, 2], 'offline'], 'another version' => [200, ['version' => 2, 'connections' => []], 'offline']] as $what => [$status, $body, $reason]) {
        $reply = [$status, $body];
        $ok(array_unique(array_values(EngineCheck::run(true))) === [$reason] && $kept() && EngineLimits::ban('codex') === null && $row('claude-deepseek')['is_talk'] == 1, "$what — the former figures stay, nothing is closed");
    }
    $reply = [404, null];
    EngineCheck::run();
    $ok(str_contains($card('codex'), 'не удалась: исполнитель прежней версии') && str_contains($card('codex'), 'Израсходовано 7 %') && str_contains($card('claude-deepseek'), '12,34 $'), 'an executor of a former version: its card says so beside the figures', $card('codex'));
    foreach (['not an array' => 'x', 'no state' => [], 'a strange state' => ['status' => 'fine'], 'ok with nothing' => ['status' => 'ok'], 'money as a number' => ['status' => 'ok', 'balance' => ['available' => true, 'amounts' => [['currency' => 'USD', 'total' => 5]]]], 'money as words' => ['status' => 'ok', 'balance' => $money('<b>5</b>')],
        'a strange currency' => ['status' => 'ok', 'balance' => $money('5', '$')], 'no word whether it works' => ['status' => 'ok', 'balance' => ['amounts' => [['currency' => 'USD', 'total' => '5']]]], 'no money at all' => ['status' => 'ok', 'balance' => ['available' => true, 'amounts' => []]], 'a time of next year' => ['status' => 'ok', 'balance' => $money('5'), 'at' => $now + 30000000]] as $what => $bad) {
        $say(['claude-deepseek' => $bad]);
        $ok(EngineCheck::run()['claude-deepseek'] === 'answer' && $kept(), "rubbish: $what — a failed check, the former figures stay");
    }
    $say(['codex' => ['status' => 'ok', 'windows' => [['window' => '300'] + $w(300, 5, null)]], 'claude-deepseek' => ['status' => 'failed', 'reason' => '<script>alert(1)</script>']]);
    EngineCheck::run();
    $ok($kept() && $row('claude-deepseek')['reason'] === 'answer' && !str_contains(EngineLimitsView::render(), '<script>alert'), 'a reason not of our list is not kept and not shown');
    $say(['claude-deepseek' => ['status' => 'failed', 'reason' => 'key']]);
    $ok(EngineCheck::run()['antigravity'] === 'absent' && str_contains($card('claude-deepseek'), 'поставщик не принял ключ') && str_contains($card('antigravity'), 'этого подключения нет') && EngineLimits::ban('claude-deepseek') === null, 'a connection that is off on the machine and a key that is not taken: said, not closed');

    // ---------- runs take every place of the machine ----------
    $clear();
    $db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => EngineCheck::KIND_BALANCE])->execute();
    EngineCheck::accept('codex', ['status' => 'ok', 'windows' => [$w(300, 20, $now + 3600, $now - 900)], 'at' => $now - 900], $now);
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('9.00'), 'talk' => true, 'at' => $now - 900], $now);
    $say(['codex' => ['status' => 'busy', 'windows' => [$w(300, 20, $now + 3600, $now - 900)]], 'claude-deepseek' => ['status' => 'busy', 'talk' => true], 'antigravity' => ['status' => 'busy']]);
    $states = EngineCheck::run();
    $ok($states['codex'] === 'busy' && (int)$window('codex', 300)['received_at'] === $now - 900 && $row('codex')['reason'] === null && str_contains($row('claude-deepseek')['balance'], '9.00') && (int)$row('claude-deepseek')['is_talk'] === 1, 'busy: the former figures stay with their own time', [$states, $window('codex', 300)]);
    $ok(str_contains($card('codex'), 'Израсходовано 20 %') && str_contains($card('codex'), 'Исполнитель занят поручениями, проверим позже.') && !str_contains($card('codex'), 'не удалась') && str_contains($card('antigravity'), 'Данных ещё нет.') && EngineLimits::ban('codex') === null, 'busy: said calmly, not as a failure', $card('codex'));
    EngineLimits::record('codex', [$w(300, 33, $now + 3600, $now)], null);
    EngineCheck::accept('codex', ['status' => 'busy', 'windows' => [$w(300, 20, $now + 3600, $now - 900)], 'at' => $now + 1], $now + 1);
    $ok((float)$window('codex', 300)['used_percent'] === 33.0, 'busy: figures told with the end of a run are not put back');

    // ---------- an old message after a new one ----------
    $clear();
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('9.00'), 'at' => $now], $now);
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('1.00'), 'at' => $now - 30], $now);
    $ok(str_contains($row('claude-deepseek')['balance'], '9.00') && !$told(), 'an older amount does not replace a newer one and warns nobody');
    EngineCheck::accept('claude-deepseek', ['status' => 'failed', 'reason' => 'timeout', 'at' => $now - 30], $now);
    $ok($row('claude-deepseek')['status'] === 'ok', 'nor does an older failure');
    EngineLimits::record('codex', [$w(300, 50, $now + 3600, $now)], null);
    EngineCheck::accept('codex', ['status' => 'ok', 'windows' => [$w(300, 20, $now + 3600, $now - 100)], 'at' => $now], $now);
    $ok((float)$window('codex', 300)['used_percent'] === 50.0, 'a check does not replace newer figures of a run');

    // ---------- a check closes and opens nothing ----------
    $clear();
    EngineCheck::accept('codex', ['status' => 'ok', 'windows' => [$w(300, 100, $now + 3600)], 'at' => $now], $now);
    $ok(EngineLimits::ban('codex') === null, '100 % in a check closes nothing');
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600]);
    EngineCheck::accept('codex', ['status' => 'ok', 'windows' => [$w(300, 10, $now + 3600, $now + 5)], 'at' => $now + 5], $now + 5);
    $ok((EngineLimits::ban('codex')['until'] ?? null) === $now + 3600, 'a refusal is not lifted by a check either');
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('0.00', 'USD', false), 'at' => $now], $now);
    $ok(EngineLimits::ban('claude-deepseek') === null && str_contains($card('claude-deepseek'), 'Нет денег на счёте'), 'no money: said, the connection is not closed');

    // ---------- the warning about money ----------
    $clear();
    $db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => EngineCheck::KIND_BALANCE])->execute();
    $t = $now - 3000;
    $pay = static function (array $balance) use (&$t): void {
        EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $balance, 'at' => $t += 60], $t);
    };
    $pay($money('5.00'));
    $ok(count($told()) === 0, 'the threshold itself is enough');
    foreach (['4.99', '4.50', '3.10', '0.40'] as $left) {
        $pay($money($left));
    }
    $ok(count($told()) === 1 && str_contains(str_replace("\u{a0}", ' ', $told()[0]), 'на счёте подключения «DeepSeek» осталось 4,99 $. Пополните счёт.'), 'told once, not every quarter of an hour', $told());
    $ok(str_contains($card('claude-deepseek'), 'Деньги заканчиваются'), 'the card says it as long as it is so');
    EngineCheck::accept('claude-deepseek', ['status' => 'failed', 'reason' => 'timeout', 'at' => $t += 60], $t);
    $pay($money('0.30'));
    $ok(count($told()) === 1, 'a failed check in between does not repeat it');
    $pay($money('-0.02', 'USD', false));
    $pay($money('0.01'));
    $pay($money('-0.02', 'USD', false));
    $ok(count($told()) === 2 && str_contains($told()[1], 'нет денег') && str_contains($told()[1], '−0,02'), 'the money is over — told once more, and once', $told());
    $pay($money('20.00'));
    $pay($money('4.00'));
    $ok(count($told()) === 3, 'paid and spent again — a new warning');
    $params['engineLimits'] = ['warnBalance' => ['USD' => 50, 'CNY' => 0]];
    $pay($money('80.00'));
    $pay($money('49.00'));
    $ok(count($told()) === 4, 'the threshold is a setting');
    $pay($money('80.00'));
    $pay($money('1.00', 'CNY'));
    $ok(count($told()) === 4 && str_contains($card('claude-deepseek'), '1,00 ¥'), 'another currency is shown in itself; 0 — no warning of little');
    $params['engineLimits'] = ['warnBalance' => 'x'];
    $pay($money('30.00', 'CNY'));
    $ok(count($told()) === 5 && str_contains($told()[4], '¥'), 'a yuan is not taken for a dollar; a wrong setting leaves the thresholds of the package');
    $pay(['available' => true, 'amounts' => [['currency' => 'CNY', 'total' => '0.00'], ['currency' => 'USD', 'total' => '18.00']]]);
    $ok($row('claude-deepseek')['told_level'] == 0 && str_contains($card('claude-deepseek'), '0,00 ¥ и 18,00 $'), 'enough on one of two accounts is enough');
    $pay($money('3.00', 'EUR'));
    $ok(count($told()) === 5 && str_contains($card('claude-deepseek'), '3,00 EUR'), 'a currency without a threshold is shown and not judged');
    $admins = EngineLimits::administrators();
    $people = (new Query())->from('{{%cms_web_notify}}')->where(['kind' => EngineCheck::KIND_BALANCE])->select('cms_user_id')->distinct()->column();
    $ok($people && !array_diff(array_map('intval', $people), $admins), 'only administrators are told');
    unset($params['engineLimits']);

    // ---------- old figures ----------
    $clear();
    $old = $now - EngineCheck::STALE - 60;
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('9.00'), 'at' => $old], $old);
    EngineLimits::record('codex', [$w(10080, 30, $now + 90000, $old)], null, [], false, $old);
    $ok(str_contains($card('claude-deepseek'), 'Устарело') && str_contains($card('codex'), 'Устарело') && str_contains($card('codex'), 'Израсходовано 30 %'), 'figures older than three checks are marked as old');

    // ---------- our own work ----------
    $chat = ChatApi::send(['message' => 'Проверка', 'engine' => 'codex', 'clientKey' => 'check-' . bin2hex(random_bytes(9))], []);
    $db->createCommand()->delete(ChatApi::RUN, ['engine' => ['claude-deepseek', 'claude-kimi']])->execute();
    $add = static function (string $engine, int $ago, int $in, int $out, ?float $usd, array $more = []) use ($db, $chat, $now): void {
        $source = (new Query())->from(ChatApi::RUN)->where(['id' => $chat['id']])->one();
        unset($source['id']);
        $db->createCommand()->insert(ChatApi::RUN, $more + ['engine' => $engine, 'request_key' => bin2hex(random_bytes(32)), 'job_run_id' => null, 'status' => 'succeeded', 'delivered_at' => $now - $ago - 60, 'finished_at' => $now - $ago, 'tokens_input' => $in, 'tokens_output' => $out, 'cost_usd' => $usd] + (array_key_exists('link_hash', $source) ? ['link_hash' => null] : []) + $source)->execute();
    };
    $add('claude-kimi', 100, 900, 100, null);
    $add('claude-kimi', 20000, 1500000, 0, null);
    $add('claude-kimi', 300000, 4000000, 0, null);
    $add('claude-kimi', 700000, 9000000, 0, null);
    $add('claude-kimi', 50, 5, 5, null, ['kind' => 'revert']);
    $add('claude-kimi', 50, 5, 5, null, ['delivered_at' => null]);
    $own = EngineCheck::own($now)['claude-kimi'];
    $ok(array_column($own['periods'], 'runs') === [1, 2, 3] && array_column($own['periods'], 'tokens') === [1000, 1501000, 5501000] && $own['last'] === $now - 100, 'runs and tokens for five hours, a day and a week; neither «Вернуть как было» nor a run that was never handed over', $own);
    EngineLimits::record('claude-kimi', null, ['resetsAt' => null]);
    $text = $card('claude-kimi');
    $ok(str_contains($text, 'Лимит исчерпан') && str_contains($text, 'Неделя 3 5,5 млн') && str_contains($text, 'Последний отказ по лимиту сегодня в '), 'Kimi: the last refusal, until when it is closed, our own work', $text);

    $day = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $now));
    $month = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-01', $now));
    $add('claude-deepseek', 0, 1000, 10, 0.25);
    $add('claude-deepseek', 0, 1000, 10, null);
    $add('claude-deepseek', $now - $month + 5, 1000, 10, 7.0);
    // What answers guests on the same account is told by an extension.
    Yii::$app->params['cmsAiExtensions'] = ['kinds' => ['spender' => ['class' => Spender::class, 'days' => [UnitAccount::format('Y-m-d', $now) => 0.5, UnitAccount::format('Y-m-d', $month - 7200) => 9.0]]]];
    $m = EngineCheck::money('claude-deepseek', true, $now);
    $ok(abs($m[0]['total'] - 0.75) < 1e-9 && $m[0]['talks'] === 0.5 && $m[0]['unpriced'] === 1 && abs($m[1]['total'] - 0.75) < 1e-9, 'spent today and this month: runs and talks with guests, the last month is not in it', $m);
    if ($day !== $month) {
        $add('claude-deepseek', $now - $day + 5, 1000, 10, 2.0);
        $m = EngineCheck::money('claude-deepseek', true, $now);
        $ok(abs($m[0]['total'] - 0.75) < 1e-9 && abs($m[1]['total'] - 2.75) < 1e-9, 'yesterday is in the month only');
    }
    $m = EngineCheck::money('claude-deepseek', false, $now);
    $ok($m[0]['talks'] === null && abs($m[0]['total'] - 0.25) < 1e-9, 'talks by another account are not counted here');
    EngineCheck::accept('claude-deepseek', ['status' => 'ok', 'balance' => $money('9.00'), 'talk' => true, 'at' => $now], $now);
    $ok(str_contains($card('claude-deepseek'), 'Сегодня 0,75 $ из них разговоры гостей 0,50 $, без цены 1 поручение'), 'the card says what the figure is made of', $card('claude-deepseek'));

    // ---------- the button, the job, who sees ----------
    $clerk = $person('Клерк', true);
    $button = EngineLimitsView::refreshAction();
    $flash = null;
    $act = static function () use ($button): int {
        try {
            ($button['callback'])((object)['controller' => new class { public function redirect($url) { return $url; } }]);
        } catch (yii\web\HttpException $e) {
            return $e->statusCode;
        }
        return 200;
    };
    $say(['codex' => ['status' => 'ok', 'windows' => [$w(300, 8, $now + 3600)]]]);
    $asked = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $as($clerk);
    $ok($act() === 403 && !($button['accessCallback'])() && EngineLimitsView::render() === '' && !$asked, 'an employee who is no administrator: neither the block nor the button');
    $as(1);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $ok($act() === 405 && !$asked, 'not by a link');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $ok($act() === 200 && !$asked, 'checked less than a minute ago: nobody is asked again');
    $db->createCommand()->update(EngineCheck::TABLE, ['checked_at' => $now - 61])->execute();
    $ok($act() === 200 && count($asked) === 1 && $asked[0][2]['fresh'] === true && (float)$window('codex', 300)['used_percent'] === 8.0, 'a minute later it asks for fresh figures');
    $ok($act() === 200 && count($asked) === 1, 'the second press at once asks nobody');
    unset($_SERVER['REQUEST_METHOD']);
    $html = EngineLimitsView::render();
    $ok(str_contains($html, 'Обновить') && str_contains($html, 'engine-limit-refresh') && str_contains($html, '_csrf'), 'the button is a form with the CSRF token');
    $params['engineUsers'] = ['antigravity' => [$clerk]];
    $ok(!str_contains(EngineLimitsView::render(), 'Gemini') && str_contains(EngineLimitsView::render(), 'DeepSeek'), 'a connection of another person is not shown even to an administrator');

    $type = Yii::$app->jobRegistry->types[EngineCheck::JOB_TYPE] ?? null;
    $package = (static function (array $params): array {
        return require dirname(__DIR__) . '/src/config/common.php';
    })(['cmsAi' => ['executorUrl' => 'http://x']]);
    $off = (static function (array $params): array {
        return require dirname(__DIR__) . '/src/config/common.php';
    })(['cmsAi' => []]);
    $ok(isset($package['components']['jobRegistry']['types'][EngineCheck::JOB_TYPE], $package['components']['notifications']['kinds'][EngineCheck::KIND_BALANCE]) && $package['components']['cmsAgent']['jobs'][EngineCheck::JOB_TYPE]['interval'] === 900 && !isset($off['components']['jobRegistry']['types'][EngineCheck::JOB_TYPE]), 'the job is there only with an executor, every quarter of an hour');
    $params['engineLimits'] = ['gateway' => true, 'primary' => ['codex' => 'gw/first']];
    $params['gateway']['connections'] = ['codex' => ['gw' => ['first' => 'First profile', 'second' => 'Second profile']]];
    $at = time() + 230;
    $db->createCommand()->delete(EngineCheck::TABLE)->execute();
    $report = static fn($used) => ['status' => 'ok', 'at' => $at, 'windows' => [['window' => 300, 'usedPercent' => $used, 'at' => $at, 'resetsAt' => $at + 3600]]];
    $result = EngineCheck::storeReports(['gw' => ['first' => $report(11.1), 'second' => $report(78.9), 'other' => $report(97.1)]], $at);
    $html = EngineLimitsView::render();
    $ok($result['codex'] === 'ok' && str_contains($html, 'First profile') && str_contains($html, 'Second profile') && str_contains($html, '11,1 %') && str_contains($html, '78,9 %') && !str_contains($html, '97,1 %'), 'independent limits for two profiles of one engine, unknown profile excluded', $result);
    EngineCheck::storeReports(['gw' => ['first' => $report(12.1)]], $at + 5);
    $html = EngineLimitsView::render();
    $ok(str_contains($html, '12,1 %') && str_contains($html, '78,9 %') && str_contains($html, 'на шлюзе нет подключения'), 'missing second subscription retains its last figures with warning');
    $params['gateway']['codexCatalog'] = ['first' => 'gw', 'second' => 'gw'];
    $params['gateway']['subscriptions']['studio'][1]['codex'] = 'first';
    $params['models'] = ['a' => ['engine' => 'codex'], 'b' => ['engine' => 'codex'], 'c' => ['engine' => 'codex', 'hidden' => true]];
    $ids = static fn() => array_column(\skeeks\cms\ai\service\ModelCatalog::forEngine('codex'), 'id');
    EngineCheck::storeReports(['gw' => ['first' => ['at' => $at + 6, 'models' => ['a', 'c']] + $report(12), 'second' => ['at' => $at + 6, 'models' => ['b']] + $report(99)]], $at + 6);
    $ok($ids() === ['a'], 'catalog intersects CRM visibility and never pools subscriptions', $ids());
    $params['gateway']['subscriptions']['studio'][1]['codex'] = 'second';
    $ok($ids() === ['b'], 'switching profile switches catalog');
    EngineCheck::storeReports([], $at + 7);
    $ok($ids() === ['b'], 'offline keeps the last catalog for this profile');
    unset($params['gateway']['subscriptions']['studio'][1]['codex']);
    $ok($ids() === [], 'no profile does not expose another catalog');
    $params['gateway']['googleCatalog'] = ['neon' => 'gw', 'helium' => 'gw'];
    $params['gateway']['connections']['antigravity'] = ['gw' => ['neon' => 'Neon', 'helium' => 'Helium']];
    $params['gateway']['subscriptions']['studio'][1]['antigravity'] = 'neon';
    $params['models'] += ['gemini-4-neon' => ['engine' => 'antigravity'], 'gemini-helium' => ['engine' => 'antigravity']];
    $google = static fn() => array_column(\skeeks\cms\ai\service\ModelCatalog::forEngine('antigravity'), 'id');
    EngineCheck::storeReports(['gw' => ['neon' => ['at' => $at + 8, 'models' => ['gemini-4-neon', 'gemini-other']] + $report(12),
        'helium' => ['at' => $at + 8, 'models' => ['gemini-helium']] + $report(99)]], $at + 8);
    $ok($google() === ['gemini-4-neon'], 'only configured Google models from the current subscription', $google());
    $params['gateway']['subscriptions']['studio'][1]['antigravity'] = 'helium';
    $ok($google() === ['gemini-helium'], 'separate Google profiles');
    EngineCheck::storeReports([], $at + 9);
    $ok($google() === ['gemini-helium'], 'Google catalog survives outage');
    unset($params['gateway']['subscriptions']['studio'][1]['antigravity']);
    $ok($google() === [], 'no Google subscription, no catalog');
    $params['gateway']['connections']['claude-kimi'] = ['gw' => ['k1' => 'First Kimi', 'k2' => 'Second Kimi']];
    $params['engineLimits']['primary']['claude-kimi'] = 'gw/k1';
    $at += 10;
    $month = ['window' => 44640, 'period' => 'month', 'at' => $at, 'usedPercent' => 10.57, 'codePercent' => 8.13, 'resetsAt' => $at + 31 * 86400];
    $first = ['status' => 'ok', 'at' => $at, 'windows' => [$w(300, 2.09, $at + 1200, $at), $month]];
    $second = ['status' => 'ok', 'at' => $at, 'windows' => [array_replace($month, ['usedPercent' => 4.12, 'codePercent' => 107])]];
    EngineCheck::storeReports(['gw' => ['k1' => $first, 'k2' => $second]], $at);
    $html = EngineLimitsView::render();
    $ok(str_contains($html, 'First Kimi') && str_contains($html, 'Second Kimi') && str_contains($html, 'Месяц')
        && str_contains($html, '2,09 %') && str_contains($html, '10,57 %') && str_contains($html, '4,12 %'), 'Kimi separate profiles and two decimals');
    $ok(substr_count($html, 'Kimi Code') === 1 && str_contains($html, '8,13 %') && str_contains($html, '2,44 %'), 'Kimi monthly components without invalid share');
    EngineCheck::storeReports(['gw' => ['k2' => $second]], $at + 1);
    $snap = EngineCheck::states()['claude-kimi']['connections'];
    $ok($snap['gw/k1']['status'] === 'failed' && $snap['gw/k1']['windows'][1]['resetsAt'] === $month['resetsAt']
        && $snap['gw/k1']['windows'][1]['codePercent'] === 8.13 && $snap['gw/k2']['status'] === 'ok', 'Kimi keeps the last snapshot on failure of only one account');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1500) . "\n");
    $exit = 1;
} finally {
    ExecutorClient::$transport = null;
    skeeks\cms\ai\service\Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
}
exit($exit);
