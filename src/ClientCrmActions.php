<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\ai\service\assets\ClientViewAsset;
use skeeks\cms\assets\admin\CrmContactsAsset;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelCreateAction;
use skeeks\cms\backend\actions\BackendModelUpdateAction;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\assets\ControllerActionsWidgetAsset;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
use skeeks\cms\widgets\admin\CrmContactBlockWidget;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextField;
use Yii;
use yii\base\Event;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * A client's SkeekS AI in the card of his service (platform-plan crm/ai-client.md, section 4; step К1-2): who uses it (the core's
 * block of access decides) and the opened sites — rows of the block «SkeekS AI» with small windows — and the tab «Переписка клиента». All of it exists only where the
 * project has clients on (Clients::params enabled), for a service with an account.
 *
 * As the windows of the unit account these are hidden actions of the services section (UnitCrmBootstrap). Settings are of who manages
 * the service (UnitCrm::canManage, asked again by Clients). The conversation is read only through ClientView, which has its own right
 * and writes every opening; there is no form on that page.
 */
final class ClientCrmActions
{
    public const OPEN_SITE = 'ai-client-site-open';
    public const CLOSE_SITE = 'ai-client-site-close';
    public const ALLOW_BUILD = 'ai-client-build-allow';
    public const LET_IN = '/cmsAiService/admin-ai-unit-account/let-in';
    public const VIEW = 'ai-client-view';
    public const FILE = 'ai-client-file';
    /** A file shown on the page, not only given to save. */
    private const SHOWN = 2097152;

    private const WINDOWS = [
        ClientForm::OPEN_SITE => [self::OPEN_SITE, 'Открыть сайт услуге', 'Сайт открыт'],
        ClientForm::CLOSE_SITE => [self::CLOSE_SITE, 'Закрыть сайт для услуги', 'Сайт закрыт'],
        ClientForm::ALLOW_BUILD => [self::ALLOW_BUILD, 'Разрешить ещё одну сборку', 'Разрешена ещё одна бесплатная сборка'],
    ];

    public static function actionsMap(): array
    {
        $map = [];
        foreach (self::WINDOWS as $scenario => [$id, $name, $done]) {
            $map[$id] = [
                'class' => BackendModelUpdateAction::class, 'name' => $name, 'isVisible' => false, 'size' => BackendModelUpdateAction::SIZE_SMALL, 'buttons' => ['save'], 'successMessage' => $done,
                'accessCallback' => static fn($action) => self::exists() && UnitCrmActions::allowed($action, true),
                'fields' => static fn($action) => self::fields($action->formModels['client']),
                'on initFormModels' => static function (Event $event) use ($scenario) {
                    $form = new ClientForm(['scenario' => $scenario, 'deal' => UnitCrmActions::dealOf($event->sender)]);
                    if ($scenario !== ClientForm::OPEN_SITE) {
                        $form->site = is_string($site = Yii::$app->request->get('site')) ? $site : '';
                    }
                    $event->sender->formModels = ['client' => $form];
                },
                'on beforeValidate' => static function (Event $event) {
                    $event->sender->formModels['client']->commit = true;
                },
                'on beforeSave' => static function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                },
            ];
        }
        $view = static fn($action) => self::exists() && ($deal = UnitCrmActions::dealOf($action)) && UnitCrm::account((int)$deal->id) !== null && ClientView::allowed((int)$deal->id);
        $map[self::VIEW] = ['class' => BackendModelAction::class, 'name' => 'Переписка клиента', 'icon' => 'far fa-comments', 'priority' => 385, 'accessCallback' => $view, 'callback' => [self::class, 'view']];
        $map[self::FILE] = ['class' => BackendModelAction::class, 'name' => 'Файл клиента', 'isVisible' => false, 'accessCallback' => $view, 'callback' => [self::class, 'file']];
        return $map;
    }

    private static function exists(): bool
    {
        return (Clients::params()['enabled'] ?? false) === true;
    }

    // ---------- the block of the card ----------

    /** Rows of the block «SkeekS AI» of a service that has an account and a client. */
    public static function rows(CmsDeal $deal): string
    {
        if (!self::exists() || !UnitCrm::isAiDeal($deal) || (!$deal->cms_company_id && !$deal->cms_user_id)) {
            return '';
        }
        $id = (int)$deal->id;
        $open = Yii::$app->get('dealAccess')->openLevel($deal, Clients::AREA) >= Clients::LEVEL;
        if (!$open) {
            $who = 'Никто: вход клиентам закрыт';
            $note = 'Область «SkeekS AI» не открыта в типе услуги или закрыта в этой услуге («Что открыто клиенту»)';
        } elseif (!$deal->cms_company_id) {
            $who = 'Владелец услуги';
            $note = 'Личная услуга';
        } else {
            $who = 'Люди с доступом к услуге';
            $note = 'Полный доступ или область «SkeekS AI» — в блоке «Доступ и уведомления» этой карточки';
        }
        $html = UnitCrmActions::row('users', 'Кто пользуется', $who, $note);
        foreach (Clients::sites($id) as $site) {
            $html .= UnitCrmActions::row('globe', 'Сайт клиента', $site['name'] ?? $site['record'], $site['name'] === null ? 'Недоступен клиенту: сайт удалён или принадлежит другому клиенту' : 'Помощник клиента работает с этим сайтом',
                CrmContactBlockWidget::iconButton('close', 'Закрыть сайт для услуги', ['onclick' => self::window($deal, self::CLOSE_SITE, ['site' => $site['record']])]));
        }
        foreach (RunWork::get()->stuck($id) as $build) {
            $html .= UnitCrmActions::row('globe', 'Первый сайт не собран', $build['name'], 'Бесплатные попытки закончились: ' . (int)$build['attempts'],
                CrmContactBlockWidget::iconButton('plus', 'Разрешить ещё одну', ['onclick' => self::window($deal, self::ALLOW_BUILD, ['site' => $build['id']])]));
        }
        $html .= self::link('plus', 'Открыть сайт услуге', '#', ['onclick' => self::window($deal, self::OPEN_SITE)]);
        if (ClientView::allowed($id)) {
            $html .= self::link('message', 'Переписка клиента', self::url($deal));
        }
        return $html;
    }

    /**
     * The block «Доступ к SkeekS AI» of a deal a request from the site has become: the signed-in person of the request, how he stands
     * (Clients::standing) and, when he has nothing yet, the window that makes him a personal service. For an employee who works with services;
     * other deals have no block.
     */
    public static function leadBlock(CmsLead $lead): string
    {
        if (!self::exists() || !UnitCrm::ready() || !Yii::$app->user->can(UnitCrm::SERVICES_PERMISSION) || !($person = ClientLetInForm::person($lead))) {
            return '';
        }
        CrmContactsAsset::register(Yii::$app->view);
        ControllerActionsWidgetAsset::register(Yii::$app->view);
        $standing = Clients::standing((int)$person->id);
        $deal = $standing['deal'] === null ? null : CmsDeal::findOne($standing['deal']);
        $end = $deal && $deal->end_at ? (int)$deal->end_at : null;
        $text = match ($standing['kind']) {
            'company' => 'Работает за счёт услуги №' . $standing['deal'] . ': ' . $standing['name'],
            'personal' => 'Есть личная услуга №' . $standing['deal'] . (!$deal->is_active ? ', она выключена' : ($end === null ? '' : ($end < time() ? ', закончилась ' : ', действует до ') . UnitAccount::format('d.m.Y', $end))),
            'contact' => $standing['name'] . ': есть услуга SkeekS AI №' . $standing['deal'] . ', но этому человеку доступ к ней не выдан. Дайте доступ в карточке услуги, блок «Доступ и уведомления»',
            default => Clients::listed((int)$person->id) ? 'Впущен настройками CRM, услуги пока нет' : 'Не впущен',
        };
        $rows = Html::tag('div', UnitCrmActions::row('user', 'Кто оставил заявку', (string)$person->shortDisplayName, $text), ['class' => 'sx-contact-list']);
        if ($deal) {
            if (UnitCrm::canManage($deal)) {
                $rows .= self::link('external-link', 'Открыть услугу №' . (int)$deal->id, (string)BackendUrlHelper::createByParams([UnitCrm::DEAL_ROUTE . '/view', 'pk' => (int)$deal->id])->url);
            }
        } elseif (ClientLetInForm::sees($person)) {
            $url = (string)BackendUrlHelper::createByParams([self::LET_IN, 'lead' => (int)$lead->id])->enableEmptyLayout()->enableNoActions()->url;
            $rows .= self::link('plus', 'Впустить в SkeekS AI', '#', ['onclick' => 'new sx.classes.backend.widgets.Action(' . Json::encode(['isOpenNewWindow' => true, 'url' => $url, 'size' => 'small']) . ').go(); return false;']);
        }
        return self::surface('Доступ к SkeekS AI', $rows);
    }

    /** The window «Впустить в SkeekS AI»: an action of the section of unit accounts (AdminAiUnitAccountController), not shown in its navigation. */
    public static function letInAction(): array
    {
        return [
            'class' => BackendModelCreateAction::class, 'name' => 'Впустить в SkeekS AI', 'isVisible' => false, 'size' => 'small', 'buttons' => ['save'],
            'successMessage' => 'Человек впущен: создана личная услуга SkeekS AI',
            'accessCallback' => static fn() => self::exists(),
            'fields' => static fn($action) => self::letInFields($action->formModels['letin']),
            'on initFormModels' => static function (Event $event): void {
                $id = Yii::$app->request->get('lead');
                $form = is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) ? ClientLetInForm::forLead((int)$id) : null;
                if (!$form) {
                    throw new NotFoundHttpException('Заявка SkeekS AI не найдена.');
                }
                $event->sender->formModels = ['letin' => $form];
            },
            // Only a submit validates: the validation of the form makes the service (ClientLetInForm::afterValidate).
            'on beforeValidate' => static function (Event $event): void {
                $event->sender->formModels['letin']->commit = true;
            },
            'on beforeSave' => static function (Event $event): void {
                $event->sender->isSaveFormModels = false;
            },
        ];
    }

    private static function letInFields(ClientLetInForm $form): array
    {
        $refusal = $form->commit ? null : Gifts::letInRefusal((int)$form->person->id);
        $lines = Html::tag('p', Html::tag('strong', Html::encode((string)$form->person->shortDisplayName)))
            . Html::tag('p', Html::encode($refusal ?? 'Будет создана личная услуга «SkeekS AI» с юнитами. Человек сможет войти сразу.'))
            . ($refusal !== null || Gifts::phoneConfirmed((int)$form->person->id) ? '' : Html::tag('p', 'Телефон не подтверждён. Впустить можно: эти юниты заменяют ему подарок новому пользователю.'));
        return [
            ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'form_key') . Html::tag('div', $lines, ['class' => 'col-12'])],
            'letin.units' => ['class' => TextField::class, 'hint' => '500 000 = 500 тыс. юнитов.'],
            'letin.end_date' => UnitCrmActions::dateField('Последний день. Потом чаты останутся для чтения.', ''),
        ];
    }

    private static function link(string $icon, string $label, string $url, array $options = []): string
    {
        return Html::a(CrmContactBlockWidget::icon($icon, 16) . ' ' . Html::encode($label), $url, $options + ['class' => 'sx-contact-add', 'data-pjax' => '0']);
    }

    private static function window(CmsDeal $deal, string $action, array $params = []): string
    {
        $url = (string)BackendUrlHelper::createByParams(array_merge([UnitCrm::DEAL_ROUTE . '/' . $action, 'pk' => (int)$deal->id], $params))->enableEmptyLayout()->enableNoActions()->enableNoModelActions()->url;
        return 'new sx.classes.backend.widgets.Action(' . Json::encode(['isOpenNewWindow' => true, 'url' => $url, 'size' => 'small']) . ').go(); return false;';
    }

    private static function fields(ClientForm $form): array
    {
        $note = static fn(string $text): array => ['class' => HtmlBlock::class, 'content' => Html::tag('div', Html::tag('p', Html::encode($text)), ['class' => 'col-12'])];
        switch ($form->scenario) {
            case ClientForm::OPEN_SITE:
                $sites = self::sitesFor((int)$form->deal->id);
                return ['client.site' => ['class' => SelectField::class, 'items' => $sites, 'hint' => $sites ? null : 'Свободных сайтов этого клиента нет. Если с сайтом работает проект студии, сначала снимите сайт с проекта.'],
                    $note('Помощник клиента сможет читать и менять этот сайт в проектах услуги. Доступ закроется вместе с услугой.')];
        }
        if ($form->scenario === ClientForm::ALLOW_BUILD) {
            return [$note('Клиент сможет ещё раз собрать первый сайт бесплатно: кнопка «Собрать сайт» появится в его чате. Юниты спишутся со счёта студии. Кто и когда разрешил, останется в журнале услуги.')];
        }
        return [$note('Клиент перестанет видеть сайт в SkeekS AI, ключ идущего поручения будет отозван. Проект, чаты и файлы клиента останутся, сам сайт не изменится.')];
    }

    /** Sites of the same client that no project works with and the employee has the right to. @return array<string,string> */
    private static function sitesFor(int $deal): array
    {
        $result = [];
        foreach (ProjectTargets::kinds() as $code => $kind) {
            foreach ($kind->ofClient($deal) as $id) {
                if (Clients::siteSpace($code, $id) === null && ProjectTargets::holder($code, $id) === null && ($info = $kind->describe($id, (int)Yii::$app->user->id)) !== null) {
                    $result[$code . ':' . $id] = $info['name'];
                }
            }
        }
        return $result;
    }

    // ---------- the conversation ----------

    private static function url(CmsDeal $deal, array $params = [], string $action = self::VIEW): string
    {
        return (string)BackendUrlHelper::createByParams(array_merge([UnitCrm::DEAL_ROUTE . '/' . $action, 'pk' => (int)$deal->id], $params))->url;
    }

    /** The tab: the list of chats and projects, one conversation (`chat`), files (`chat` + `files`, `project`), one file (`path`), the journal (`journal`). */
    public static function view(BackendModelAction $action): string
    {
        $deal = UnitCrmActions::dealOf($action);
        $request = Yii::$app->request;
        $number = static fn(string $name): int => is_string($v = $request->get($name)) && ctype_digit($v) && strlen($v) < 10 ? (int)$v : 0;
        ClientViewAsset::register(Yii::$app->view);
        [$chat, $project] = [$number('chat'), $number('project')];
        $path = is_string($request->get('path')) ? $request->get('path') : '';
        self::ofDeal($deal, $chat, $project);
        try {
            if ($request->get('journal') !== null) {
                $body = self::journal($deal);
            } elseif ($path !== '' && ($chat || $project)) {
                $body = self::shownFile($deal, $chat, $project, $path);
            } elseif ($project || ($chat && $request->get('files') !== null)) {
                $body = self::files($deal, $chat, $project);
            } elseif ($chat) {
                $body = self::conversation($deal, $chat);
            } else {
                $body = self::chats($deal, $number('offset'));
            }
        } catch (HttpException $e) {
            if ($e->statusCode < 500) {
                throw $e;
            }
            $body = self::surface('Файлы сейчас недоступны', Html::tag('p', Html::encode($e->getMessage())), self::back($deal));
        }
        return $action->controller->renderContent(Html::tag('div', $body, ['class' => 'sx-ai-client-view']));
    }

    /** The bytes: an attachment (`chat`, `id`) or a file (`chat` or `project`, `path`). Pictures are shown, the rest is only saved. */
    public static function file(BackendModelAction $action): Response
    {
        $deal = UnitCrmActions::dealOf($action);
        $request = Yii::$app->request;
        $number = static fn(string $name): int => is_string($v = $request->get($name)) && ctype_digit($v) && strlen($v) < 10 ? (int)$v : 0;
        [$chat, $project] = [$number('chat'), $number('project')];
        self::ofDeal($deal, $chat, $project);
        if ($number('id')) {
            $file = ClientView::attachment($chat, $number('id'));
        } else {
            $file = ClientView::read($chat ?: null, (string)$request->get('path'), $project ?: null);
            $file += ['mime' => $mime = Workspace::mime($file['name']), 'inline' => Workspace::inline($mime)];
        }
        $response = Yii::$app->response;
        $response->headers->set('X-Content-Type-Options', 'nosniff')->set('Cache-Control', 'private, no-store')->set('Content-Security-Policy', "default-src 'none'; sandbox");
        return $response->sendContentAsFile($file['content'], $file['name'], ['mimeType' => $file['inline'] ? $file['mime'] : 'application/octet-stream', 'inline' => $file['inline']]);
    }

    /** A chat and a project of this very service: the address names the service, its rights are of that service. */
    private static function ofDeal(CmsDeal $deal, int $chat, int $project): void
    {
        foreach ([[ChatApi::CHAT, $chat], [Projects::TABLE, $project]] as [$table, $id]) {
            if ($id && !(new \yii\db\Query())->from($table)->where(['id' => $id, 'space_deal_id' => (int)$deal->id])->exists()) {
                throw new \yii\web\NotFoundHttpException('Не найдено.');
            }
        }
        if ($chat && $project) {
            throw new BadRequestHttpException();
        }
    }

    private static function chats(CmsDeal $deal, int $offset): string
    {
        $data = ClientView::chats((int)$deal->id, $offset);
        $rows = '';
        foreach ($data['chats'] as $chat) {
            $rows .= UnitCrmActions::row('message', UnitAccount::format('d.m.Y H:i', $chat['updatedAt']) . ($chat['person'] !== null ? ' · ' . $chat['person'] : ''), '', $chat['project'] ? 'Проект «' . $chat['project']['name'] . '»' : null, '',
                Html::a(Html::encode($chat['title']), self::url($deal, ['chat' => $chat['id']]), ['class' => 'sx-contact-value', 'data-pjax' => '0']));
        }
        $rows = $rows !== '' ? Html::tag('div', $rows, ['class' => 'sx-contact-list']) : Html::tag('div', 'Чатов пока нет', ['class' => 'sx-contact-empty']);
        $pages = ($offset > 0 ? Html::a('Новее', self::url($deal, ['offset' => max(0, $offset - ClientView::PAGE)]), ['data-pjax' => '0']) . ' ' : '')
            . ($offset + count($data['chats']) < $data['total'] ? Html::a('Ещё', self::url($deal, ['offset' => $offset + ClientView::PAGE]), ['data-pjax' => '0']) : '');
        $html = self::surface('Чаты клиента' . ($data['total'] ? ' (' . $data['total'] . ')' : ''), $rows, Html::a('Кто смотрел', self::url($deal, ['journal' => 1]), ['data-pjax' => '0']), $pages, 'Только чтение. Каждое открытие записывается: кто, когда и что смотрел.');
        if ($data['projects']) {
            $projects = '';
            foreach ($data['projects'] as $project) {
                $state = [Projects::ARCHIVED => 'В архиве', Projects::DELETED => 'В корзине'][$project['state']] ?? null;
                $projects .= UnitCrmActions::row('folder', (string)($project['owner'] ?? 'Проект'), '', $state, '', Html::a(Html::encode($project['name']), self::url($deal, ['project' => $project['id']]), ['class' => 'sx-contact-value', 'data-pjax' => '0']));
            }
            $html .= self::surface('Проекты', Html::tag('div', $projects, ['class' => 'sx-contact-list']));
        }
        return $html;
    }

    private static function conversation(CmsDeal $deal, int $id): string
    {
        $chat = ClientView::chat($id);
        $files = [];
        foreach ($chat['files'] as $file) {
            $files[$file['message']][] = $file;
        }
        $html = '';
        foreach ($chat['history'] as $message) {
            $own = $message['role'] === 'user';
            $list = '';
            foreach ($files[$message['id']] ?? [] as $file) {
                $size = Yii::$app->formatter->asShortSize($file['size'], 1);
                $list .= Html::tag('li', $file['expired'] ? Html::encode($file['name']) . ' — удалён по сроку хранения'
                    : Html::a(Html::encode($file['name']), self::url($deal, ['chat' => $id, 'id' => $file['id']], self::FILE), ['target' => '_blank', 'rel' => 'noopener noreferrer', 'data-pjax' => '0']) . ' ' . Html::tag('span', Html::encode($size)));
            }
            // The words of a client and of the assistant are text here, never markup.
            $html .= Html::tag('article', Html::tag('header', Html::encode($own ? ($chat['person'] ?? 'Клиент') : 'SkeekS AI') . ' ' . Html::tag('time', UnitAccount::format('d.m.Y H:i', $message['at'])))
                . Html::tag('div', Html::encode($message['text']), ['class' => 'sx-ai-client-text']) . ($list !== '' ? Html::tag('ul', $list) : ''), ['class' => 'sx-ai-client-message' . ($own ? ' sx-ai-client-message--own' : '')]);
        }
        return self::surface($chat['title'], $html !== '' ? $html : Html::tag('div', 'Сообщений нет', ['class' => 'sx-contact-empty']),
            self::back($deal) . Html::a('Файлы чата', self::url($deal, ['chat' => $id, 'files' => 1]), ['data-pjax' => '0']));
    }

    private static function files(CmsDeal $deal, int $chat, int $project): string
    {
        $files = $chat ? ClientView::draft($chat) : ClientView::files($project);
        $where = $chat ? ['chat' => $chat] : ['project' => $project];
        $rows = '';
        foreach ($files as $file) {
            $rows .= UnitCrmActions::row('file', Yii::$app->formatter->asShortSize((int)$file['size'], 1), '', null, '', Html::a(Html::encode($file['path']), self::url($deal, $where + ['path' => $file['path']]), ['class' => 'sx-contact-value', 'data-pjax' => '0']));
        }
        return self::surface($chat ? 'Файлы чата' : 'Файлы проекта', $rows !== '' ? Html::tag('div', $rows, ['class' => 'sx-contact-list']) : Html::tag('div', 'Файлов нет', ['class' => 'sx-contact-empty']),
            $chat ? Html::a('← К переписке', self::url($deal, ['chat' => $chat]), ['data-pjax' => '0']) : self::back($deal));
    }

    /**
     * One file on the page. A page made by the client or for him runs nowhere but in a frame with an empty `sandbox`: no scripts, no
     * forms, no origin of the CRM; its own policy keeps it from asking other sites for anything.
     */
    private static function shownFile(CmsDeal $deal, int $chat, int $project, string $path): string
    {
        $where = $chat ? ['chat' => $chat] : ['project' => $project];
        $mime = Workspace::mime(basename($path));
        $save = Html::a('Скачать', self::url($deal, $where + ['path' => $path], self::FILE), ['data-pjax' => '0']);
        $back = Html::a('← К файлам', self::url($deal, $where + ($chat ? ['files' => 1] : [])), ['data-pjax' => '0']);
        if (Workspace::inline($mime)) {
            // The picture is asked for by its own address, which writes the opening.
            $body = Html::img(self::url($deal, $where + ['path' => $path], self::FILE), ['alt' => basename($path), 'class' => 'sx-ai-client-picture']);
            return self::surface(basename($path), $body, $back . $save);
        }
        $file = ClientView::read($chat ?: null, $path, $project ?: null);
        $content = $file['content'];
        if (strlen($content) > self::SHOWN || str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            $body = Html::tag('p', 'Этот файл здесь не показывается. Его можно скачать.');
        } elseif ($mime === 'text/html') {
            $policy = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:; font-src data:">';
            $body = Html::tag('iframe', '', ['sandbox' => '', 'referrerpolicy' => 'no-referrer', 'title' => basename($path), 'class' => 'sx-ai-client-frame', 'srcdoc' => $policy . $content])
                . Html::tag('p', 'Страница показана без скриптов и внешних картинок.', ['class' => 'text-muted']);
        } else {
            $body = Html::tag('pre', Html::encode($content), ['class' => 'sx-ai-client-text']);
        }
        return self::surface(basename($path), $body, $back . $save);
    }

    private static function journal(CmsDeal $deal): string
    {
        $rows = '';
        $what = ['list' => 'Открыт список чатов', 'chat' => 'Открыта переписка', 'attachment' => 'Открыто вложение', 'files' => 'Открыт список файлов', 'file' => 'Открыт файл'];
        foreach (ClientView::journal((int)$deal->id) as $line) {
            $rows .= UnitCrmActions::row('user', UnitAccount::format('d.m.Y H:i', $line['at']) . ' · ' . ($line['name'] ?? 'сотрудник №' . $line['user']), $what[$line['what']] ?? $line['what'],
                implode(' · ', array_filter([$line['chat'] ? 'чат №' . $line['chat'] : null, !$line['chat'] && $line['project'] ? 'проект №' . $line['project'] : null, $line['file']])));
        }
        return self::surface('Кто смотрел переписку и файлы', $rows !== '' ? Html::tag('div', $rows, ['class' => 'sx-contact-list']) : Html::tag('div', 'Никто ещё не смотрел', ['class' => 'sx-contact-empty']), self::back($deal), '', 'Последние 100 открытий.');
    }

    private static function back(CmsDeal $deal): string
    {
        return Html::a('← Все чаты', self::url($deal), ['data-pjax' => '0']);
    }

    private static function surface(string $title, string $content, string $actions = '', string $footer = '', string $hint = ''): string
    {
        return BackendSurfaceWidget::widget(['title' => $title, 'titleTag' => 'h2', 'raised' => true, 'responsive' => true, 'content' => $content, 'actions' => $actions, 'footer' => $footer, 'hint' => $hint]);
    }
}
