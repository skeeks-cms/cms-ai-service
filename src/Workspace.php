<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/**
 * Working folders of SkeekS AI on the CRM side (technical project crm/ai-workspaces.md, sections 2.4–2.5 and 4; step
 * З1в-5). The files of a project and of its chats live in real folders of the executor; this class
 *
 * - checks the rights of the employee for every file operation before it asks the executor;
 * - forwards the operation by project and chat (the service never knows a path of the machine);
 * - keeps the pointer of the project's files (cms_ai_workspace_file) and the draft state of chats;
 * - keeps attachments and screenshots in the executor's store (only their key, size and fingerprint in the database).
 *
 * Rights — the one place is Projects: a member of the project reads and changes its files, somebody else gets 404. A draft
 * and the chat's attachments belong to the chat's owner (another employee's chat is not found) and need him to be in the
 * chat's project now. A call that names no project means the former project of the site (Projects::siteProject). A chat
 * without a project has a draft and nothing to transfer it to.
 *
 * Life cycle (step З1в-7). Deleting the project's files and bringing them back from the trash is the right of its author
 * and of an administrator; the executor keeps a trashed project for its term (30 days) and removes it
 * by itself — the service never removes files for good. Chats whose drafts went with a trashed project stay as the
 * history of work, «without files» (workspace_state = removed): no new runs, the window says the files are gone.
 */
final class Workspace
{
    public const FILE = '{{%cms_ai_workspace_file}}';
    public const TABLE = '{{%cms_ai_workspace}}';
    public const TRASH = '{{%cms_ai_workspace_trash}}';
    public const BUSY = 'В проекте выполняются поручения. Дождитесь их окончания или остановите их, потом удалите файлы проекта.';
    /** An attachment of a message: 25 MB a file, 4 files a message (technical project, 3.4). */
    public const MAX_ATTACHMENT = 26214400;
    public const MAX_FILES = 4;
    /** Attachments of one answer: up to 4 screenshots, 4 files of the draft and the file proposed for the site. */
    public const MAX_ANSWER_FILES = 9;
    /** Pointer paths are kept up to this length (a longer path is listed by the executor, not kept here). */
    private const PATH_LENGTH = 700;
    private const INLINE = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    private const TYPES = ['pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv', 'json' => 'application/json', 'html' => 'text/html',
        'htm' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'md' => 'text/markdown', 'xml' => 'application/xml', 'svg' => 'image/svg+xml',
        'zip' => 'application/zip', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    // ---------- rights ----------

    /** The number of the project the employee named (or of the site's former one) with the right asked for. */
    private static function project(?int $id, string $need = Projects::VIEW): int
    {
        AiAccess::ensure();
        if ($id === null) {
            $project = Projects::siteProject();
            if (!$project) {
                throw new NotFoundHttpException('Проект не выбран.');
            }
            $id = (int)$project['id'];
        }
        return (int)Projects::require($id, $need)['id'];
    }

    /** The employee's own chat, a move of it finished, with the right on its project (a draft holds the project's files). */
    private static function chat(int $chatId, string $need = Projects::VIEW): array
    {
        $chat = ChatApi::find($chatId);
        Projects::ofChat($chat, $need);
        $chat = ChatMove::settle($chat);
        Projects::ofChat($chat, $need);
        if ($need === Projects::EDIT) {
            ChatMove::ensureSettled($chat);
        }
        return $chat;
    }

    /** The same for what only a chat of an ordinary project has: a transfer to the project and an update from it. */
    private static function projectChat(int $chatId): array
    {
        $chat = self::chat($chatId, Projects::EDIT);
        if (Projects::row((int)$chat['ai_project_id'])['kind'] !== Projects::PROJECT) {
            throw new ConflictHttpException('Этот чат не в проекте. Перенесите его в проект, чтобы сохранить туда файлы.');
        }
        return $chat;
    }

    private static function user(): int
    {
        return (int)Yii::$app->user->id;
    }

    /** A relative path of the project («site/index.html»), the same rules as the executor's; '' only with $root. */
    public static function path($value, bool $root = false): string
    {
        $path = is_string($value) ? rtrim(trim($value), '/') : null;
        if ($path === '' && $root) {
            return '';
        }
        if (!is_string($path) || $path === '' || strlen($path) > 1024
            || preg_match('~[\x00-\x1f\x7f\\\\<>:"|?*]|^/|^[A-Za-z]:|(^|/)\.{1,2}(/|$)|(^|/)\.git(/|$)|//|[. ](/|$)~i', $path)) {
            throw new BadRequestHttpException('Некорректный путь файла.');
        }
        return $path;
    }

    /** The content type of a file by its name; only raster images are shown inline. */
    public static function mime(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return self::INLINE[$ext] ?? self::TYPES[$ext] ?? 'application/octet-stream';
    }

    public static function inline(string $mime): bool
    {
        return in_array($mime, self::INLINE, true);
    }

    // ---------- executor answers ----------

    /** Turns an executor answer into the result or an HTTP error with the executor's text. */
    public static function answer(int $status, ?array $data, string $what = 'Файловая операция')
    {
        if ($status === 200) {
            return $data ?? [];
        }
        $text = is_array($data) && is_string($data['error'] ?? null) ? mb_substr($data['error'], 0, 300) : '';
        if ($status === 0 || ($status === 503 && ($data['reason'] ?? '') !== 'no-workspaces')) {
            throw new HttpException(503, 'Исполнитель SkeekS AI сейчас недоступен. ' . $what . ' не выполнена, повторите позже.');
        }
        if ($status === 503) {
            throw new HttpException(503, 'Рабочие папки не настроены на исполнителе SkeekS AI.');
        }
        switch ($status) {
            case 400: throw new BadRequestHttpException($text ?: 'Некорректный запрос.');
            case 403: throw new ForbiddenHttpException($text ?: 'Этот путь не открывается.');
            case 404: throw new NotFoundHttpException($text ?: 'Не найдено.');
            case 409: throw new ConflictHttpException($text ?: 'Файлы сейчас меняются, повторите.');
            // The chat's files went with a trashed project (step З1в-7).
            case 410: throw new HttpException(410, $text ?: 'Файлы этого чата удалены вместе с проектом.');
            case 413: throw new HttpException(413, $text ?: 'Файл слишком большой.');
            // A full quota: the executor says what is full and what to do (step З1в-6).
            case 507: throw new HttpException(507, $text ?: 'В проекте закончилось место.');
        }
        Yii::warning("Executor answered $status: $text", __METHOD__);
        throw new ServerErrorHttpException('Исполнитель SkeekS AI не выполнил операцию.');
    }

    private static function base(int $project, ?int $chat): string
    {
        return '/workspaces/' . $project . ($chat ? '/chats/' . $chat : '');
    }

    /** A draft that does not exist yet (no run of the chat reached the executor) — not an error for listings. */
    private static function noDraft(int $status, ?array $data): bool
    {
        return $status === 404 && str_contains((string)($data['error'] ?? ''), 'Черновика');
    }

    // ---------- the project and the drafts ----------

    /**
     * Files of the project (main) or of the chat's draft: [{path, name, size, sha, kind}]. The project's list also
     * reconciles the pointer; with the executor unreachable the pointer is given with `offline`. No project named and none
     * of the site's — an empty list with `project` null.
     */
    public static function listing(?int $chatId, ?int $projectId = null): array
    {
        if ($chatId) {
            $chat = self::chat($chatId);
            if (($chat['workspace_state'] ?? null) === 'removed') {
                return ['scope' => 'draft', 'draft' => false, 'files' => []] + self::chatState($chat);
            }
            if (!self::delivered((int)$chat['id'])) {
                return ['scope' => 'draft', 'draft' => false, 'files' => []];
            }
            [$status, $data] = ExecutorClient::json('GET', self::base((int)$chat['ai_project_id'], (int)$chat['id']) . '/index', null, [], 120, Servers::ofProject((int)$chat['ai_project_id']));
            if (self::noDraft($status, $data)) {
                return ['scope' => 'draft', 'draft' => false, 'files' => []];
            }
            $data = self::answer($status, $data, 'Чтение черновика');
            return ['scope' => 'draft', 'draft' => true, 'head' => $data['head'] ?? null, 'files' => self::files($data['files'] ?? [])]
                + self::chatState($chat);
        }
        AiAccess::ensure();
        if ($projectId === null && !Projects::siteProject()) {
            return ['scope' => 'project', 'project' => null, 'files' => [], 'canWrite' => false, 'canAdmin' => false, 'usage' => null];
        }
        $project = self::project($projectId);
        $info = Projects::info(Projects::row($project));
        $rights = ['project' => $project, 'canWrite' => $info['canEdit'], 'canAdmin' => $info['canManage']];
        if ($info['state'] === Projects::DELETED) {
            return ['scope' => 'project', 'files' => [], 'usage' => null] + $rights;
        }
        [$status, $data] = ExecutorClient::json('GET', self::base($project, null) . '/index', null, [], 120, Servers::ofProject($project));
        if ($status === 0 || ($status === 503 && ($data['reason'] ?? '') !== 'no-workspaces')) {
            return ['scope' => 'project', 'offline' => true, 'files' => self::pointer($project)] + $rights;
        }
        $data = self::answer($status, $data, 'Чтение проекта');
        self::reconcile($project, is_array($data['files'] ?? null) ? $data['files'] : [], $data['main'] ?? null);
        return ['scope' => 'project', 'main' => $data['main'] ?? null, 'files' => self::pointer($project), 'usage' => self::usage($project),
            'space' => ClientStorage::state(Space::current())] + $rights;
    }

    /**
     * How much the project takes at the executor and its quota, for the window («занято / всего»): asked from the
     * executor (it measures with a short cache) and kept on cms_ai_workspace; the kept value when it does not answer.
     *
     * @return array{used:int,quota:int,percent:float,measuredAt:int,stale?:bool}|null
     */
    public static function usage(int $project): ?array
    {
        [$status, $data] = ExecutorClient::json('GET', self::base($project, null) . '/usage', null, [], 120, Servers::ofProject($project));
        if ($status === 200 && is_array($data) && isset($data['used'], $data['quota'])) {
            self::keepUsage($project, $data);
            return ['used' => (int)$data['used'], 'quota' => (int)$data['quota'], 'percent' => (float)($data['percent'] ?? 0), 'measuredAt' => (int)floor(($data['measuredAt'] ?? 0) / 1000)];
        }
        $row = (new Query())->from(self::TABLE)->where(['ai_project_id' => $project])->select(['used_bytes', 'quota_bytes', 'usage_at'])->one();
        if (!$row || $row['used_bytes'] === null || !$row['quota_bytes']) {
            return null;
        }
        return ['used' => (int)$row['used_bytes'], 'quota' => (int)$row['quota_bytes'], 'percent' => round((int)$row['used_bytes'] / (int)$row['quota_bytes'] * 100, 1),
            'measuredAt' => (int)$row['usage_at'], 'stale' => true];
    }

    /** The executor's usage answer on cms_ai_workspace: used, quota, when measured, when the last backup was made. */
    public static function keepUsage(int $project, array $data): void
    {
        $values = ['used_bytes' => max(0, (int)$data['used']), 'quota_bytes' => max(0, (int)$data['quota']), 'usage_at' => time(), 'updated_at' => time()];
        if (is_array($data['backup'] ?? null) && !empty($data['backup']['ok']) && (int)($data['backup']['at'] ?? 0) > 0) {
            $values['backup_at'] = (int)$data['backup']['at'];
        }
        Yii::$app->db->createCommand()->upsert(self::TABLE, self::key($project) + ['state' => 'active', 'created_at' => time()] + $values, $values)->execute();
    }

    /** A file of the project or of the draft: [name, content, sha, kind]; with $sink the bytes are written to that local file, `content` is empty. */
    public static function read(?int $chatId, string $path, ?int $projectId = null, ?string $sink = null): array
    {
        $path = self::path($path);
        return self::fetch($chatId ? (int)self::chat($chatId)['ai_project_id'] : self::project($projectId), $chatId, $path, $sink);
    }

    /** @internal read() without a look at the rights: the caller has checked them (ClientView). $path — from path(). */
    public static function fetch(int $project, ?int $chatId, string $path, ?string $sink = null): array
    {
        [$status, $headers, $body] = ExecutorClient::fetch(self::base($project, $chatId) . '/files?path=' . rawurlencode($path), $sink, Servers::ofProject($project));
        if ($status !== 200) {
            self::answer($status, is_string($body) ? json_decode($body, true) : null, 'Чтение файла');
        }
        if (str_starts_with((string)($headers['content-type'] ?? ''), 'application/json')) {
            throw new BadRequestHttpException('Это папка.');
        }
        return ['name' => basename($path), 'content' => (string)$body, 'sha' => $headers['x-skeeks-ai-sha'] ?? null, 'kind' => $headers['x-skeeks-ai-kind'] ?? 'other'];
    }

    /** @internal Files of a project or a draft as they lie at the executor, for ClientView: no rights asked, no record touched. */
    public static function peek(int $project, ?int $chatId): array
    {
        [$status, $data] = ExecutorClient::json('GET', self::base($project, $chatId) . '/index', null, [], 120, Servers::ofProject($project));
        return self::noDraft($status, $data) ? [] : self::files(self::answer($status, $data, 'Чтение файлов')['files'] ?? []);
    }

    /** A ZIP of the project (a folder of it) or of the draft, written to $file; returns the download name. */
    public static function archive(?int $chatId, string $path, string $file, ?int $projectId = null): string
    {
        $path = self::path($path, true);
        $project = $chatId ? (int)self::chat($chatId)['ai_project_id'] : self::project($projectId);
        [$status, , $body] = ExecutorClient::fetch(self::base($project, $chatId) . '/archive?path=' . rawurlencode($path), $file, Servers::ofProject($project));
        if ($status !== 200) {
            self::answer($status, is_string($body) ? json_decode($body, true) : null, 'Архив');
        }
        return ($path !== '' ? basename($path) : ($chatId ? 'chat-' . $chatId : 'project-' . $project)) . '.zip';
    }

    /**
     * An upload into the project (commit «Загружено: …» from the employee) or into the chat's draft. $expect — the git
     * id of the version the employee replaces, '' when the file must not exist yet, null without a check. $file — a local file to take the
     * bytes from instead of $bytes.
     */
    public static function upload(?int $chatId, string $path, string $bytes, ?string $expect, ?int $projectId = null, ?string $file = null): array
    {
        $path = self::path($path);
        if ($expect !== null && $expect !== '' && !preg_match('/^[0-9a-f]{40,64}$/D', $expect)) {
            throw new BadRequestHttpException('Некорректная версия файла.');
        }
        $project = $chatId ? (int)self::chat($chatId, Projects::EDIT)['ai_project_id'] : self::project($projectId, Projects::EDIT);
        $headers = ['X-Skeeks-AI-User' => (string)self::user()];
        if ($expect !== null) {
            $headers['X-Skeeks-AI-Expect'] = $expect === '' ? 'none' : $expect;
        }
        ClientStorage::name($project);
        $to = self::base($project, $chatId) . '/files?path=' . rawurlencode($path);
        [$status, $data] = $file !== null ? ExecutorClient::putFile($to, $file, $headers, Servers::ofProject($project)) : ExecutorClient::put($to, $bytes, $headers, Servers::ofProject($project));
        if ($status === 409 && array_key_exists('sha', (array)$data)) {
            throw new ConflictHttpException($data['sha'] === null ? 'Файл удалён, пока вы его редактировали.' : 'Файл изменился, пока вы его редактировали. Откройте его заново.');
        }
        $data = self::answer($status, $data, 'Загрузка');
        self::changed($project, $chatId, $data);
        return self::summary($data);
    }

    /** Deletes a file or a folder of the project (commit «Удалено: …») or of the draft. */
    public static function delete(?int $chatId, string $path, ?int $projectId = null): array
    {
        $path = self::path($path);
        $project = $chatId ? (int)self::chat($chatId, Projects::EDIT)['ai_project_id'] : self::project($projectId, Projects::EDIT);
        [$status, $data] = ExecutorClient::json('DELETE', self::base($project, $chatId) . '/files?path=' . rawurlencode($path), null,
            ['X-Skeeks-AI-User' => (string)self::user()], 120, Servers::ofProject($project));
        $data = self::answer($status, $data, 'Удаление');
        self::changed($project, $chatId, $data);
        return self::summary($data);
    }

    /** The draft against the project: changed files, what changed in the project meanwhile, divergence; with a path — its text diff. */
    public static function diff(int $chatId, ?string $path): array
    {
        $chat = self::chat($chatId);
        if (!self::delivered((int)$chat['id']) || ($chat['workspace_state'] ?? null) === 'removed') {
            return ['draft' => false, 'files' => [], 'diverged' => [], 'projectChanged' => []] + self::chatState($chat);
        }
        $query = $path !== null && $path !== '' ? '?path=' . rawurlencode(self::path($path)) : '';
        [$status, $data] = ExecutorClient::json('GET', self::base((int)$chat['ai_project_id'], (int)$chat['id']) . '/diff' . $query, null, [], 120, Servers::ofProject((int)$chat['ai_project_id']));
        if (self::noDraft($status, $data)) {
            return ['draft' => false, 'files' => [], 'diverged' => [], 'projectChanged' => []];
        }
        $data = self::answer($status, $data, 'Сравнение');
        $files = [];
        foreach ((array)($data['files'] ?? []) as $file) {
            if (is_array($file) && is_string($file['path'] ?? null) && !str_starts_with($file['path'], '.attachments/')) {
                $files[] = ['path' => $file['path'], 'op' => (string)($file['op'] ?? 'modify'), 'size' => (int)($file['size'] ?? 0),
                    'kind' => (string)($file['kind'] ?? 'other'), 'same' => !empty($file['same'])];
            }
        }
        return ['draft' => true, 'files' => $files, 'diverged' => array_values(array_filter((array)($data['diverged'] ?? []), 'is_string')),
            'projectChanged' => count((array)($data['projectChanged'] ?? [])), 'uncommitted' => !empty($data['uncommitted']),
            'patch' => isset($data['patch']) && is_string($data['patch']) ? mb_substr($data['patch'], 0, 200000) : null,
            'proposal' => self::publicProposal($chat)] + self::chatState($chat);
    }

    /**
     * «Перенести в проект»: the draft (or the chosen files of it) into the project. A divergence comes back with the files
     * and who changed them in the project; the employee repeats with a decision per file (mine / project).
     *
     * @param string[] $files
     * @param array<string,string> $resolutions
     */
    public static function transfer(int $chatId, array $files, array $resolutions): array
    {
        $chat = self::projectChat($chatId);
        self::idle($chat);
        $body = ['user' => self::user()];
        if ($files) {
            if (count($files) > 500) {
                throw new BadRequestHttpException('Не больше 500 файлов за один перенос.');
            }
            $body['files'] = array_values(array_unique(array_map([self::class, 'path'], $files)));
        }
        if ($resolutions) {
            $body['resolutions'] = self::resolutions($resolutions, ['mine', 'project']);
        }
        ClientStorage::name((int)$chat['ai_project_id']);
        [$status, $data] = ExecutorClient::json('POST', self::base((int)$chat['ai_project_id'], (int)$chat['id']) . '/transfer', $body, [], 120, Servers::ofProject((int)$chat['ai_project_id']));
        $data = self::answer($status, $data, 'Перенос в проект');
        $result = self::merged($chat, $data);
        if (($data['state'] ?? '') === 'transferred') {
            self::applyChanges((int)$chat['ai_project_id'], (array)($data['changes'] ?? []), self::user(), (int)$chat['id'], null, $data['main'] ?? null);
            self::clearProposal((int)$chat['id']);
        }
        return $result;
    }

    /** «Обновить из проекта»: the project into the draft, with a decision per diverged file (mine / project / agent). */
    public static function refresh(int $chatId, array $resolutions): array
    {
        $chat = self::projectChat($chatId);
        self::idle($chat);
        $body = ['user' => self::user()];
        if ($resolutions) {
            $body['resolutions'] = self::resolutions($resolutions, ['mine', 'project', 'agent']);
        }
        [$status, $data] = ExecutorClient::json('POST', self::base((int)$chat['ai_project_id'], (int)$chat['id']) . '/refresh', $body, [], 120, Servers::ofProject((int)$chat['ai_project_id']));
        return self::merged($chat, self::answer($status, $data, 'Обновление из проекта'));
    }

    /** The agent's proposal to transfer is declined: the button goes away, nothing changes in the files. */
    public static function dismissProposal(int $chatId): void
    {
        ChatApi::find($chatId);
        self::clearProposal($chatId);
    }

    /** «Сохранить в проект» of a chat attachment: a new file of the chat's project (an existing one is not replaced). */
    public static function saveAttachment(int $chatId, int $attachmentId, string $path): array
    {
        $file = ChatApi::file($chatId, $attachmentId);
        return self::upload(null, $path, $file['content'], '', (int)self::projectChat($chatId)['ai_project_id']);
    }

    // ---------- the store of attachments ----------

    /** Keeps bytes in the executor's store for the project: ['key' => …, 'sha256' => …, 'size' => …]. */
    public static function store(int $project, string $bytes): array
    {
        ClientStorage::name($project);
        return self::kept($project, strlen($bytes), ExecutorClient::put('/store/' . $project, $bytes, [], Servers::ofProject($project)));
    }

    /** The same of a local file. */
    public static function storeFile(int $project, string $file): array
    {
        ClientStorage::name($project);
        return self::kept($project, (int)filesize($file), ExecutorClient::putFile('/store/' . $project, $file, [], Servers::ofProject($project)));
    }

    private static function kept(int $project, int $size, array $answer): array
    {
        [$status, $data] = $answer;
        $data = self::answer($status, $data, 'Сохранение вложения');
        $key = (string)($data['key'] ?? '');
        if (!self::validKey($project, $key) || ($data['sha256'] ?? '') !== substr($key, strpos($key, '/') + 1) || (int)($data['size'] ?? -1) !== $size) {
            throw new ServerErrorHttpException('Исполнитель вернул некорректный ключ вложения.');
        }
        return ['key' => $key, 'sha256' => $data['sha256'], 'size' => $size];
    }

    /** The bytes of a stored attachment of the project ('' when they went to $sink); the caller checked the rights on the attachment. */
    public static function stored(int $project, string $key, ?string $sink = null): string
    {
        if (!self::validKey($project, $key)) {
            throw new NotFoundHttpException();
        }
        [$status, , $body] = ExecutorClient::fetch('/store/' . $key, $sink, Servers::ofProject($project));
        if ($status !== 200) {
            self::answer($status, is_string($body) ? json_decode($body, true) : null, 'Чтение вложения');
        }
        return (string)$body;
    }

    public static function validKey(int $project, string $key): bool
    {
        return (bool)preg_match('~^' . $project . '/[0-9a-f]{64}$~D', $key);
    }

    // ---------- reports of runs (RunBridge) ----------

    /** workspaceIndex of a run: the draft's state on the chat, a change of the project in the pointer. */
    public static function report(array $run, array $chat, array $index): void
    {
        if ($index['scope'] === 'draft') {
            Yii::$app->db->createCommand()->update(ChatApi::CHAT, [
                'workspace_base' => $index['base'], 'workspace_head' => $index['head'], 'workspace_changed' => $index['changed'],
                'workspace_state' => $index['state'],
            ], ['id' => $chat['id']])->execute();
            return;
        }
        self::applyChanges((int)$chat['ai_project_id'], $index['changes'], (int)$run['created_by'], (int)$chat['id'], (int)$run['id'], $index['main']);
    }

    // ---------- the pointer ----------

    /** Changes of the project from an executor answer (`changes` of an upload, a delete or a transfer). */
    public static function applyChanges(int $project, array $changes, ?int $user, ?int $chat, ?int $run, ?string $main): void
    {
        $db = Yii::$app->db;
        $outer = $db->getTransaction() === null ? $db->beginTransaction() : null;
        try {
            // The same row lock as the reconciliation: a list read before this change is not applied over it.
            self::lockRow($project);
            self::applyLocked($project, $changes, $user, $chat, $run, $main);
            $outer?->commit();
        } catch (\Throwable $e) {
            $outer?->rollBack();
            throw $e;
        }
    }

    private static function applyLocked(int $project, array $changes, ?int $user, ?int $chat, ?int $run, ?string $main): void
    {
        $db = Yii::$app->db;
        $now = time();
        foreach ($changes as $change) {
            $path = is_array($change) ? (string)($change['path'] ?? '') : '';
            if ($path === '' || mb_strlen($path) > self::PATH_LENGTH) {
                continue;
            }
            if (($change['op'] ?? '') === 'delete') {
                $db->createCommand()->delete(self::FILE, ['ai_project_id' => $project, 'path' => $path])->execute();
                continue;
            }
            $values = ['size' => max(0, (int)($change['size'] ?? 0)), 'kind' => self::kind($change['kind'] ?? null), 'sha' => self::sha($change['sha'] ?? null),
                'changed_by' => $user, 'chat_id' => $chat, 'run_id' => $run, 'updated_at' => $now];
            $db->createCommand()->upsert(self::FILE, self::key($project) + ['path' => $path] + $values, $values)->execute();
        }
        self::totals($project, $main, false);
    }

    /**
     * The full list of the project from the executor: the pointer becomes equal to it (who changed a file is kept while
     * its git id is the same). Returns what differed: ['added' => paths, 'changed' => paths, 'removed' => paths], or
     * null when $before (the project's row read before the list was asked) is no longer current: a run or a transfer
     * changed the project meanwhile and the list is older than the pointer.
     */
    public static function reconcile(int $project, array $files, ?string $main, ?array $before = null): ?array
    {
        $db = Yii::$app->db;
        $outer = $db->getTransaction() === null ? $db->beginTransaction() : null;
        try {
            $result = self::reconcileLocked($project, $files, $main, $before);
            $outer?->commit();
            return $result;
        } catch (\Throwable $e) {
            $outer?->rollBack();
            throw $e;
        }
    }

    /** The project's columns of a new row: its number (the key) and its site. */
    private static function key(int $project): array
    {
        return ['ai_project_id' => $project, 'site_id' => (int)(Projects::row($project)['site_id'] ?? 0)];
    }

    /** The project's row locked: applyChanges of a run or a transfer waits, a list older than them is not applied. */
    private static function lockRow(int $project): ?array
    {
        $db = Yii::$app->db;
        $db->createCommand()->upsert(self::TABLE, self::key($project) + ['state' => 'active', 'created_at' => time(), 'updated_at' => time()], false)->execute();
        return $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE ai_project_id = :s FOR UPDATE', [':s' => $project])->queryOne() ?: null;
    }

    private static function reconcileLocked(int $project, array $files, ?string $main, ?array $before): ?array
    {
        $db = Yii::$app->db;
        $row = self::lockRow($project);
        if ($before !== null && ($row['main'] ?? null) !== ($before['main'] ?? null)) {
            return null;
        }
        $known = (new Query())->from(self::FILE)->where(['ai_project_id' => $project])->select(['sha', 'path'])->indexBy('path')->column();
        $seen = [];
        $diff = ['added' => [], 'changed' => [], 'removed' => []];
        foreach ($files as $file) {
            $path = is_array($file) ? (string)($file['path'] ?? '') : '';
            if ($path === '' || mb_strlen($path) > self::PATH_LENGTH || ($file['type'] ?? 'file') !== 'file') {
                continue;
            }
            $seen[$path] = true;
            $sha = self::sha($file['sha'] ?? null);
            if (array_key_exists($path, $known) && $known[$path] === $sha) {
                continue;
            }
            $values = ['size' => max(0, (int)($file['size'] ?? 0)), 'kind' => self::kind($file['kind'] ?? null), 'sha' => $sha, 'updated_at' => time()]
                + (array_key_exists($path, $known) ? ['changed_by' => null, 'chat_id' => null, 'run_id' => null] : []);
            $diff[array_key_exists($path, $known) ? 'changed' : 'added'][] = $path;
            $db->createCommand()->upsert(self::FILE, self::key($project) + ['path' => $path] + $values, $values)->execute();
        }
        $gone = array_values(array_diff(array_keys($known), array_keys($seen)));
        foreach (array_chunk($gone, 200) as $chunk) {
            $db->createCommand()->delete(self::FILE, ['ai_project_id' => $project, 'path' => $chunk])->execute();
        }
        $diff['removed'] = $gone;
        self::totals($project, $main, true);
        return $diff;
    }

    /** The pointer of the project for the window: who changed each file and when. */
    public static function pointer(int $project): array
    {
        $rows = (new Query())->from(['f' => self::FILE])->leftJoin(['u' => '{{%cms_user}}'], 'u.id = f.changed_by')->where(['f.ai_project_id' => $project])
            ->select(['f.path', 'f.size', 'f.kind', 'f.sha', 'f.chat_id', 'f.updated_at', 'f.changed_by',
                'user' => "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.username)"])
            ->orderBy(['f.path' => SORT_ASC])->all();
        return array_map(static fn(array $r) => ['path' => $r['path'], 'name' => basename($r['path']), 'size' => (int)$r['size'], 'kind' => $r['kind'],
            'sha' => $r['sha'], 'updated_at' => (int)$r['updated_at'], 'user' => $r['user'] ?: null], $rows);
    }

    private static function totals(int $project, ?string $main, bool $indexed): void
    {
        $db = Yii::$app->db;
        $sum = (new Query())->from(self::FILE)->where(['ai_project_id' => $project])->select(['files' => 'COUNT(*)', 'size' => 'COALESCE(SUM(size), 0)'])->one();
        $values = ['files' => (int)$sum['files'], 'size_bytes' => (int)$sum['size'], 'updated_at' => time()]
            + (self::sha($main) !== null ? ['main' => self::sha($main)] : []) + ($indexed ? ['indexed_at' => time()] : []);
        $db->createCommand()->upsert(self::TABLE, self::key($project) + ['state' => 'active', 'created_at' => time()] + $values, $values)->execute();
    }

    // ---------- helpers ----------

    private static function files(array $files): array
    {
        $result = [];
        foreach ($files as $file) {
            if (is_array($file) && is_string($file['path'] ?? null) && ($file['type'] ?? 'file') === 'file' && !str_starts_with($file['path'], '.attachments/')) {
                $result[] = ['path' => $file['path'], 'name' => basename($file['path']), 'size' => (int)($file['size'] ?? 0),
                    'kind' => self::kind($file['kind'] ?? null), 'sha' => self::sha($file['sha'] ?? null)];
            }
        }
        return $result;
    }

    private static function kind($kind): string
    {
        return in_array($kind, ['text', 'image', 'other', 'link'], true) ? $kind : 'other';
    }

    private static function sha($sha): ?string
    {
        return is_string($sha) && preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D', $sha) ? $sha : null;
    }

    /** A run of the chat reached the executor at least once (only then a draft may exist). */
    public static function delivered(int $chatId): bool
    {
        return (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId])->andWhere(['>', 'deliveries', 0])->exists();
    }

    /** No transfer or refresh while the chat runs (the executor refuses too, this gives the clear text first). */
    private static function idle(array $chat): void
    {
        ChatApi::reconcile((int)$chat['id']);
        if ((new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat['id'], 'status' => ChatApi::ACTIVE])->exists()) {
            throw new ConflictHttpException('В этом чате выполняется поручение — дождитесь его окончания.');
        }
    }

    private static function resolutions(array $resolutions, array $allowed): array
    {
        $result = [];
        foreach ($resolutions as $path => $value) {
            if (!in_array($value, $allowed, true) || count($result) >= 500) {
                throw new BadRequestHttpException('Неизвестное решение по файлу.');
            }
            $result[self::path((string)$path)] = $value;
        }
        return $result;
    }

    /** An upload or a delete changed the project's pointer (or a draft, then only the chat's state is stale). */
    private static function changed(int $project, ?int $chatId, array $data): void
    {
        if (!$chatId && ($data['scope'] ?? '') === 'project') {
            self::applyChanges($project, (array)($data['changes'] ?? []), self::user(), null, null, $data['main'] ?? null);
        }
    }

    private static function summary(array $data): array
    {
        $changes = [];
        foreach ((array)($data['changes'] ?? []) as $c) {
            if (is_array($c) && is_string($c['path'] ?? null)) {
                $changes[] = ['path' => $c['path'], 'op' => (string)($c['op'] ?? ''), 'size' => (int)($c['size'] ?? 0)];
            }
        }
        return ['changes' => $changes];
    }

    /** Transfer and refresh answers for the window: who changed diverged files in the project, the draft's state stored on the chat. */
    private static function merged(array $chat, array $data): array
    {
        if (is_array($data['draft'] ?? null)) {
            $d = $data['draft'];
            Yii::$app->db->createCommand()->update(ChatApi::CHAT, [
                'workspace_base' => self::sha($d['base'] ?? null), 'workspace_head' => self::sha($d['head'] ?? null),
                'workspace_changed' => max(0, (int)($d['changed'] ?? 0)), 'workspace_state' => ($d['state'] ?? '') === 'diverged' ? 'diverged' : 'active',
            ], ['id' => $chat['id']])->execute();
        }
        $result = ['state' => (string)($data['state'] ?? ''), 'changes' => self::summary($data)['changes'], 'partial' => !empty($data['partial'])];
        if (($data['state'] ?? '') === 'diverged') {
            $result['files'] = self::divergedFiles((array)($data['files'] ?? []));
            $result['unresolved'] = array_values(array_filter((array)($data['unresolved'] ?? []), 'is_string'));
        }
        return $result + self::chatState(ChatApi::find((int)$chat['id']));
    }

    /** «Изменён в проекте: Светлана, 14:20, в другом чате» — names instead of ids; another employee's chat stays unnamed. */
    private static function divergedFiles(array $files): array
    {
        $result = [];
        $owner = self::user();
        foreach ($files as $file) {
            if (!is_array($file) || !is_string($file['path'] ?? null)) {
                continue;
            }
            $p = is_array($file['project'] ?? null) ? $file['project'] : [];
            $user = !empty($p['user']) ? (new Query())->from('{{%cms_user}}')->where(['id' => (int)$p['user']])
                ->select(["COALESCE(NULLIF(TRIM(CONCAT_WS(' ', first_name, last_name)), ''), username)"])->scalar() : null;
            $chat = !empty($p['chat']) ? (new Query())->from(ChatApi::CHAT)->where(['id' => (int)$p['chat'], 'owner_id' => $owner])->select('title')->scalar() : null;
            $result[] = ['path' => $file['path'], 'user' => $user ?: null, 'at' => !empty($p['at']) ? (int)$p['at'] : null,
                'chat' => $chat ?: null, 'otherChat' => !empty($p['chat']) && !$chat];
        }
        return $result;
    }

    /** The draft's state on the chat from an executor's answer (a move); none — the chat has no draft there. */
    public static function draftFields(?array $d): array
    {
        return ['workspace_base' => self::sha($d['base'] ?? null), 'workspace_head' => self::sha($d['head'] ?? null),
            'workspace_changed' => $d === null ? null : max(0, (int)($d['changed'] ?? 0)),
            'workspace_state' => $d === null ? null : (($d['state'] ?? '') === 'diverged' ? 'diverged' : 'active')];
    }

    /** The draft's state for the chat window and what the employee may do; $project — the chat's (or a new chat's) one. */
    public static function chatState(array $chat, ?array $project = null): array
    {
        $project ??= !empty($chat['id']) ? Projects::row((int)$chat['ai_project_id']) : null;
        $info = $project && $project['kind'] === Projects::PROJECT ? Projects::info($project) : null;
        $canRead = !empty($chat['id']) ? Projects::chatRefusal($chat) === null : $info !== null;
        $removed = ($chat['workspace_state'] ?? null) === 'removed' && !empty($chat['id']) ? self::removedInfo($chat) : null;
        return ['workspace' => ['changed' => $chat['workspace_changed'] === null ? null : (int)$chat['workspace_changed'],
            'state' => $chat['workspace_state'] ?? null, 'canTransfer' => $info !== null && $info['canEdit'], 'canRead' => $canRead, 'canAdmin' => $info !== null && $info['canManage']]
            + ($removed ? ['removed' => $removed] : [])];
    }

    // ---------- life cycle: deleted chats, the project trash (step З1в-7) ----------

    /** A run of any chat of the project is queued or going. */
    public static function activeRuns(int $project): bool
    {
        return (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
            ->where(['c.ai_project_id' => $project, 'r.status' => ChatApi::ACTIVE])->exists();
    }

    /** Runs whose job is over are settled first, then nothing of the project may be going. */
    public static function ensureIdle(int $project): void
    {
        foreach ((new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
            ->where(['c.ai_project_id' => $project, 'r.status' => ChatApi::ACTIVE])->select('c.id')->distinct()->column() as $chatId) {
            ChatApi::reconcile((int)$chatId);
        }
        if (self::activeRuns($project)) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    /**
     * «Удалить файлы проекта»: the files go to the executor's trash for their term, the project itself stays (Projects::delete
     * removes the project). $confirm — the project's name typed. Refused while a run of the project's chats is going.
     */
    public static function trashProject(string $confirm, ?int $projectId = null): array
    {
        $project = self::project($projectId, Projects::MANAGE);
        $row = Projects::require($project, Projects::EDIT);
        Projects::confirmed($row, $confirm);
        self::ensureIdle($project);
        $result = self::moveToTrash($project, 'deleted', self::user());
        if ($result['state'] !== 'trashed') {
            throw new ConflictHttpException('У проекта пока нет файлов — удалять нечего.');
        }
        return $result;
    }

    /**
     * The executor moves the project to its trash; the records follow: the trash entry, its chats «without files», the
     * pointer emptied. Used by the window (reason «deleted») and the daily reconciliation (the site deleted or disabled).
     */
    public static function moveToTrash(int $project, string $reason, ?int $user): array
    {
        [$status, $data] = ExecutorClient::json('POST', self::base($project, null) . '/trash', ['reason' => $reason, 'user' => $user], [], 120, Servers::ofProject($project));
        $data = self::answer($status, $data, 'Удаление файлов проекта');
        $trash = is_array($data['trash'] ?? null) ? $data['trash'] : null;
        if (($data['state'] ?? '') !== 'trashed' || !$trash || !preg_match('/^' . $project . '-[0-9]{13}$/D', (string)($trash['id'] ?? ''))) {
            self::markState($project, $reason);
            return ['state' => 'nothing'];
        }
        $known = array_map('intval', (new Query())->from(ChatApi::CHAT)->where(['ai_project_id' => $project, 'id' => array_map('intval', (array)($trash['chats'] ?? []))])->select('id')->column());
        $db = Yii::$app->db;
        $outer = $db->getTransaction() === null ? $db->beginTransaction() : null;
        try {
            self::lockRow($project);
            $db->createCommand()->insert(self::TRASH, self::key($project) + ['trash_id' => (string)$trash['id'], 'reason' => $reason, 'state' => 'trashed',
                'chats' => json_encode($known), 'bytes' => max(0, (int)($trash['bytes'] ?? 0)), 'trashed_by' => $user,
                'trashed_at' => (int)floor(((int)$trash['trashedAt']) / 1000), 'purge_at' => (int)floor(((int)$trash['purgeAt']) / 1000), 'updated_at' => time()])->execute();
            $id = (int)$db->lastInsertID;
            if ($known) {
                $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'removed', 'workspace_changed' => null, 'transfer_proposal' => null], ['id' => $known])->execute();
            }
            $db->createCommand()->delete(self::FILE, ['ai_project_id' => $project])->execute();
            $db->createCommand()->update(self::TABLE, ['main' => null, 'files' => 0, 'size_bytes' => 0, 'used_bytes' => null, 'indexed_at' => null, 'updated_at' => time()],
                ['ai_project_id' => $project])->execute();
            self::markState($project, $reason);
            $outer?->commit();
        } catch (\Throwable $e) {
            $outer?->rollBack();
            throw $e;
        }
        return ['state' => 'trashed', 'trash' => self::publicTrash((new Query())->from(self::TRASH)->where(['id' => $id])->one())];
    }

    /** The project's row: «active», or why its files are in the trash without an administrator (site_deleted / site_disabled). */
    public static function markState(int $project, string $reason): void
    {
        $state = in_array($reason, ['site_deleted', 'site_disabled'], true) ? $reason : 'active';
        Yii::$app->db->createCommand()->upsert(self::TABLE, self::key($project) + ['state' => $state, 'state_at' => time(), 'created_at' => time(), 'updated_at' => time()],
            ['state' => $state, 'state_at' => time(), 'updated_at' => time()])->execute();
    }

    /** The trash of the project's files for the window (its author, an administrator): what can be brought back and until when. */
    public static function trashList(?int $projectId = null): array
    {
        $project = self::project($projectId, Projects::MANAGE);
        self::syncTrash($project);
        $rows = (new Query())->from(['t' => self::TRASH])->leftJoin(['u' => '{{%cms_user}}'], 'u.id = t.trashed_by')
            ->where(['t.ai_project_id' => $project, 't.state' => 'trashed'])->orderBy(['t.trashed_at' => SORT_DESC])
            ->select(['t.*', 'user' => "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.username)"])->all();
        return ['items' => array_map([self::class, 'publicTrash'], $rows), 'name' => (string)Projects::row($project)['name']];
    }

    /**
     * The executor's trash list against the records: an entry the executor no longer has was removed by its term
     * (purged). Returns false when the executor did not answer (nothing is changed then). Every server is asked for its own: what one does not have
     * may well be in the trash of another.
     */
    public static function syncTrash(?int $project = null): bool
    {
        $answered = true;
        foreach ($project ? [Servers::ofProject($project)] : array_keys(Servers::all()) as $server) {
            $answered = self::syncTrashOf($server, $project) && $answered;
        }
        return $answered;
    }

    private static function syncTrashOf(string $server, ?int $project): bool
    {
        [$status, $data] = ExecutorClient::json('GET', '/trash' . ($project ? '?project=' . $project : ''), null, [], 120, $server);
        if ($status !== 200 || !is_array($data['items'] ?? null)) {
            return false;
        }
        $live = [];
        foreach ($data['items'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $live[$item['id']] = $item;
            }
        }
        $rows = (new Query())->from(self::TRASH)->where(['state' => 'trashed'])->andFilterWhere(['ai_project_id' => $project])->all();
        foreach ($rows as $row) {
            if (!$project && Servers::ofProject((int)$row['ai_project_id']) !== $server) {
                continue;
            }
            if (!isset($live[$row['trash_id']])) {
                Yii::$app->db->createCommand()->update(self::TRASH, ['state' => 'purged', 'updated_at' => time()], ['id' => $row['id'], 'state' => 'trashed'])->execute();
            } elseif ((int)($live[$row['trash_id']]['bytes'] ?? 0) !== (int)$row['bytes']) {
                Yii::$app->db->createCommand()->update(self::TRASH, ['bytes' => (int)$live[$row['trash_id']]['bytes']], ['id' => $row['id']])->execute();
            }
        }
        return true;
    }

    /**
     * «Вернуть» from the trash (the author or an administrator); the executor refuses while the project has new files. An
     * entry of a deleted project brings the project itself back.
     */
    public static function restoreProject(int $id): array
    {
        AiAccess::ensure();
        $row = (new Query())->from(self::TRASH)->where(['id' => $id, 'state' => 'trashed'])->one();
        $project = $row ? Projects::row((int)$row['ai_project_id']) : null;
        if (!$project) {
            throw new NotFoundHttpException('В корзине нет такой записи.');
        }
        // Somebody else's entry is the same as none (404).
        Projects::require((int)$project['id'], Projects::MANAGE);
        if ($row['reason'] === Projects::TRASH_REASON) {
            Projects::restore((int)$project['id']);
            return ['state' => 'restored', 'chats' => count((array)json_decode((string)$row['chats'], true))];
        }
        return self::restoreEntry($row, self::user());
    }

    /** Brings a trash entry back: the executor's folders, then the records (chats with files again, the pointer rebuilt). */
    public static function restoreEntry(array $row, ?int $user): array
    {
        $project = (int)$row['ai_project_id'];
        ClientStorage::name($project);
        [$status, $data] = ExecutorClient::json('POST', '/trash/' . $row['trash_id'] . '/restore', null, [], 120, Servers::ofProject($project));
        if ($status === 404) {
            Yii::$app->db->createCommand()->update(self::TRASH, ['state' => 'purged', 'updated_at' => time()], ['id' => $row['id']])->execute();
            throw new NotFoundHttpException('Срок хранения в корзине истёк — файлы удалены окончательно.');
        }
        self::answer($status, $data, 'Возврат из корзины');
        $chats = array_map('intval', (array)json_decode((string)$row['chats'], true));
        $db = Yii::$app->db;
        $outer = $db->getTransaction() === null ? $db->beginTransaction() : null;
        try {
            self::lockRow($project);
            $db->createCommand()->update(self::TRASH, ['state' => 'restored', 'restored_by' => $user, 'updated_at' => time()], ['id' => $row['id']])->execute();
            if ($chats) {
                $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'active'], ['id' => $chats, 'ai_project_id' => $project, 'workspace_state' => 'removed'])->execute();
            }
            // The pointer is rebuilt from the executor's list at the next listing or reconciliation.
            $db->createCommand()->update(self::TABLE, ['main' => null, 'indexed_at' => null, 'updated_at' => time()], ['ai_project_id' => $project])->execute();
            self::markState($project, 'active');
            $outer?->commit();
        } catch (\Throwable $e) {
            $outer?->rollBack();
            throw $e;
        }
        return ['state' => 'restored', 'chats' => count($chats)];
    }

    /** The chat is deleted in the CRM: its draft and archive leave the executor (kept there a few days, then removed). */
    public static function forgetChat(int $project, int $chatId, array $objects = []): bool
    {
        [$status, $data] = ExecutorClient::json('DELETE', self::base($project, $chatId), $objects ? ['objects' => $objects] : null, [], 120, Servers::ofProject($project));
        if ($status !== 200) {
            Yii::warning("Draft of the deleted chat $chatId was not removed at the executor ($status): " . mb_substr((string)($data['error'] ?? ''), 0, 200), __METHOD__);
        }
        return $status === 200;
    }

    /** Why a chat has no files: the trash entry its draft went with, and until when it can come back. */
    public static function removedInfo(array $chat): array
    {
        $rows = (new Query())->from(self::TRASH)->where(['ai_project_id' => $chat['ai_project_id']])->orderBy(['id' => SORT_DESC])->all();
        foreach ($rows as $row) {
            if (in_array((int)$chat['id'], array_map('intval', (array)json_decode((string)$row['chats'], true)), true)) {
                return ['at' => (int)$row['trashed_at'], 'until' => $row['state'] === 'trashed' ? (int)$row['purge_at'] : null, 'reason' => $row['reason']];
            }
        }
        return ['at' => null, 'until' => null, 'reason' => 'deleted'];
    }

    /** The text for a chat «without files» (new runs refused). */
    public static function removedText(array $chat): string
    {
        $info = self::removedInfo($chat);
        return 'Файлы этого чата удалены вместе с файлами проекта' . ($info['at'] ? ' ' . date('d.m.Y', $info['at']) : '') . '. Переписка сохранена как история работ, '
            . 'новые поручения в этом чате не выполняются — начните новый чат.'
            . ($info['until'] ? ' Автор проекта или администратор может вернуть файлы из корзины до ' . date('d.m.Y', $info['until']) . '.' : '');
    }

    private static function publicTrash(array $row): array
    {
        return ['id' => (int)$row['id'], 'reason' => (string)$row['reason'], 'at' => (int)$row['trashed_at'], 'until' => (int)$row['purge_at'],
            'chats' => count((array)json_decode((string)$row['chats'], true)), 'bytes' => (int)$row['bytes'], 'user' => $row['user'] ?? null];
    }

    /** The agent's proposal for the window: files and the note, without internal fields. */
    public static function publicProposal(array $chat): ?array
    {
        $proposal = json_decode((string)($chat['transfer_proposal'] ?? ''), true);
        return is_array($proposal) ? ['id' => (string)($proposal['id'] ?? ''), 'files' => array_values((array)($proposal['files'] ?? [])),
            'note' => (string)($proposal['note'] ?? ''), 'messageId' => (int)($proposal['messageId'] ?? 0)] : null;
    }

    private static function clearProposal(int $chatId): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['transfer_proposal' => null], ['id' => $chatId])->execute();
    }
}
