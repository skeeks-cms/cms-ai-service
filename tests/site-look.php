<?php
/**
 * The look of a site chosen by the program (src/SiteLook.php, src/SiteKinds.php): every value fits its place, ten sites of one trade one after
 * another are not alike, for every kind of site, with photos and without. No database, no site.
 *
 *   php tests/site-look.php          the lists and the choice
 *   php tests/site-look.php --net    also asks Google Fonts for every address: it opens and has Cyrillic
 */
foreach (['SiteKinds', 'SiteBrief', 'SiteLook'] as $class) {
    require dirname(__DIR__) . '/src/' . $class . '.php';
}

use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteKinds;
use skeeks\cms\ai\service\SiteLook;

$checks = 0;
$ok = static function ($condition, string $label) use (&$checks) {
    if (!$condition) {
        fwrite(STDERR, "FAILED: $label\n");
        exit(1);
    }
    echo 'ok ' . ++$checks . " — $label\n";
};
$near = static fn(array $a, array $b): int => count(array_filter(array_intersect_assoc(array_filter($a), array_filter($b))));
$values = SiteLook::values();
$ok(count($values['hero']) >= 10 && count($values['fonts']) >= 24 && count($values['palette']) >= 12 && count($values['order']) >= 12 && count($values['footer']) >= 6 && count($values['motion']) >= 8 && count($values['manner']) >= 10 && $values['drawing'] === ['line', 'scheme', 'pattern', 'cutout', 'horizon'], 'the lists are long enough: ' . implode(', ', array_map(static fn($k, $v) => $k . ' ' . count($v), array_keys($values), $values)));
foreach ($values as $axis => $list) {
    foreach ($list as $value) {
        $look = array_map(static fn($v) => $v[0], $values);
        $look[$axis] = $value;
        $words = SiteLook::words($look);
        $title = SiteLook::title($axis, $value);
        if ($title === '' || $words[$axis] === null) {
            $ok(false, "$axis $value has no words");
        }
    }
}
$ok(true, 'every value has words for the model and a name for the card');
$shapes = array_map(static fn($h) => SiteLook::words(['hero' => $h] + array_map(static fn($v) => $v[0], $values))['hero']['shape'], $values['hero']);
$ok(count(array_keys($shapes, 'right')) === 1, '«the text on the left, a photo on the right» is one of ' . count($shapes));

/** Ten sites of one trade one after another. */
$series = static function (array $for, string $seed, int $n = 10): array {
    $done = [];
    for ($i = 0; $i < $n; $i++) {
        $done[] = SiteLook::pick($for, $done, $seed . '-' . $i);
    }
    return $done;
};
$report = [];
// The three ways a site gets its pictures: made for it, made beside the photos of the person, drawn by code.
$ways = ['создаём' => ['photos' => true, 'made' => true, 'own' => false, 'drawing' => false], 'свои и созданные' => ['photos' => true, 'made' => true, 'own' => true, 'drawing' => false], 'рисунок кодом' => ['photos' => false, 'made' => false, 'own' => false, 'drawing' => true]];
foreach (SiteKinds::codes() as $kind) {
    foreach ($ways as $way => $for) {
        [$axis, $rest] = $for['made'] ? ['manner', 4] : ['drawing', 3];
        foreach ([['warm'], ['strict'], ['playful', 'loud'], []] as $m => $moods) {
            [$worst, $hero, $fonts, $most, $close] = [0, 0, 0, 0, 0];
            for ($s = 0; $s < 4; $s++) {
                $sites = $series(['kind' => $kind, 'moods' => $moods] + $for, "$kind-$way-$m-$s");
                foreach ($sites as $i => $a) {
                    foreach (array_slice($sites, 0, $i) as $b) {
                        $worst = max($worst, $near($a, $b));
                    }
                    $close = max($close, in_array($a[$axis], array_column(array_slice($sites, max(0, $i - $rest), min($rest, $i)), $axis), true) ? 1 : 0);
                }
                $hero = max($hero, max(array_count_values(array_column($sites, 'hero'))));
                $fonts = max($fonts, max(array_count_values(array_column($sites, 'fonts'))));
                $most = max($most, max(array_count_values(array_column($sites, $axis))));
            }
            $report["$kind, $way"][] = [$worst, $hero, $fonts, $most, $close, $rest];
        }
    }
}
foreach ($report as $what => $rows) {
    [$worst, $hero, $fonts, $most, $close, $rest] = array_map(static fn($i) => max(array_column($rows, $i)), range(0, 5));
    $ok($worst <= 2 && $hero <= 3 && $fonts === 1 && $most <= ($rest === 4 ? 2 : 3) && !$close, "$what: 16 series by ten, two sites have at most $worst of 7 in common, one first screen at most $hero times, no fonts twice, one manner at most $most times and never within $rest sites");
}
// Dark ones do not come one after another, a mood of warmth is never a dark green.
$dark = static fn(array $l): bool => SiteLook::words($l)['palette']['dark'];
$pairs = $total = 0;
foreach (range(0, 19) as $s) {
    $row = array_map($dark, $series(['kind' => 'company', 'photos' => true, 'made' => true], "dark$s", 12));
    $total += count(array_filter($row));
    foreach (range(1, 11) as $i) {
        $pairs += $row[$i] && ($row[$i - 1] || ($i > 1 && $row[$i - 2])) ? 1 : 0;
    }
}
$ok($pairs <= 4 && $total > 20, "of 240 sites $total are dark, beside another dark one — $pairs");
$two = array_fill(0, 2, ['palette' => 'night'] + $sites[0]);
$ok($dark(SiteLook::pick(['kind' => 'venue', 'photos' => true, 'made' => true, 'tone' => 'dark'], $two, 'dd')) && !$dark(SiteLook::pick(['kind' => 'venue', 'photos' => true, 'made' => true], $two, 'dd')), 'a dark one asked for is dark, whatever was before');
$ok(!array_filter(SiteLook::fit(['kind' => 'venue', 'photos' => true, 'made' => true, 'moods' => ['warm']])['palette'], static fn($p) => $dark(['palette' => $p] + $sites[0])), '«тепло» is light');
// What it is worth: the same lists without looking back.
$bad = 0;
for ($s = 0; $s < 40; $s++) {
    $sites = array_map(static fn($i) => SiteLook::pick(['kind' => 'venue', 'photos' => true], [], "r$s-$i"), range(0, 9));
    $w = 0;
    foreach ($sites as $i => $a) {
        foreach (array_slice($sites, 0, $i) as $b) {
            $w = max($w, $near($a, $b));
        }
    }
    $bad += $w > 2;
}
$ok($bad > 5, "without looking back $bad series of 40 have a pair with more than two in common");

// ---------- the person's words ----------
$look = SiteLook::pick(['kind' => 'venue', 'photos' => true, 'tone' => 'dark'], [], 'x');
$ok(SiteLook::words($look)['palette']['dark'], 'asked for a dark one — a dark one');
$fit = SiteLook::fit(['kind' => 'resume', 'photos' => false]);
$ok(!array_intersect($fit['hero'], ['split', 'cover', 'band', 'trio']) && count($fit['hero']) >= 5 && !in_array('zoom', $fit['motion'], true), 'no photos — first screens and motions that need none, ' . count($fit['hero']) . ' of them');
$ok(!in_array('letter', SiteLook::fit(['kind' => 'shop', 'photos' => false])['hero'], true), 'a shop does not open with a letter');
$night = SiteLook::fit(['kind' => 'event', 'moods' => ['warm']])['palette'];
$ok(!in_array('night', $night, true) && !in_array('steel', $night, true) && !in_array('sea', $night, true) && count($night) >= 5, 'asked for warmth — no night blue: ' . implode(', ', $night));
// ---------- the pictures ----------
$old = SiteLook::pick(['kind' => 'venue', 'photos' => false], [], 'x');
$none = SiteLook::pick(['kind' => 'venue', 'photos' => false, 'made' => false, 'drawing' => false], [], 'x');
$drawn = SiteLook::pick(['kind' => 'venue', 'photos' => false, 'made' => false, 'drawing' => true], [], 'x');
$made = SiteLook::pick(['kind' => 'venue', 'photos' => true, 'made' => true, 'drawing' => false], [], 'x');
$ok(!array_key_exists('manner', $old) && $none === $old + ['manner' => null, 'drawing' => null] && $drawn === $old + ['drawing' => $drawn['drawing'], 'manner' => null] || $drawn == ['drawing' => $drawn['drawing'], 'manner' => null] + $old, 'not spoken of, not needed, drawn: three different things, and the other six do not depend on it');
$ok($drawn['drawing'] && !$drawn['manner'] && $made['manner'] && !$made['drawing'], 'pictures are made or drawn, never both');
$ok(!isset(SiteLook::words($none)['manner'], SiteLook::words($none)['drawing']) && !isset(SiteLook::words($old)['manner']) && preg_match('/no people, no faces|only as small anonymous figures/', SiteLook::words($made)['manner']['prompt']) === 1, 'a look without them says nothing of them; every request for a picture has what must not be there');
$floors = array_map(static fn($d) => SiteLook::words(['drawing' => $d] + $drawn)['drawing']['floor'], array_combine($values['drawing'], $values['drawing']));
$ok($floors === ['line' => 8, 'scheme' => 8, 'pattern' => 12, 'cutout' => 12, 'horizon' => 12], 'thin ways are measured by less');
$people = array_map([SiteLook::class, 'manner'], array_combine($codes = SiteLook::values()['manner'], $codes));
$ok(!array_filter($people, static fn($m) => $m['figures'] === $m['photo'] || str_contains($m['prompt'], 'Nobody in the picture') !== $m['photo'] || str_contains($m['prompt'], 'small anonymous figures') !== $m['figures'] || !str_contains($m['prompt'], 'No text, letters')),
    'a photo has nobody in it, a drawn manner may have small figures; neither has letters or logos');
$manners = static fn(string $kind, bool $own = false): array => SiteLook::fit(['kind' => $kind, 'photos' => true, 'made' => true, 'own' => $own])['manner'];
$styles = ['watercolor', 'papercut', 'riso'];
$ok(!array_intersect($manners('shop'), ['still', 'flatlay']) && !array_intersect($manners('portfolio'), ['still', 'scene']) && !array_diff(['still', 'texture', 'flatlay', 'scene'], $manners('venue')), 'nothing that would pass for real goods or works; a cup and bread in a café — by a photo');
$ok($manners('company', true) === ['texture', 'soft3d', 'editorial', 'gouache', 'light'], 'beside his own photos nothing that would be taken for them');
$least = 99;
foreach (SiteKinds::codes() as $kind) {
    foreach (array_merge([[]], array_map(static fn($m) => [$m], SiteLook::MOODS), [['warm', 'calm'], ['classic', 'strict'], ['playful', 'loud']]) as $moods) {
        $list = SiteLook::fit(['kind' => $kind, 'photos' => true, 'made' => true, 'moods' => $moods])['manner'];
        $least = min($least, count($list));
        $odd = array_intersect($list, $styles);
        if (($odd && !array_intersect($moods, ['classic', 'playful'])) || (in_array('watercolor', $odd, true) && !in_array('classic', $moods, true))) {
            $ok(false, "$kind, " . implode('+', $moods) . ': a stylisation nobody has asked for: ' . implode(', ', $odd));
        }
    }
}
$ok($least >= 6, "for every kind and mood at least $least manners, a stylisation only for a classic or a playful one");
$ok(SiteLook::fit(['kind' => 'company', 'photos' => true, 'made' => true, 'moods' => ['tech']])['manner'] === ['still', 'texture', 'flatlay', 'soft3d', 'editorial', 'light'], 'the mood chooses first: a technical one has no gouache');
$ok(SiteLook::fit(['kind' => 'company', 'photos' => true, 'made' => true, 'fixed' => ['manner' => 'papercut']])['manner'] === ['papercut'], 'or by the word of the person');
$photos = static fn(bool $food): int => count(array_filter(range(0, 59), static fn($i) => in_array(SiteLook::pick(['kind' => 'venue', 'photos' => true, 'made' => true, 'food' => $food], [], "f$i")['manner'], ['still', 'texture', 'flatlay', 'scene'], true)));
$ok($photos(true) === 60 && $photos(false) < 45, 'food, drink and materials — a photo first: ' . $photos(true) . ' of 60, of other sites ' . $photos(false));
$row = $series(['kind' => 'venue', 'photos' => true, 'made' => true, 'food' => true], 'cafe', 12);
$shot = count(array_filter($row, static fn($l) => in_array($l['manner'], ['still', 'texture', 'flatlay', 'scene'], true)));
$ok($shot >= 6 && $shot < 12, "twelve cafés one after another are not all alike: $shot by a photo");
$ok(!array_filter(SiteLook::fit(['kind' => 'event', 'photos' => true, 'made' => true])['hero'], static fn($h) => SiteLook::words(['hero' => $h] + $old)['hero']['shape'] === 'none'), 'a site with pictures opens with one');

$fixed = SiteLook::pick(['kind' => 'venue', 'photos' => true, 'fixed' => ['hero' => 'cover']], [['hero' => 'cover'] + $look], 'y');
$ok($fixed['hero'] === 'cover', 'a first screen named by the person stays, however often it was');
$again = SiteLook::pick(['kind' => 'venue', 'photos' => true], [], 'z', [$look]);
$ok($near($look, $again) === 0, '«Сделай по-другому»: nothing of the former look');
$ok(SiteLook::pick(['kind' => 'venue', 'photos' => true], [$look], 'q') === SiteLook::pick(['kind' => 'venue', 'photos' => true], [$look], 'q'), 'the same question has the same answer');

// ---------- to the point (trials of 26.12.2026: a restorer in cobalt and glass, a river in lilac and lemon) ----------
$said = ['реставратор мебели в Примерске' => 'wood', 'Прокат байдарок на реке Примерке' => 'water', 'кофейня «Полустанок» в бывшей железнодорожной кассе' => 'food', 'Бухгалтер для кафе и ресторанов' => 'abstract', 'психолог для взрослых' => 'abstract',
    'кафе на берегу озера' => 'food', 'студия флористики, букеты' => 'green', 'укладка плитки' => 'stone', 'ремонт квартир под ключ' => 'stone', 'автосервис' => 'metal', 'пошив штор' => 'cloth', 'походы в горы' => 'nature', 'груминг собак' => 'animals',
    'детский праздник' => 'children', 'автор детективов' => '', 'свадьба Ани и Пети' => '', 'горничные по вызову' => '', 'деревня Ивановка' => '', 'репетитор по английскому' => '', 'сырьё для заводов' => '', 'садитесь поудобнее' => '', 'горный велосипед напрокат' => 'nature', 'маркетплейс' => ''];
$wrong = array_filter($said, static fn($code, $text) => SiteLook::subject([$text]) !== $code, ARRAY_FILTER_USE_BOTH);
$ok(!$wrong, 'the subject by the words of the person, ' . count($said) . ' of them' . ($wrong ? ': ' . json_encode(array_map(static fn($t) => [$t, SiteLook::subject([$t])], array_keys($wrong)), JSON_UNESCAPED_UNICODE) : ''));
$ok(SiteLook::subject(['Полустанок', '', 'эспрессо; сырник; кофе']) === 'food' && SiteLook::subject([]) === '', 'no subject in the first text — the next one is asked');
$told = static fn(array $fields): string => SiteBrief::taste(['kind' => 'company', 'fields' => array_map(static fn($v) => ['v' => $v, 'from' => 'said', 'k' => 'company'], $fields)] + SiteBrief::blank())['subject'];
$ok($told(['about.what' => 'прокат байдарок на реке']) === 'water' && $told(['about.name' => 'Полустанок', 'content.goods' => [['title' => 'Капучино'], ['title' => 'Кофе в зёрнах']]]) === 'food' && $told(['about.what' => 'свадьба', 'content.facts' => [['title' => 'Гуляем на берегу реки']]]) === 'water', 'the brief gives the subject to the choice: his thing, then what he sells, then his facts');
$made = ['photos' => true, 'made' => true, 'own' => false, 'drawing' => false];
$many = static fn(array $for): array => array_merge(...array_map(static fn($s) => $series($for + $made, "s$s", 12), range(0, 9)));
$seen = static fn(array $looks, string $axis): array => array_values(array_unique(array_column($looks, $axis)));
$river = $many(['kind' => 'company', 'subject' => 'water', 'moods' => ['calm', 'fresh']]);
$ok(!array_diff($seen($river, 'palette'), ['sea', 'mint', 'sky', 'dew', 'paper-ink']) && count($seen($river, 'palette')) >= 3 && !in_array('light', $seen($river, 'manner'), true), 'boats, «спокойно и свежо» — 120 sites in ' . implode(', ', $seen($river, 'palette')) . '; ' . implode(', ', $seen($river, 'manner')));
$master = $many(['kind' => 'resume', 'subject' => 'wood', 'moods' => ['strict', 'loud']]);
$ok(!array_diff($seen($master, 'palette'), ['clay', 'honey', 'fir', 'coal', 'paper-ink']) && !array_diff($seen($master, 'manner'), ['texture', 'still', 'flatlay', 'scene', 'gouache']), 'a restorer of furniture, «строго и с характером» — ' . implode(', ', $seen($master, 'palette')) . '; ' . implode(', ', $seen($master, 'manner')));
$cafe = $many(['kind' => 'venue', 'subject' => 'food', 'food' => true, 'moods' => ['warm', 'calm']]);
$ok(!array_diff($seen($cafe, 'palette'), ['clay', 'honey', 'berry']) && count($seen($cafe, 'palette')) >= 2, 'a café, «тепло и спокойно» — ' . implode(', ', $seen($cafe, 'palette')) . '; ' . implode(', ', $seen($cafe, 'manner')));
$subjects = ['water', 'wood', 'food', 'green', 'stone', 'metal', 'cloth', 'nature', 'animals', 'children', ''];
$few = 99;
foreach ($subjects as $subject) {
    foreach (SiteKinds::codes() as $kind) {
        foreach ([false, true] as $own) {
            foreach (array_merge([[]], array_map(static fn($m) => [$m], SiteLook::MOODS), [['calm', 'fresh'], ['strict', 'loud']]) as $moods) {
                foreach (['', 'dark', 'light'] as $tone) {
                    $fit = SiteLook::fit(['kind' => $kind, 'subject' => $subject, 'moods' => $moods, 'tone' => $tone, 'own' => $own] + $made);
                    $few = min($few, count($fit['manner']));
                    if (in_array('light', $fit['manner'], true) || !$fit['manner'] || !$fit['palette'] || ($tone !== '' && array_filter($fit['palette'], static fn($p) => $dark(['palette' => $p] + $sites[0]) !== ($tone === 'dark')))) {
                        $ok(false, "$subject, $kind, " . implode('+', $moods) . ", $tone: " . json_encode($fit['palette']) . json_encode($fit['manner']));
                    }
                }
            }
        }
    }
}
$ok($few >= 2, "every subject, kind, mood and tone has a colour and at least $few manners; an abstraction for none of them, the tone he has named is kept");
$ok(in_array('light', SiteLook::fit(['kind' => 'company', 'subject' => 'abstract'] + $made)['manner'], true) && SiteLook::fit(['kind' => 'resume', 'subject' => 'wood', 'fixed' => ['manner' => 'light']] + $made)['manner'] === ['light'], 'an abstraction — for a trade with nothing to show, or by the word of the person');
$hue = static fn(string $h): array => SiteLook::fit(['kind' => 'company', 'subject' => 'water', 'hue' => $h] + $made)['palette'];
$ok($hue('violet') === ['plum', 'lilac'] && $hue('green') === ['fir', 'mint', 'dew'], 'a colour he has asked for himself is stronger than the subject');
$near4 = 0;
foreach (array_chunk($master, 12) as $row) {
    foreach ($row as $i => $l) {
        $near4 += $i && $l['manner'] === $row[$i - 1]['manner'] ? 1 : 0;
    }
}
$ok(!$near4, 'with few to choose from a manner still never stands twice in a row');
$old = SiteLook::fit(['kind' => 'resume', 'moods' => ['strict']] + $made);
$ok(in_array('cobalt', $old['palette'], true) && in_array('light', $old['manner'], true), 'a look made before the subjects is still a good one: old sites keep their colours');

if (in_array('--net', $argv, true)) {
    $urls = [];
    foreach ($values['fonts'] as $f) {
        $w = SiteLook::words(['fonts' => $f] + array_map(static fn($v) => $v[0], $values))['fonts'];
        $urls[$f] = [$w, curl_init('https:' . $w['css'])];
    }
    $multi = curl_multi_init();
    foreach ($urls as [, $c]) {
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36']);
        curl_multi_add_handle($multi, $c);
    }
    do {
        curl_multi_exec($multi, $going);
        curl_multi_select($multi);
    } while ($going);
    foreach ($urls as $f => [$w, $c]) {
        $css = (string)curl_multi_getcontent($c);
        foreach (array_unique([$w['heading'], $w['text']]) as $family) {
            preg_match('~/\* cyrillic \*/\s*@font-face \{\s*font-family: \'' . preg_quote($family, '~') . "'~", $css) || $ok(false, "$f: $family " . curl_getinfo($c, CURLINFO_HTTP_CODE) . ' has no Cyrillic');
        }
    }
    $ok(true, count($urls) . ' addresses of fonts open and every family has Cyrillic');
}
echo "OK: $checks checks\n";
