<?php

namespace skeeks\cms\ai\service;

/**
 * Shared skills of the package (knowledge/) as a run gets them: the text for the one who writes, the names of the files beside it and
 * a file by its name.
 *
 *   knowledge/skills/<name>/                     employees only
 *   knowledge/targets/<kind>/                    how a site of the kind is made: runs with the key of such a site, both audiences
 *   knowledge/targets/<kind>/skills/<name>/      more skills of the same runs
 *
 *   knowledge/targets/<kind>/sets/<set>/<name>/  skills of one set only (SiteSets)
 *
 *   Two ways to make a site (SiteBrief::way), never both at once: WAYS names the skills of each; a line that begins with «[по брифу] » or
 *   «[из набора] » is for one of them. «[со скриптом] », «[без скрипта] » — whether pages of this run may have a script; SCRIPTS is the skill of it. «[вид программы] », «[вид навыков] » — for the sets whose look is chosen so; «[с site_craft] » — for the set that has it.
 *   «[в заходах] », «[в один заход] » — the first site made in passes (SitePasses), and every other work with a site. A line may have two marks.
 *
 * One text serves both audiences: a line that begins with «[сотруднику] » or «[клиенту] » is for one of them. A folder of a skill may have
 * files/ — samples the assistant takes one by one (bridge agentSkillFile). «{{каталог}}» in the text becomes their list, made of the
 * first comment of every file. The project has its own order, so that sites made of the same samples are not alike, and only its first
 * few variants of a block are described: a long list is not read by anyone. The rest are named in one line and given all the same.
 */
final class Skills
{
    /** A file of a skill: small text only. */
    private const FILE = '~^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+){0,2}\.(html|css|js|md|svg|csv|py)$~D';
    /** Groups of the list in their order: what it is and how many are described; the other files are not in the list, only given. */
    private const SHOWN = ['characters' => ['Характеры', 4], 'hero' => ['Первые экраны', 3], 'services' => ['Услуги', 2], 'prices' => ['Цены', 2], 'works' => ['Работы', 2], 'reviews' => ['Отзывы', 2],
        'faq' => ['Вопросы', 2], 'contacts' => ['Контакты', 3], 'header' => ['Шапка (site.header), обычно её выбирает характер', 0], 'footer' => ['Подвал (site.footer), обычно его выбирает характер', 0]];
    private const MARK = '~^\[(сотруднику|клиенту|по брифу|из набора|вид программы|вид навыков|с site_craft|со скриптом|без скрипта|в заходах|в один заход)\] ?~u';
    private const SCRIPTS = 'page_script';
    private const WAYS = ['brief' => ['site_brief', 'frontend-design'], 'kit' => ['site_build']];

    /** @return array<int, array{name: string, description: string, body: string, files?: string[], label?: string}> */
    public static function forRun(bool $client, ?string $target, int $project, string $way = 'brief', string $set = SiteSets::BASE, bool $scripts = false, bool $passes = false): array
    {
        $skills = [];
        foreach (self::folders($client, $target, $way, $set) as $name => $folder) {
            if ($name === self::SCRIPTS && !$scripts) {
                continue;
            }
            $body = self::words((string)file_get_contents($folder . '/SKILL.md'), $client, $way, $set, $scripts, $passes);
            $files = self::files($folder);
            $skills[] = ['name' => $name, 'description' => preg_match('/^description:\s*(.+)$/m', $body, $m) ? trim($m[1]) : $name,
                'body' => str_replace('{{каталог}}', self::catalog($folder, $files, $project), $body)] + ($files ? ['files' => $files] : [])
                // What the work with it is called in the chat: a client is not told which set his site is made with.
                + (preg_match('/\A---\n(?:.+\n)*?label:\s*(.+)\n/', $body, $m) ? ['label' => trim($m[1])] : []);
        }
        return $skills;
    }

    /** The text of a file of a skill this run has; null — no such skill or file. */
    public static function file(bool $client, ?string $target, $skill, $file, string $set = SiteSets::BASE): ?string
    {
        $folder = is_string($skill) ? self::folders($client, $target, null, $set)[$skill] ?? null : null;
        // Only by the very name from the list: nothing of what came is made into a path before it is found there.
        return $folder !== null && is_string($file) && in_array($file, self::files($folder), true) ? (string)file_get_contents($folder . '/files/' . $file) : null;
    }

    /** @return string[] names of the skills */
    public static function names(bool $client, ?string $target, string $way = 'brief'): array
    {
        return array_values(array_diff(array_keys(self::folders($client, $target, $way)), [self::SCRIPTS]));
    }

    /** @return array<string, string> name → folder */
    private static function folders(bool $client, ?string $target, ?string $way = null, string $set = SiteSets::BASE): array
    {
        $root = dirname(__DIR__) . '/knowledge';
        $found = $client ? [] : (glob($root . '/skills/*/SKILL.md') ?: []);
        if ($target !== null && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $target)) {
            $own = $root . '/targets/' . $target;
            $found = array_merge($found, is_file($own . '/SKILL.md') ? [$own . '/SKILL.md'] : [], glob($own . '/skills/*/SKILL.md') ?: [], $way === 'kit' ? [] : (glob($own . '/sets/' . SiteSets::known($set) . '/*/SKILL.md') ?: []));
        }
        $folders = [];
        foreach ($found as $file) {
            $folders[basename(dirname($file))] = dirname($file);
        }
        $odd = $way === null ? [] : self::WAYS[$way === 'brief' ? 'kit' : 'brief'];
        return array_diff_key($folders, array_flip($way === 'kit' ? $odd : array_merge($odd, array_diff(self::WAYS['brief'], SiteSets::skills($set)))));
    }

    /** @return string[] */
    private static function files(string $folder): array
    {
        $root = $folder . '/files/';
        $files = array_map(static fn(string $path) => substr(str_replace('\\', '/', $path), strlen($root)), array_merge(glob($root . '*') ?: [], glob($root . '*/*') ?: [], glob($root . '*/*/*') ?: []));
        $files = array_values(array_filter($files, static fn(string $file) => preg_match(self::FILE, $file) && is_file($root . $file)));
        sort($files);
        return $files;
    }

    private static function words(string $text, bool $client, string $way, string $set, bool $scripts, bool $passes = false): string
    {
        $odd = [$client ? 'сотруднику' : 'клиенту', $way === 'brief' ? 'из набора' : 'по брифу', SiteSets::free($set) ? 'вид программы' : 'вид навыков', $set === 'craft' ? '' : 'с site_craft', $scripts ? 'без скрипта' : 'со скриптом', $passes ? 'в один заход' : 'в заходах'];
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            // A line may be for two of them at once: «[в один заход] [вид навыков] ».
            while (preg_match(self::MARK, $line, $m)) {
                if (in_array($m[1], $odd, true)) {
                    continue 2;
                }
                $line = (string)preg_replace(self::MARK, '', $line, 1);
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /** «- name — what it is» by groups, then the names of the rest; the order is the project's own and does not change from run to run. */
    private static function catalog(string $folder, array $files, int $project): string
    {
        $groups = [];
        foreach ($files as $file) {
            [$group, $name] = [dirname($file), pathinfo($file, PATHINFO_FILENAME)];
            if (isset(self::SHOWN[$group]) && preg_match('~^(?:<!--|/\*)\s*(\S[^\n]*?)\s*(?:-->|\*/|\n)~', (string)file_get_contents($folder . '/files/' . $file), $m)) {
                // A character is chosen by its name alone.
                $groups[$group][$group === 'characters' ? $name : $group . '/' . $name] = $m[1];
            }
        }
        $lines = [];
        foreach (self::SHOWN as $key => [$title, $size]) {
            $group = $groups[$key] ?? [];
            if (!$group) {
                continue;
            }
            uksort($group, static fn($a, $b) => strcmp(sha1($project . '|' . $a), sha1($project . '|' . $b)));
            $lines[] = '**' . $title . '**';
            foreach (array_slice($group, 0, $size) as $name => $about) {
                $lines[] = '- `' . $name . '` — ' . $about;
            }
            $rest = array_slice($group, $size);
            if ($rest) {
                $lines[] = '- ' . ($size ? 'не подошло — ещё ' : '') . implode('; ', array_map(static fn($name, $about) => '`' . $name . '`' . (preg_match('/Кому: ([^.]+)/u', $about, $m) ? ' (' . $m[1] . ')' : ''), array_keys($rest), $rest));
            }
        }
        return implode("\n", $lines);
    }
}
