<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\console;

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Workspace;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Moving the files SkeekS AI kept in the CRM database to the executor (technical project crm/ai-workspaces.md, section
 * 6; step З1в-7). Before working folders the files of a project lived in cms_ai_project_file / cms_ai_project_blob and
 * the bytes of attachments in cms_ai_attachment.content.
 *
 *   php yii cms-ai-files/import            what would be moved, nothing changes (a dry run)
 *   php yii cms-ai-files/import --apply    moves: per project one commit «Перенос из базы CRM» (a file already in the
 *                                          project is kept, the database's version goes to from-database/<path>),
 *                                          attachments into the executor's store with their key
 *   php yii cms-ai-files/verify            reads everything moved back from the executor and compares fingerprints
 *
 * Only for an installation older than 1.0.0; the number of a project is that of its site here (the projects of 1.3.0 came
 * after these tables were gone).
 *
 * Repeatable: a moved file has the journal record «moved» (cms_ai_project_file_log), a moved attachment its store key;
 * both are skipped next time. Then the migration m261220_210000 removes the old tables and the column (it refuses
 * while anything is not moved).
 */
final class FilesController extends Controller
{
    /** @var bool move for real (without it — only what would be moved) */
    public $apply = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'import' ? ['apply'] : []);
    }

    public function actionImport(): int
    {
        if (!$this->ready()) {
            return ExitCode::UNAVAILABLE;
        }
        $this->stdout(($this->apply ? 'Перенос' : 'Пробный прогон (ничего не меняется; для переноса добавьте --apply)') . "\n");
        $failed = $this->importProjects() + $this->importAttachments();
        $this->stdout($failed ? "Есть ошибки: $failed. Повторите после исправления — перенесённое не повторяется.\n" : "Готово.\n");
        return $failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    public function actionVerify(): int
    {
        if (!$this->ready()) {
            return ExitCode::UNAVAILABLE;
        }
        $bad = 0;
        $files = 0;
        if ($this->hasLegacyFiles()) {
            foreach ($this->legacyFiles(true) as $row) {
                $target = (string)($row['target'] ?: $row['path']);
                [$status, , $body] = ExecutorClient::fetch('/workspaces/' . (int)$row['site_id'] . '/files?path=' . rawurlencode($target), null, Servers::MAIN);
                $ok = $status === 200 && hash('sha256', (string)$body) === $row['revision'];
                $files++;
                if (!$ok) {
                    $bad++;
                    $this->stderr("Файл проекта {$row['site_id']}: $target — " . ($status === 200 ? 'содержимое не совпадает' : "исполнитель ответил $status") . "\n");
                }
            }
        }
        $attachments = 0;
        if ($this->hasContent()) {
            foreach ((new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->innerJoin(['c' => ChatApi::CHAT], 'c.id = m.chat_id')
                ->where(['not', ['a.content' => null]])->andWhere(['not', ['a.store_key' => null]])
                ->select(['a.id', 'a.store_key', 'a.sha256', 'c.ai_project_id', 'own' => 'LOWER(SHA2(a.content, 256))'])->each(50) as $row) {
                $attachments++;
                try {
                    $stored = hash('sha256', Workspace::stored((int)$row['ai_project_id'], (string)$row['store_key']));
                } catch (\Throwable $e) {
                    $stored = '';
                }
                if ($stored !== $row['own'] || $row['sha256'] !== $row['own']) {
                    $bad++;
                    $this->stderr("Вложение №{$row['id']}: " . ($stored === '' ? 'не читается из хранилища исполнителя' : 'отпечаток не совпадает') . "\n");
                }
            }
        }
        $left = $this->hasContent() ? (int)(new Query())->from(ChatApi::ATTACHMENT)->where(['not', ['content' => null]])->andWhere(['store_key' => null])->count() : 0;
        $this->stdout("Проверено: файлов проектов $files, вложений $attachments; расхождений $bad; вложений без ключа хранилища $left.\n");
        return $bad || $left ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    // ---------- project files ----------

    private function importProjects(): int
    {
        if (!$this->hasLegacyFiles()) {
            $this->stdout("Файлов прежних проектов в базе нет (таблицы уже удалены).\n");
            return 0;
        }
        $failed = 0;
        $bySite = [];
        foreach ($this->legacyFiles(false) as $row) {
            $bySite[(int)$row['site_id']][] = $row;
        }
        if (!$bySite) {
            $this->stdout("Файлы прежних проектов: переносить нечего.\n");
        }
        foreach ($bySite as $site => $rows) {
            $exists = (new Query())->from('{{%cms_site}}')->where(['id' => $site])->exists();
            $bytes = array_sum(array_map(static fn($r) => (int)$r['size'], $rows));
            $this->stdout("Проект (сайт) $site: файлов " . count($rows) . ", $bytes байт" . ($exists ? '' : ' — сайта нет, файлы остаются только в копии базы') . "\n");
            foreach ($rows as $row) {
                $this->stdout('  ' . $row['path'] . ' (' . (int)$row['size'] . " байт)\n");
            }
            if (!$exists || !$this->apply) {
                continue;
            }
            $files = [];
            foreach ($rows as $row) {
                $content = is_resource($row['content']) ? stream_get_contents($row['content']) : (string)$row['content'];
                if (hash('sha256', $content) !== $row['revision']) {
                    $this->stderr("  {$row['path']}: содержимое в базе не совпадает с его отпечатком — пропущен\n");
                    $failed++;
                    continue;
                }
                $files[] = ['path' => Workspace::path($row['path']), 'base64' => base64_encode($content), 'row' => $row];
            }
            if (!$files) {
                continue;
            }
            $user = (int)($rows[0]['updated_by'] ?? 0) ?: null;
            [$status, $answer] = ExecutorClient::json('POST', '/workspaces/' . $site . '/import',
                ['files' => array_map(static fn($f) => ['path' => $f['path'], 'base64' => $f['base64']], $files), 'user' => $user, 'subject' => 'Перенос из базы CRM']);
            if ($status !== 200 || !is_array($answer)) {
                $this->stderr("  Исполнитель не принял файлы ($status): " . mb_substr((string)($answer['error'] ?? ''), 0, 300) . "\n");
                $failed++;
                continue;
            }
            $aside = [];
            foreach ((array)($answer['conflicts'] ?? []) as $c) {
                $aside[(string)($c['path'] ?? '')] = (string)($c['savedAs'] ?? '');
            }
            // The project's pointer follows the commit; the journal says what was moved where (the migration checks it).
            if (($answer['state'] ?? '') === 'imported') {
                Workspace::applyChanges($site, (array)($answer['changes'] ?? []), $user, null, null, $answer['main'] ?? null);
            }
            foreach ($files as $f) {
                $target = $aside[$f['path']] ?? $f['path'];
                [$check, , $body] = ExecutorClient::fetch('/workspaces/' . $site . '/files?path=' . rawurlencode($target), null, Servers::MAIN);
                if ($check !== 200 || hash('sha256', (string)$body) !== $f['row']['revision']) {
                    $this->stderr("  {$f['path']}: после переноса исполнитель отдаёт другое содержимое ($check)\n");
                    $failed++;
                    continue;
                }
                Yii::$app->db->createCommand()->insert('{{%cms_ai_project_file_log}}', ['site_id' => $site, 'path' => $f['row']['path'], 'action' => 'moved',
                    'revision' => $f['row']['revision'], 'target' => $target !== $f['path'] ? $target : null, 'user_id' => null, 'created_at' => time()])->execute();
            }
            $this->stdout('  Перенесено: новых ' . count((array)($answer['added'] ?? [])) . ', уже были такими же ' . count((array)($answer['same'] ?? []))
                . ', сохранены рядом (в проекте был другой файл) ' . count($aside) . ($aside ? ': ' . implode(', ', $aside) : '') . "\n");
        }
        return $failed;
    }

    /** Former project files with their contents; $moved — the moved ones with where they went, otherwise those not moved yet. */
    private function legacyFiles(bool $moved): \Generator
    {
        $log = (new Query())->from(['l' => '{{%cms_ai_project_file_log}}'])
            ->where('l.site_id = f.site_id AND l.path = f.path AND l.revision = f.revision')->andWhere(['l.action' => 'moved']);
        $query = (new Query())->from(['f' => '{{%cms_ai_project_file}}'])->where(['f.is_dir' => 0])->orderBy(['f.site_id' => SORT_ASC, 'f.path' => SORT_ASC]);
        if ($moved) {
            $query->innerJoin(['l' => '{{%cms_ai_project_file_log}}'], 'l.site_id = f.site_id AND l.path = f.path AND l.revision = f.revision AND l.action = :moved', [':moved' => 'moved'])
                ->select(['f.site_id', 'f.path', 'f.revision', 'l.target'])->distinct();
        } else {
            $query->innerJoin(['b' => '{{%cms_ai_project_blob}}'], 'b.revision = f.revision')->andWhere(['not exists', $log])
                ->select(['f.site_id', 'f.path', 'f.revision', 'f.size', 'f.updated_by', 'b.content']);
        }
        foreach ($query->each(50) as $row) {
            yield $row;
        }
    }

    // ---------- attachments ----------

    private function importAttachments(): int
    {
        if (!$this->hasContent()) {
            $this->stdout("Вложений с содержимым в базе нет (колонка уже удалена).\n");
            return 0;
        }
        $rows = (new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->innerJoin(['c' => ChatApi::CHAT], 'c.id = m.chat_id')
            ->where(['not', ['a.content' => null]])->andWhere(['a.store_key' => null])
            ->select(['a.id', 'a.name', 'a.size', 'a.mime', 'a.kind', 'm.role', 'c.ai_project_id']);
        $count = (int)(clone $rows)->count();
        $bytes = (int)(clone $rows)->sum('a.size');
        $this->stdout("Вложения с содержимым в базе без ключа хранилища: $count, $bytes байт\n");
        if (!$this->apply || !$count) {
            return 0;
        }
        $failed = 0;
        $done = 0;
        foreach ($rows->each(20) as $row) {
            $content = (new Query())->from(ChatApi::ATTACHMENT)->where(['id' => $row['id']])->select('content')->scalar();
            $content = is_resource($content) ? stream_get_contents($content) : (string)$content;
            try {
                $stored = Workspace::store((int)$row['ai_project_id'], $content);
            } catch (\Throwable $e) {
                $this->stderr("  Вложение №{$row['id']}: " . $e->getMessage() . "\n");
                $failed++;
                continue;
            }
            if ($stored['sha256'] !== hash('sha256', $content)) {
                $this->stderr("  Вложение №{$row['id']}: отпечаток в хранилище не совпадает — пропущено\n");
                $failed++;
                continue;
            }
            // Old screenshots of the browser check were saved as plain files: they get their kind back (no term: kept with the chat).
            $screenshot = $row['role'] === 'assistant' && preg_match('/^preview-[0-9]+-(phone|desktop)\.jpg$/D', (string)$row['name']);
            Yii::$app->db->createCommand()->update(ChatApi::ATTACHMENT, ['store_key' => $stored['key'], 'sha256' => $stored['sha256'],
                'mime' => $row['mime'] ?: Workspace::mime((string)$row['name'])] + ($screenshot ? ['kind' => 'screenshot'] : []), ['id' => $row['id'], 'store_key' => null])->execute();
            $done++;
        }
        $this->stdout("  Перенесено вложений: $done\n");
        return $failed;
    }

    // ---------- helpers ----------

    private function ready(): bool
    {
        if (!AiAccess::configured()) {
            $this->stderr("SkeekS AI не настроен на этом сайте (params cmsAi): переносить некуда.\n");
            return false;
        }
        // The former files are moved before the projects migration (m261222_200000): its number of a project is not known yet.
        if (Yii::$app->db->getTableSchema(ChatApi::CHAT, true)->getColumn('ai_project_id') === null) {
            $this->stderr("Перенос прежних файлов выполняется на версии 1.2.0 этого пакета, до обновления с проектами SkeekS AI: поставьте её, перенесите файлы и обновитесь снова.\n");
            return false;
        }
        [$status] = ExecutorClient::json('GET', '/health/live');
        if ($status !== 200) {
            $this->stderr("Исполнитель SkeekS AI недоступен ($status) — перенос не начат.\n");
            return false;
        }
        return true;
    }

    private function hasLegacyFiles(): bool
    {
        return Yii::$app->db->getTableSchema('{{%cms_ai_project_file}}', true) !== null && Yii::$app->db->getTableSchema('{{%cms_ai_project_blob}}', true) !== null;
    }

    private function hasContent(): bool
    {
        return Yii::$app->db->getTableSchema(ChatApi::ATTACHMENT, true)?->getColumn('content') !== null;
    }
}
