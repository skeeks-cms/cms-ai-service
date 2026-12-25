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
$ok(count($values['hero']) >= 10 && count($values['fonts']) >= 24 && count($values['palette']) >= 12 && count($values['order']) >= 12 && count($values['footer']) >= 6 && count($values['motion']) >= 8 && $values['drawing'] === ['line', 'scheme', 'pattern', 'cutout', 'horizon'], 'the lists are long enough: ' . implode(', ', array_map(static fn($k, $v) => $k . ' ' . count($v), array_keys($values), $values)));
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
foreach (SiteKinds::codes() as $kind) {
    foreach ([true, false] as $photos) {
        foreach ([['warm'], ['strict'], ['playful', 'loud'], []] as $m => $moods) {
            [$worst, $hero, $fonts, $ways, $close] = [0, 0, 0, 0, 0];
            for ($s = 0; $s < 4; $s++) {
                $sites = $series(['kind' => $kind, 'photos' => $photos, 'moods' => $moods, 'drawing' => !$photos], "$kind-$photos-$m-$s");
                foreach ($sites as $i => $a) {
                    foreach (array_slice($sites, 0, $i) as $b) {
                        $worst = max($worst, $near($a, $b));
                    }
                }
                $hero = max($hero, max(array_count_values(array_column($sites, 'hero'))));
                $fonts = max($fonts, max(array_count_values(array_column($sites, 'fonts'))));
                $drawn = array_column($sites, 'drawing');
                $ways = max($ways, max(array_count_values(array_filter($drawn)) ?: [0]));
                foreach ($drawn as $i => $way) {
                    // How many sites back the same way was: 4 and more — never within the last three.
                    $close = max($close, $way !== null && in_array($way, array_slice($drawn, max(0, $i - 3), min(3, $i)), true) ? 1 : 0);
                }
            }
            $report[$kind . ($photos ? '' : ', без фото')][] = [$worst, $hero, $fonts, $ways, $close];
        }
    }
}
foreach ($report as $what => $rows) {
    [$worst, $hero, $fonts] = [max(array_column($rows, 0)), max(array_column($rows, 1)), max(array_column($rows, 2))];
    [$ways, $close] = [max(array_column($rows, 3)), max(array_column($rows, 4))];
    $bare = str_contains($what, 'без фото');
    $ok($worst <= 2 && $hero <= ($bare ? 3 : 2) && $fonts === 1 && ($bare ? $ways <= 3 && !$close : !$ways), "$what: 16 series by ten, two sites have at most $worst of " . ($bare ? 7 : 6) . " in common, one first screen at most $hero times, no fonts twice" . ($bare ? ", one way of drawing at most $ways times and never within three sites" : ', nothing is drawn'));
}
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
// ---------- the drawing ----------
$old = SiteLook::pick(['kind' => 'venue', 'photos' => false], [], 'x');
$none = SiteLook::pick(['kind' => 'venue', 'photos' => true, 'drawing' => false], [], 'x');
$drawn = SiteLook::pick(['kind' => 'venue', 'photos' => false, 'drawing' => true], [], 'x');
$ok(!array_key_exists('drawing', $old) && $none['drawing'] === null && array_diff_key($drawn, ['drawing' => 1]) === $old && $drawn['drawing'], 'not spoken of, not needed, drawn: three different things, and the other six do not depend on it');
$ok(!isset(SiteLook::words($old)['drawing'], SiteLook::words($none)['drawing']) && SiteLook::words($drawn)['drawing']['floor'] >= 8, 'a look without a drawing says nothing of it');
$floors = array_map(static fn($d) => SiteLook::words(['drawing' => $d] + $drawn)['drawing']['floor'], array_combine($values['drawing'], $values['drawing']));
$ok($floors === ['line' => 8, 'scheme' => 8, 'pattern' => 12, 'cutout' => 12, 'horizon' => 12], 'thin ways are measured by less');
$after = array_unique(array_map(static fn($i) => SiteLook::pick(['kind' => 'event', 'photos' => false, 'drawing' => true], [$old, $none, ['drawing' => 'line'] + $drawn, ['drawing' => 'horizon'] + $drawn], "a$i")['drawing'], range(0, 39)));
$ok(!in_array('horizon', $after, true) && !in_array('line', $after, true) && count($after) === 3, 'looks of sites made before there were drawings count and do not hinder: ' . implode(', ', $after));

$fixed = SiteLook::pick(['kind' => 'venue', 'photos' => true, 'fixed' => ['hero' => 'cover']], [['hero' => 'cover'] + $look], 'y');
$ok($fixed['hero'] === 'cover', 'a first screen named by the person stays, however often it was');
$again = SiteLook::pick(['kind' => 'venue', 'photos' => true], [], 'z', [$look]);
$ok($near($look, $again) === 0, '«Сделай по-другому»: nothing of the former look');
$ok(SiteLook::pick(['kind' => 'venue', 'photos' => true], [$look], 'q') === SiteLook::pick(['kind' => 'venue', 'photos' => true], [$look], 'q'), 'the same question has the same answer');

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
