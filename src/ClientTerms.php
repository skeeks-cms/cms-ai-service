<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;

/**
 * What a client agrees to before his work goes to the supplier of the model: the terms of the service and, apart from them, the consent
 * to the processing of personal data. Asked of everybody who works through the interface of clients, also of a person whose service the
 * studio has made. Without the params nothing is asked:
 *
 *     'cmsAi' => ['client' => ['terms' => [
 *         'version' => '…',              // one for both documents; a new one is asked for again
 *         'terms' => 'https://…',        // the terms of the service
 *         'consent' => 'https://…',      // the consent to the processing of personal data
 *         'words' => [], 'about' => [],  // other words of the checkboxes and lines above them, with a new version
 *     ]]]
 *
 * The words are the server's, not the browser's: what is kept is what was shown. They name the countries the words of a client go to, not the
 * suppliers (owner, 29.12.2026) — one for the text and another for pictures (ClientPictures): a new country means new words and a new version. The time is ours.
 */
final class ClientTerms
{
    public const TABLE = '{{%cms_ai_client_terms}}';
    public const WORDS = [
        'terms' => 'Принимаю условия сервиса',
        'consent' => 'Даю согласие на обработку персональных данных, в том числе на их передачу поставщикам ИИ-моделей за границу: в Китай, а при создании картинок — в США',
    ];
    public const ABOUT = [
        'Вам отвечает искусственный интеллект, а не человек. Он может ошибаться: проверяйте цифры, документы и советы, прежде чем на них полагаться.',
        'Сообщения и файлы обрабатывают ИИ-модели за границей, их могут видеть сотрудники SkeekS. Не отправляйте пароли, чужие документы без разрешения и то, что не готовы показать.',
    ];
    /** Changing operations open without the agreement: they send nothing to the model and add no data of the person. */
    public const FREE = ['logout', 'request', 'terms', 'cancel', 'reject', 'memory-dismiss', 'delete', 'file-delete', 'file-dismiss', 'trash-files', 'project-delete', 'project-member-remove'];

    /** @return array{version:string,terms:string,consent:string}|null null — nothing is asked here */
    public static function documents(): ?array
    {
        $terms = Clients::params()['terms'] ?? null;
        if ($terms === null || $terms === []) {
            return null;
        }
        $version = is_array($terms) ? trim((string)($terms['version'] ?? '')) : '';
        $url = static fn(string $name): string => is_array($terms) && preg_match('~^https://[^\s<>"\'\\\\]{4,290}$~D', (string)($terms[$name] ?? '')) ? (string)$terms[$name] : '';
        if ($version === '' || mb_strlen($version) > 50 || $url('terms') === '' || $url('consent') === '') {
            // Half a setting must not open the way to the model without the consent.
            throw new \RuntimeException('SkeekS AI: params cmsAi.client.terms need version, terms and consent (https).');
        }
        return ['version' => $version, 'terms' => $url('terms'), 'consent' => $url('consent')];
    }

    /** The words beside the checkboxes: [document => line]. */
    public static function words(): array
    {
        $own = array_filter(array_intersect_key((array)(Clients::params()['terms']['words'] ?? []), self::WORDS), static fn($v): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= 500);
        return $own + self::WORDS;
    }

    /** What the window has to ask, null — the person has agreed to the documents in force, or none are. */
    public static function needed(int $user): ?array
    {
        $documents = self::documents();
        if ($documents === null) {
            return null;
        }
        $given = (new Query())->from(self::TABLE)->where(['user_id' => $user, 'version' => $documents['version']])->select('document')->column();
        return array_diff(array_keys(self::WORDS), $given) === [] ? null
            : ['version' => $documents['version'], 'about' => array_values(array_filter((array)(Clients::params()['terms']['about'] ?? []), 'is_string')) ?: self::ABOUT,
                'items' => array_map(static fn(string $name): array => ['document' => $name, 'words' => self::words()[$name], 'url' => $documents[$name]], array_keys(self::WORDS))];
    }

    /** Before an operation that sends or adds something. */
    public static function ensure(int $user): void
    {
        if (self::needed($user) !== null) {
            throw new TermsRequiredException('Сначала примите условия сервиса и дайте согласие на обработку данных.');
        }
    }

    /** $data: `version` — the one that was shown, `terms` and `consent` — true each. A repeat adds nothing. */
    public static function accept(int $user, array $data): void
    {
        $documents = self::documents();
        if ($documents === null) {
            return;
        }
        if (($data['version'] ?? null) !== $documents['version']) {
            throw new TermsRequiredException('Документы обновились. Обновите страницу и прочитайте новую редакцию.');
        }
        foreach (array_keys(self::WORDS) as $name) {
            if (($data[$name] ?? null) !== true) {
                throw new BadRequestHttpException('Чтобы начать, отметьте оба пункта.');
            }
        }
        Yii::$app->db->transaction(static function ($db) use ($user, $documents): void {
            foreach (self::words() as $name => $words) {
                $db->createCommand()->upsert(self::TABLE, ['user_id' => $user, 'document' => $name, 'version' => $documents['version'], 'url' => $documents[$name], 'words' => $words, 'accepted_at' => time()], false)->execute();
            }
        });
    }

    /** The agreements of a person for an employee: the newest first. */
    public static function of(int $user): array
    {
        return Yii::$app->db->getTableSchema(self::TABLE) === null ? []
            : (new Query())->from(self::TABLE)->where(['user_id' => $user])->select(['document', 'version', 'accepted_at'])->orderBy(['accepted_at' => SORT_DESC, 'id' => SORT_DESC])->all();
    }
}
