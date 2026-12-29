<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service\controllers;

use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatList;
use skeeks\cms\ai\service\ClientLeft;
use skeeks\cms\ai\service\ClientRequests;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\ClientTerms;
use skeeks\cms\ai\service\ClientText;
use skeeks\cms\ai\service\DoorClosedException;
use skeeks\cms\ai\service\Extension;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\MemoryProposal;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Reverts;
use skeeks\cms\ai\service\TermsRequiredException;
use skeeks\cms\ai\service\Workspace;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UploadedFile;

/**
 * The interface `skeeks-ai`: the chat of a client over HTTP for the site skeeks-ai.ru (platform-plan crm/ai-client.md, sections 2 and 6;
 * step К1-2). Every operation, field and refusal — docs/client-api.md.
 *
 *   GET|POST /ai-client/<operation>?profile=<key>   Authorization: Bearer <the person's key for this resource> (ClientSite)
 *
 * OPERATIONS and the operations of extensions (Extension::operations) are the whole list: what is not named a client cannot call, however many operations the service gets. The profile
 * comes with every request and is checked by Clients::open(); from there on the service works in that profile and checks every number
 * itself. There is no browser session and no cookie: a page of another site cannot make a request of the person.
 */
final class ClientApiController extends Controller
{
    /** operation => [method, needs a profile] */
    private const OPERATIONS = [
        'profiles' => ['GET', false], 'logout' => ['POST', false],
        // The only one for a person the door is closed to: it makes a deal and reads nothing (ClientRequests).
        'request' => ['POST', false],
        // «Условия и согласие»: before anything is sent (ClientTerms).
        'terms' => ['POST', false],
        // Chats.
        'sidebar' => ['GET', true], 'search' => ['GET', true], 'new' => ['GET', true], 'chat' => ['GET', true], 'events' => ['GET', true], 'usage' => ['GET', true], 'attachment' => ['GET', true],
        'message' => ['POST', true], 'steer' => ['POST', true], 'cancel' => ['POST', true], 'confirm' => ['POST', true], 'reject' => ['POST', true], 'approval' => ['POST', true],
        'memory-save' => ['POST', true], 'memory-dismiss' => ['POST', true],
        'revert-plan' => ['GET', true], 'revert' => ['POST', true], 'rename' => ['POST', true], 'pin' => ['POST', true], 'move' => ['POST', true], 'delete' => ['POST', true],
        // Chats of people who have left, for the one who answers for the service (ClientLeft).
        'left' => ['GET', true], 'left-delete' => ['POST', true],
        // Files of a draft or a project.
        'files' => ['GET', true], 'file' => ['GET', true], 'archive' => ['GET', true], 'diff' => ['GET', true], 'file-upload' => ['POST', true], 'file-delete' => ['POST', true],
        'file-transfer' => ['POST', true], 'file-refresh' => ['POST', true], 'file-dismiss' => ['POST', true], 'file-save' => ['POST', true], 'trash' => ['GET', true], 'trash-files' => ['POST', true], 'trash-restore' => ['POST', true],
        // Projects.
        'projects' => ['GET', true], 'project' => ['GET', true], 'project-chats' => ['GET', true], 'project-people' => ['GET', true], 'project-settings' => ['GET', true], 'project-sites' => ['GET', true],
        'project-create' => ['POST', true], 'project-update' => ['POST', true], 'project-archive' => ['POST', true], 'project-unarchive' => ['POST', true], 'project-delete' => ['POST', true],
        'project-restore' => ['POST', true], 'project-member-add' => ['POST', true], 'project-member-remove' => ['POST', true], 'project-site' => ['POST', true], 'project-settings-save' => ['POST', true],
    ];
    /** A JSON body; files come apart from it. */
    private const BODY = 262144;
    /** A file uploaded into a project or a draft, as in the window of an employee. */
    private const UPLOAD = 52428800;

    public $enableCsrfValidation = false;
    public $layout = false;
    private ?CmsOauthAccessToken $token = null;

    public function actionIndex(string $op = '')
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store')->set('X-Content-Type-Options', 'nosniff');
        try {
            if (!Clients::enabled()) {
                throw new NotFoundHttpException('SkeekS AI здесь не включён.');
            }
            // The key is the only way to be somebody here: a cookie of the CRM in the same browser means nothing.
            Yii::$app->user->enableSession = false;
            Yii::$app->user->enableAutoLogin = false;
            // The site's own components have looked for a session before us; nothing of it goes back.
            $response->cookies->removeAll();
            $added = Extension::merged('operations')[$op] ?? null;
            if ($added !== null && $added[1] === Extension::SITE) {
                return $this->ofSite($added[2]);
            }
            $this->token = ClientSite::token(Yii::$app->request->headers->get('Authorization'));
            Yii::$app->user->setIdentity($this->token->cmsUser);
            $this->token->touchLastUsed();
            [$method, $profile] = self::OPERATIONS[$op] ?? ($added !== null ? [$added[0], $added[1] === Extension::PROFILE] : throw new NotFoundHttpException('Нет такой операции.'));
            if (!ClientSite::allows($this->token, $op)) {
                throw new NotFoundHttpException('Нет такой операции.');
            }
            if (Yii::$app->request->method !== $method) {
                throw new MethodNotAllowedHttpException('Метод не подходит для этой операции.');
            }
            if ($profile) {
                $key = Yii::$app->request->get('profile');
                if (!is_string($key) || $key === '') {
                    throw new BadRequestHttpException('Не указан профиль.');
                }
                Clients::open($key);
            }
            // Only the chat's own site: an application of an extension asks for its own consent.
            if ($method !== 'GET' && !in_array($op, ClientTerms::FREE, true) && $this->token->client->client_id === ClientSite::CLIENT_ID) {
                ClientTerms::ensure((int)Yii::$app->user->id);
            }
            if (!isset(self::OPERATIONS[$op])) {
                return $added[2]($method === 'GET' ? Yii::$app->request->get() : $this->body());
            }
            return $method === 'GET' ? $this->read($op) : $this->change($op);
        } catch (HttpException $e) {
            if ($e->statusCode === 401) {
                $response->headers->set('WWW-Authenticate', 'Bearer');
            }
            return $this->refusal($e->statusCode, $e instanceof DoorClosedException ? 'door_closed' : ($e instanceof TermsRequiredException ? 'terms_required' : null), $e->getMessage());
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
            return $this->refusal(500, null, '');
        }
    }

    /** An operation of a site of an extension: there is no person, the extension knows the site by its secret before it asks for the body. */
    private function ofSite(callable $operation): array
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Метод не подходит для этой операции.');
        }
        return $operation(Yii::$app->request->headers->get('Authorization'), fn(): array => $this->body(), function (): ?array {
            // A file comes beside the same JSON, as with a message of a client.
            $file = UploadedFile::getInstanceByName('file');
            if (!$file) {
                return null;
            }
            if ($file->error !== UPLOAD_ERR_OK) {
                throw new HttpException(in_array($file->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 503, 'Файл не загрузился. Повторите или приложите файл поменьше.');
            }
            $data = $this->fields();
            // The words of the request and the name of the file must not get into a journal with its variables.
            $_POST = $_FILES = [];
            return [$data, $file];
        });
    }

    /** {error, code}: words for the person and a code for the site; technical words never leave (ClientText). */
    private function refusal(int $status, ?string $code, string $text): array
    {
        Yii::$app->response->statusCode = $status;
        $codes = [400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 405 => 'method', 409 => 'conflict', 410 => 'gone', 413 => 'too_large', 429 => 'limit', 503 => 'unavailable', 507 => 'no_space'];
        return ['error' => $text === '' ? ClientText::REFUSED : ClientText::plain($text, ClientText::REFUSED), 'code' => $code ?? $codes[$status] ?? 'failed'];
    }

    private function read(string $op)
    {
        $request = Yii::$app->request;
        $text = static fn(string $name): string => is_string($value = $request->get($name)) ? $value : '';
        $number = static fn(string $name): int => is_string($value = $request->get($name)) && ctype_digit($value) && strlen($value) < 10 ? (int)$value : 0;
        $optional = static fn(string $name): ?int => $request->get($name) === null || $request->get($name) === '' ? null : $number($name);
        switch ($op) {
            case 'profiles':
                $user = Yii::$app->user->identity;
                $profiles = Clients::profiles();
                return ['person' => ['id' => (int)$user->id, 'name' => trim((string)$user->displayName)], 'profiles' => $profiles, 'terms' => ClientTerms::needed((int)$user->id),
                    // The personal profile waits for nothing but a telephone: the site leads to /ai-phone.
                    'needsPhone' => (bool)array_filter($profiles, static fn(array $p): bool => $p['key'] === Clients::PERSONAL_KEY && !$p['active']) && !Gifts::phoneConfirmed((int)$user->id)];
            case 'sidebar':
                return ChatList::sidebar($optional('recent') ?? ChatList::RECENT);
            case 'search':
                return ChatList::search($text('q'));
            case 'new':
                return ChatApi::blank($optional('project'));
            case 'chat':
                return ChatApi::chat($number('chat')) + ['poll' => $this->pace($number('chat'))];
            case 'events':
                return ChatApi::events($number('chat'), $number('after')) + ['poll' => $this->pace($number('chat'))];
            case 'usage':
                return ChatApi::usage($optional('chat'));
            case 'left':
                return ['people' => ClientLeft::people()];
            case 'attachment':
                return $this->give(static fn(string $sink): array => ChatApi::file($number('chat'), $number('id'), $sink));
            case 'revert-plan':
                return Reverts::plan($number('chat'), $number('message'));
            case 'files':
                return Workspace::listing($optional('chat'), $optional('project'));
            case 'file':
                return $this->give(static function (string $sink) use ($optional, $text): array {
                    $file = Workspace::read($optional('chat'), $text('path'), $optional('project'), $sink);
                    $mime = Workspace::mime($file['name']);
                    return $file + ['mime' => $mime, 'inline' => Workspace::inline($mime)];
                });
            case 'archive':
                return $this->give(static fn(string $sink): array => ['name' => Workspace::archive($optional('chat'), $text('path'), $sink, $optional('project')), 'mime' => 'application/zip', 'inline' => false]);
            case 'diff':
                return Workspace::diff($number('chat'), $text('path') === '' ? null : $text('path'));
            case 'trash':
                return Workspace::trashList($number('project'));
            case 'projects':
                return ['projects' => Projects::list($text('state') === '' ? Projects::ACTIVE : $text('state'))];
            case 'project':
                return ['project' => self::project(Projects::get($number('project')))] + ChatList::ofProject($number('project'));
            case 'project-chats':
                return ChatList::ofProject($number('project'), $number('offset'));
            case 'project-people':
                return ['people' => Projects::candidates($number('project'), $text('q'))];
            case 'project-settings':
                return self::settings(Projects::settings($number('project')));
            case 'project-sites':
                return ['sites' => ProjectTargets::search($text('q'))];
        }
        throw new NotFoundHttpException('Нет такой операции.');
    }

    private function change(string $op): array
    {
        if ($op === 'file-upload') {
            return $this->upload();
        }
        $data = $op === 'message' && UploadedFile::getInstancesByName('files') ? $this->fields() : $this->body();
        $number = static fn(string $name): int => is_int($data[$name] ?? null) ? $data[$name] : 0;
        $optional = static fn(string $name): ?int => ($data[$name] ?? null) === null ? null : $number($name);
        $text = static fn(string $name): string => is_string($data[$name] ?? null) ? $data[$name] : '';
        $map = static fn(string $name): array => is_array($data[$name] ?? null) ? $data[$name] : [];
        $done = ['ok' => true];
        switch ($op) {
            case 'logout':
                ClientSite::logout($this->token);
                return $done;
            case 'request':
                $profile = Yii::$app->request->get('profile');
                ClientRequests::create($data, is_string($profile) ? $profile : null);
                return ['accepted' => true];
            case 'terms':
                // Nobody agrees to a service that is closed to him.
                if (!Clients::admits((int)Yii::$app->user->id)) {
                    throw new DoorClosedException('Доступ к SkeekS AI скоро откроется.');
                }
                ClientTerms::accept((int)Yii::$app->user->id, $data);
                return $done;
            case 'message':
                $files = array_map(static function (UploadedFile $f): array {
                    if ($f->error !== UPLOAD_ERR_OK) {
                        throw new BadRequestHttpException(in_array($f->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Проверьте вложения: до 4 файлов, каждый до 25 МБ.' : 'Файл не получен, приложите его ещё раз.');
                    }
                    return ['name' => $f->name, 'path' => $f->tempName];
                }, UploadedFile::getInstancesByName('files'));
                $sent = ChatApi::send(array_intersect_key($data, ['message' => 1, 'clientKey' => 1, 'chatId' => 1, 'project' => 1, 'model' => 1, 'approval' => 1]), $files);
                // The personal profile has got its number with the first message.
                return $sent + ['profile' => (string)\skeeks\cms\ai\service\Space::current(), 'poll' => $this->pace((int)$sent['chatId'])];
            case 'steer':
                return ChatApi::steer($number('chatId'), $number('runId'), $text('message'));
            case 'cancel':
                return ChatApi::cancel($number('chatId'), $number('runId'));
            case 'confirm':
                return ChatApi::confirm($number('chatId'), $text('id'), ($data['rest'] ?? null) === true);
            case 'reject':
                ChatApi::reject($number('chatId'), $text('id'));
                return $done;
            case 'memory-save':
                return MemoryProposal::save($number('chatId'), $text('id'), $data['texts'] ?? null);
            case 'memory-dismiss':
                MemoryProposal::dismiss($number('chatId'), $text('id'));
                return $done;
            case 'approval':
                return Approval::set($number('chatId'), $text('mode'));
            case 'revert':
                return Reverts::start($number('chatId'), $number('message'));
            case 'rename':
                ChatApi::rename($number('chatId'), $text('title'));
                return $done;
            case 'pin':
                ChatApi::pin($number('chatId'), ($data['pinned'] ?? null) === true);
                return $done;
            case 'move':
                if (!array_key_exists('project', $data)) {
                    throw new BadRequestHttpException('Не указан проект.');
                }
                return ChatApi::move($number('chatId'), $optional('project'));
            case 'delete':
                ChatApi::delete($number('chatId'));
                return $done;
            case 'left-delete':
                return ClientLeft::delete($number('person'), $number('chats'));
            case 'file-delete':
                return Workspace::delete($optional('chatId'), $text('path'), $optional('project'));
            case 'file-transfer':
                return Workspace::transfer($number('chatId'), $map('files'), $map('resolutions'));
            case 'file-refresh':
                return Workspace::refresh($number('chatId'), $map('resolutions'));
            case 'file-dismiss':
                Workspace::dismissProposal($number('chatId'));
                return $done;
            case 'file-save':
                return Workspace::saveAttachment($number('chatId'), $number('id'), $text('path'));
            case 'trash-files':
                return Workspace::trashProject($text('confirm'), $number('project'));
            case 'trash-restore':
                return Workspace::restoreProject($number('id'));
            case 'project-create':
                return ['project' => self::project(Projects::create(array_intersect_key($data, ['name' => 1, 'description' => 1, 'key' => 1, 'site' => 1]) + ['target' => $text('site')]))];
            case 'project-update':
                return ['project' => self::project(Projects::update($number('project'), array_intersect_key($data, ['name' => 1, 'description' => 1])))];
            case 'project-archive':
                return ['project' => self::project(Projects::archive($number('project')))];
            case 'project-unarchive':
                return ['project' => self::project(Projects::unarchive($number('project')))];
            case 'project-delete':
                return ['project' => self::project(Projects::delete($number('project'), $text('confirm')))];
            case 'project-restore':
                return ['project' => self::project(Projects::restore($number('project')))];
            case 'project-member-add':
                return ['members' => Projects::addMember($number('project'), $number('user'))];
            case 'project-member-remove':
                return ['members' => Projects::removeMember($number('project'), $number('user'))];
            case 'project-site':
                if (($data['site'] ?? null) === null) {
                    ProjectTargets::remove($number('project'));
                    return ['site' => null];
                }
                return ['site' => ProjectTargets::set($number('project'), $text('site'))];
            case 'project-settings-save':
                return self::settings(Projects::saveSettings($number('project'), array_intersect_key($data, ['instructions' => 1, 'skills' => 1, 'revision' => 1])));
        }
        throw new NotFoundHttpException('Нет такой операции.');
    }

    /** What a client sees of his project: a list of fields, as ClientModels::state of a chat. */
    private static function project(array $project): array
    {
        return array_intersect_key($project, array_flip(['id', 'name', 'description', 'state', 'role', 'canEdit', 'canManage', 'owner', 'createdAt', 'stateAt', 'until', 'members']))
            + (array_key_exists('target', $project) ? ['site' => $project['target'], 'canChooseSite' => $project['targetKinds'] !== []] : []);
    }

    private static function settings(array $settings): array
    {
        return array_intersect_key($settings, ['project' => 1, 'canEdit' => 1, 'instructions' => 1, 'skills' => 1, 'revision' => 1]);
    }

    /**
     * When to ask for the progress again, milliseconds; null — nothing is going, do not ask. The server sets the pace, so it can be
     * changed for all windows at once: nearly all of the cost of an answer is the start of the site itself. A hidden page waits longer by itself (docs/client-api.md).
     */
    private function pace(int $chat): ?int
    {
        $run = ChatApi::activeRun($chat);
        if (!$run) {
            return null;
        }
        if ($run['status'] === 'queued') {
            return 8000;
        }
        $age = time() - (int)$run['created_at'];
        return $age < 20 ? 2000 : ($age < 120 ? 4000 : 8000);
    }

    // ---------- bodies and files ----------

    private function body(): array
    {
        $length = (int)Yii::$app->request->headers->get('Content-Length');
        if ($length > self::BODY) {
            throw new HttpException(413, 'Запрос слишком большой.');
        }
        $raw = (string)Yii::$app->request->rawBody;
        $data = $raw === '' ? [] : json_decode($raw, true, 32);
        if (!is_array($data)) {
            throw new BadRequestHttpException('Некорректный запрос.');
        }
        return $data;
    }

    /** Fields of a message sent with files: `data` — the same JSON as without them. */
    private function fields(): array
    {
        $data = json_decode((string)($_POST['data'] ?? ''), true, 32);
        if (!is_array($data)) {
            throw new BadRequestHttpException('Некорректный запрос.');
        }
        return $data;
    }

    /** A file from the body of the request, as it comes: it is never kept in memory. */
    private function upload(): array
    {
        $request = Yii::$app->request;
        $one = static fn(string $name): ?int => is_string($v = $request->get($name)) && ctype_digit($v) ? (int)$v : null;
        $expect = $request->get('expect');
        $temp = $this->temp();
        $in = fopen('php://input', 'rb');
        $out = fopen($temp, 'wb');
        $size = stream_copy_to_stream($in, $out, self::UPLOAD + 1);
        fclose($in);
        fclose($out);
        if ($size === false || $size > self::UPLOAD) {
            throw new HttpException(413, 'Файл больше 50 МБ — такой файл в проект не загружается.');
        }
        return Workspace::upload($one('chat'), is_string($p = $request->get('path')) ? $p : '', '', $expect === null || $expect === '' ? null : ($expect === 'none' ? '' : (string)$expect), $one('project'), $temp);
    }

    /** Gives a file through a temporary one: [name, mime, inline] of $read, the bytes — in the path it is called with. */
    private function give(callable $read): Response
    {
        $temp = $this->temp();
        $file = $read($temp);
        $response = Yii::$app->response;
        // Whatever the file is, a browser that is given it as it stands never runs it.
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        if (!empty($file['sha'])) {
            $response->headers->set('X-Skeeks-AI-Sha', $file['sha']);
        }
        return $response->sendFile($temp, (string)$file['name'], ['mimeType' => $file['inline'] || $file['mime'] === 'application/zip' ? $file['mime'] : 'application/octet-stream', 'inline' => $file['inline']]);
    }

    private function temp(): string
    {
        $temp = (string)tempnam(sys_get_temp_dir(), 'sx-ai-client');
        register_shutdown_function(static fn() => is_file($temp) && @unlink($temp));
        return $temp;
    }
}
