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
 *   A package with a special work (RunWork) brings more for a run of it, $mode: `skills` — files SKILL.md read together with those of the kind, `sets` — those read after
 *   them, `drop` — names of skills this run does not get, `marks` — lines that begin with «[mark] »: true — for this run, false — not. The marks of ways to make a site
 *   (MARKS) are known here, since the text about the kind has them; without the package none of the ways is on. A line may have two marks.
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
    private const MARKS = ['по брифу' => false, 'из набора' => false, 'со скриптом' => false, 'без скрипта' => true];

    /** @return array<int, array{name: string, description: string, body: string, files?: string[], label?: string}> */
    public static function forRun(bool $client, ?string $target, int $project, array $mode = []): array
    {
        $skills = [];
        foreach (self::folders($client, $target, $mode) as $name => $folder) {
            $body = self::words((string)file_get_contents($folder . '/SKILL.md'), $client, (array)($mode['marks'] ?? []));
            $files = self::files($folder);
            $skills[] = ['name' => $name, 'description' => preg_match('/^description:\s*(.+)$/m', $body, $m) ? trim($m[1]) : $name,
                'body' => str_replace('{{каталог}}', self::catalog($folder, $files, $project), $body)] + ($files ? ['files' => $files] : [])
                // What the work with it is called in the chat: a client is not told which skills his site is made with.
                + (preg_match('/\A---\n(?:.+\n)*?label:\s*(.+)\n/', $body, $m) ? ['label' => trim($m[1])] : []);
        }
        return $skills;
    }

    /** The text of a file of a skill this run has; null — no such skill or file. */
    public static function file(bool $client, ?string $target, $skill, $file, array $mode = []): ?string
    {
        $folder = is_string($skill) ? self::folders($client, $target, $mode)[$skill] ?? null : null;
        // Only by the very name from the list: nothing of what came is made into a path before it is found there.
        return $folder !== null && is_string($file) && in_array($file, self::files($folder), true) ? (string)file_get_contents($folder . '/files/' . $file) : null;
    }

    /** @return string[] names of the skills */
    public static function names(bool $client, ?string $target, array $mode = []): array
    {
        return array_keys(self::folders($client, $target, $mode));
    }

    /** @return array<string, string> name → folder */
    private static function folders(bool $client, ?string $target, array $mode): array
    {
        $root = dirname(__DIR__) . '/knowledge';
        $found = $client ? [] : (glob($root . '/skills/*/SKILL.md') ?: []);
        if ($target !== null && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $target)) {
            $own = $root . '/targets/' . $target;
            $skills = array_merge(glob($own . '/skills/*/SKILL.md') ?: [], (array)($mode['skills'] ?? []));
            usort($skills, static fn(string $a, string $b): int => strcmp(basename(dirname($a)), basename(dirname($b))));
            $found = array_merge($found, is_file($own . '/SKILL.md') ? [$own . '/SKILL.md'] : [], $skills, (array)($mode['sets'] ?? []));
        }
        $folders = [];
        foreach ($found as $file) {
            $folders[basename(dirname($file))] = dirname($file);
        }
        return array_diff_key($folders, array_flip((array)($mode['drop'] ?? [])));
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

    private static function words(string $text, bool $client, array $marks): string
    {
        $marks = $marks + self::MARKS + ['сотруднику' => !$client, 'клиенту' => $client];
        $mark = '~^\[(' . implode('|', array_map(static fn($m): string => preg_quote((string)$m, '~'), array_keys($marks))) . ')\] ?~u';
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            // A line may be for two of them at once: «[в один заход] [вид навыков] ».
            while (preg_match($mark, $line, $m)) {
                if (!$marks[$m[1]]) {
                    continue 2;
                }
                $line = (string)preg_replace($mark, '', $line, 1);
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
