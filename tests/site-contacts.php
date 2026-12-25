<?php
/**
 * Contacts of a guest are taken out before the model sees his words (SiteContacts): what becomes a mark and what stays as it is. No application,
 * no database: php tests/site-contacts.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\SiteContacts;

require dirname(__DIR__) . '/src/SiteContacts.php';
$checks = 0;
$ok = static function (bool $condition, string $what, $more = '') use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, 'FAILED: ' . $what . ' ' . json_encode($more, JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$hide = static function (string $text): array {
    $marks = [];
    return [SiteContacts::hide($text, $marks), $marks];
};
foreach ([
    'телефон' => ['+7 900 000-00-02', '8 (900) 000 00 03', '89000000003', '8900 000 00 03', '7-900-000-00-03', '900 000 00 03', '9000000003', '(4822) 12-34-56', '+375 29 123-45-67', '123-45-67', '+7(900)0000003', '8–900–000–00–03', "8\u{A0}900\u{A0}000\u{A0}00\u{A0}03",
        'восемь девятьсот ноль ноль ноль ноль ноль ноль три', 'восемь, девятьсот, двести, тридцать, сорок пять, шестьдесят семь'],
    'почта' => ['anya@example.org', 'Anya.Test+site@Example.org', 'имя@пример.рф', 'oleg собака example точка org', 'oleg (at) example.org', 'anya @ example.org'],
    'мессенджер' => ['@marina_example', 'https://t.me/marina_example', 't.me/marina', 'https://wa.me/79000000003', 'vk.com/id12345', 'https://vk.com/marina', 'vk.me/marina', 'max.ru/u/marina', 'https://api.whatsapp.com/send?phone=79000000003'],
] as $type => $values) {
    foreach ($values as $value) {
        [$text, $marks] = $hide('Пишите: ' . $value . ', жду');
        $ok($text === "Пишите: [$type 1], жду" && count($marks) === 1 && SiteContacts::show($text, $marks) !== $text, "метка вместо «{$value}»", $text);
    }
}
[$text] = $hide('Мой телеграм marina_example, ещё вк: olegfoto');
$ok($text === 'Мой телеграм [мессенджер 1], ещё вк: [мессенджер 2]', 'имя в мессенджере без @', $text);
foreach (['Работы: https://example.org/loft и https://example.org/bar', 'Образец vk.com/album-123_456, vk.com/wall-1_2, vk.com/club123', 'Пост t.me/channel/123', 'Кружки 1800 2200 3500, вазы 3500', 'цены 800 1200 3500 рублей', 'С 2012 года, 1500 ₽, 8–20, 12.06.2027',
    'с восьми до восьми, полторы тысячи', '2021–2026 бюро, 2018–2021 мастерская', 'от 900 до 1 500 000 ₽', 'два, три, четыре зала', 'артикул 12345678', 'макс 30 человек, телеграм есть', 'сайт в стиле behance.net/marina', 'доставка 10 000 000 ₽'] as $value) {
    [$text, $marks] = $hide($value);
    $ok($text === $value && !$marks, "не контакт: «{$value}»", $text);
}
[$text, $marks] = $hide('Звоните 8 900 000-00-03 или +7 (900) 000 00 03, жене 8 900 000 00 04');
$ok($text === 'Звоните [телефон 1] или [телефон 1], жене [телефон 2]', 'один номер в двух записях — одна метка, другой — вторая', $text);
[$text, $marks] = $hide('Запиши [телефон 1] и [почта 7] [Мессенджер 2]');
$ok(!$marks && !str_contains($text, '['), 'метка, набранная человеком, ничего не значит', $text);
$marks = [];
SiteContacts::hide('8 900 000 00 03, a@example.org, @marina_x', $marks);
$fits = static fn(string $field, $value): bool => SiteContacts::fits($field, $value, $marks);
$ok($fits('contact.phone', '[телефон 1]') && $fits('contact.email', '[почта 1]') && $fits('contact.messenger', 'Telegram [мессенджер 1]') && $fits('contact.messenger', 'WhatsApp, [телефон 1]'), 'своя метка подходит своему полю');
$ok(!$fits('contact.phone', '[телефон 2]') && !$fits('contact.phone', '[почта 1]') && !$fits('contact.phone', '+7 900 000-00-09') && !$fits('contact.email', 'b@example.org') && !$fits('contact.messenger', '@other') && !$fits('contact.phone', '[телефон 1], +7 900 111') && !$fits('contact.phone', ['[телефон 1]']), 'выдуманная метка, чужой вид и контакт словами не проходят');
$ok(SiteContacts::unknown('Запишу [телефон 3]', $marks) && !SiteContacts::unknown('Ваш [телефон 1]', $marks), 'неизвестная метка видна');
$marks = [];
$ok(SiteContacts::line('contact.phone', '12-34-56', $marks) === '[телефон 1]' && SiteContacts::show('[телефон 1]', $marks) === '12-34-56', 'контакт, вписанный в свою строку, — всегда метка');
echo "OK: $checks checks\n";
