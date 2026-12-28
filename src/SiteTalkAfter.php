<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\assets\admin\CrmContactsAsset;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\communication\chat\Invitations;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadEmail;
use skeeks\cms\models\CmsLeadPhone;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\widgets\admin\CrmContactBlockWidget;
use Yii;
use yii\helpers\Html;
use yii\web\BadRequestHttpException;

/**
 * After the brief has been sent (SiteTalk): where the person will be told that his site is ready. The bots of the CRM — by a one-time link that ties his chat to this
 * very deal — and the mail. A link is a key: it is given only by the key of the talk, is kept sealed with it, and is never in a journal.
 * Messengers belong to skeeks/cms-communication; without it, without a bot or with the bot switched off there is simply no link.
 */
final class SiteTalkAfter
{
    /** The link may be passed on: a stranger who opens it learns no more than this. */
    public const GREETING = 'Здравствуйте! Заявка на сайт у нас, мы уже работаем. Как только сайт будет готов, пришлём ссылку сюда. Вопросы тоже пишите сюда.';

    /** What is kept with the talk instead of its words. $typed — a contact given in the form when the account of the person has none. */
    public static function begin(CmsLead $lead, array $typed): array
    {
        $of = static fn(string $class): array => $class::find()->select('value')->where(['cms_lead_id' => $lead->id])->orderBy(['id' => SORT_ASC])->column();
        $phones = $of(CmsLeadPhone::class);
        $emails = $of(CmsLeadEmail::class);
        if (!$phones && !$emails) {
            $phones = array_filter([trim((string)($typed['phone'] ?? ''))]);
            $emails = array_filter([trim((string)($typed['email'] ?? ''))]);
        }
        return ['lead' => (int)$lead->id, 'contacts' => self::hidden($phones, $emails), 'mail' => !$emails, 'chats' => []];
    }

    /** The links of the bots, made once: after the deal is there for sure. No link is no failure of the request. */
    public static function invite(CmsLead $lead): array
    {
        if (!class_exists(Invitations::class)) {
            return [];
        }
        try {
            return Invitations::issue((int)$lead->cms_site_id, 'lead', (int)$lead->id, self::GREETING);
        } catch (\Throwable $e) {
            Yii::error('SkeekS Сайт: ссылки на ботов не сделаны, ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine(), self::class);
            return [];
        }
    }

    /** For the page of the person: `chats` [channel, title, url, on], `contacts` not whole, `mail` — whether to ask for it. */
    public static function view(array $after): array
    {
        $opened = $after['chats'] && class_exists(Invitations::class) ? Invitations::opened(array_column($after['chats'], 'id')) : [];
        return ['chats' => array_map(static fn(array $c): array => ['on' => isset($opened[$c['id']])] + array_diff_key($c, ['id' => 1]), $after['chats']), 'contacts' => $after['contacts'], 'mail' => $after['mail']];
    }

    /** The mail left later goes to the deal, never to the account of the person: nobody has confirmed that it is his. */
    public static function checked($value): string
    {
        $email = new CmsLeadEmail(['value' => is_string($value) && mb_strlen($value) <= 120 ? $value : '']);
        return $email->validate(['value']) ? (string)$email->value : throw new BadRequestHttpException('Проверьте адрес почты.');
    }

    public static function mail(int $lead, string $value): void
    {
        $deal = CmsLead::findOne($lead);
        $email = new CmsLeadEmail(['cms_lead_id' => $lead, 'value' => $value, 'name' => 'Для ссылки на сайт, оставил после заявки']);
        // A deal deleted meanwhile, or the same mail written down by an employee: nothing to add.
        if ($deal && !$email->save() && !$email->hasErrors('value')) {
            throw new \RuntimeException('The mail is not saved.');
        }
    }

    /** Phones and mails by which one knows his own, and nobody else learns them. @return string[] */
    public static function hidden(array $phones, array $emails): array
    {
        $end = static fn(string $phone): string => (string)preg_replace('/\D/', '', $phone);
        return array_values(array_merge(array_map(static fn(string $p): string => '•••-' . substr($end($p), -4, 2) . '-' . substr($end($p), -2), $phones),
            array_map(static fn(string $m): string => mb_substr($m, 0, 1) . '•••' . strstr($m, '@'), $emails)));
    }

    /** The block of the deal: where the person waits for the answer. '' — not a request from the page. */
    public static function cardBlock(CmsLead $lead): string
    {
        if (!SiteRequests::is($lead) || Yii::$app->user->isGuest || !Yii::$app->user->can(CmsManager::PERMISSION_ADMIN_ACCESS)) {
            return '';
        }
        $source = is_array($lead->source_data) ? $lead->source_data : (json_decode((string)$lead->source_data, true) ?: []);
        $items = [];
        foreach (class_exists(Invitations::class) ? Invitations::of('lead', (int)$lead->id) : [] as $title => $opened) {
            $items[] = ['icon' => 'message', 'label' => $title, 'value' => $opened ? 'Чат подключён' : 'Бота пока не открыл', 'note' => $opened ? 'Пишите ему из блока «Мессенджеры» или из ленты сделки' : 'Ссылку на бота показали после заявки', 'on' => $opened];
        }
        usort($items, static fn(array $a, array $b): int => $b['on'] <=> $a['on']);
        $values = static fn(string $class, string $name): array => array_values(array_unique(array_filter(array_merge($class::find()->select('value')->where(['cms_lead_id' => $lead->id])->column(), [trim((string)($source[$name] ?? ''))]))));
        foreach ([[CmsLeadEmail::class, 'email', 'mail', 'Почта'], [CmsLeadPhone::class, 'phone', 'phone', 'Телефон']] as [$class, $name, $icon, $title]) {
            if ($list = $values($class, $name)) {
                $items[] = ['icon' => $icon, 'label' => $title, 'value' => implode(', ', $list), 'note' => null];
            }
        }
        $site = SiteHandovers::cardRows($lead);
        if (!$items && $site === '') {
            return '';
        }
        CrmContactsAsset::register(Yii::$app->view);
        return BackendSurfaceWidget::widget(['title' => 'Где ждёт ответа', 'titleTag' => 'h2', 'raised' => true, 'responsive' => true,
            'content' => Html::tag('div', implode('', array_map(static fn(array $i): string => UnitCrmActions::row($i['icon'], $i['label'], $i['value'], $i['note']), $items)) . $site, ['class' => 'sx-contact-list'])]);
    }
}
