<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Chats of people who no longer use the service of a company (owner, 29.12.2026). A chat is seen and deleted by its author alone; when he has left, his chats go on taking the
 * place of all and nobody can remove them. So the one who answers for the service on the client's side may delete them — all chats of such a person at once — and may not read them:
 * neither a title nor a word leaves here, only the name and the number.
 *
 * Answers for it — has FULL access to the service (dealAccess: the owner of the company's cabinet or a full grant). Has left — has no access to it now (Clients::people), a blocked
 * account too; whoever still has it deletes his own chats himself. Files handed over to projects stay, and projects are not touched.
 */
final class ClientLeft
{
    public static function answers(int $deal, int $user): bool
    {
        return $deal > 0 && $user > 0 && (new Query())->from(['d' => '{{%cms_deal}}'])->where(['d.id' => $deal])->andWhere(['not', ['d.cms_company_id' => null]])
            ->andWhere(Yii::$app->get('dealAccess')->fullCondition($user, 'd'))->exists();
    }

    /** @return list<array{person:int,name:string,chats:int}> for the person who answers for the service; nobody else learns that there are any */
    public static function people(): array
    {
        $deal = self::ensure();
        return self::found($deal);
    }

    /** How many there are, for the menu of the window; 0 for everybody else. */
    public static function count(int $deal, int $user): int
    {
        return self::answers($deal, $user) ? count(self::found($deal)) : 0;
    }

    /**
     * Deletes every chat of the person in this service for good. $chats — the number the caller has seen: another one by now is asked again, never deleted unseen.
     *
     * @return array{deleted:int}
     */
    public static function delete(int $person, int $chats): array
    {
        $deal = self::ensure();
        $ids = Yii::$app->db->transaction(static function () use ($deal, $person, $chats): array {
            Clients::hold();
            // Asked under the lock of the service: he may have got his access back a minute ago.
            $row = array_values(array_filter(self::found($deal), static fn(array $r): bool => $r['person'] === $person))[0] ?? null;
            if ($row === null) {
                throw new NotFoundHttpException('Чатов этого человека больше нет, или он снова пользуется услугой. Обновите список.');
            }
            if ($row['chats'] !== $chats) {
                throw new ConflictHttpException('Число чатов изменилось: сейчас их ' . $row['chats'] . '. Обновите список и повторите.');
            }
            $ids = array_map('intval', self::chats($deal)->andWhere(['c.owner_id' => $person])->select('c.id')->column());
            if ((new Query())->from(ChatApi::RUN)->where(['chat_id' => $ids, 'status' => ChatApi::ACTIVE])->exists()) {
                throw new ConflictHttpException('В одном из этих чатов ещё выполняется поручение. Повторите, когда оно закончится.');
            }
            return $ids;
        });
        $deleted = 0;
        foreach ($ids as $id) {
            // One by one, each whole: the executor is asked after the records of a chat are gone, and a failure leaves the rest for the next try.
            ChatApi::erase($id);
            $deleted++;
        }
        $names = UnitCrm::userNames([$person]);
        Yii::$app->get('dealAccess')->writeDealLog(CmsDeal::findOne($deal), 'SkeekS AI: ответственный клиента удалил чаты человека без доступа к услуге: ' . ($names[$person] ?? '№' . $person) . ', чатов — ' . $deleted . '.');
        return ['deleted' => $deleted];
    }

    private static function ensure(): int
    {
        AiAccess::ensure();
        $deal = (int)Space::current();
        if (!self::answers($deal, (int)Yii::$app->user->id)) {
            throw new ForbiddenHttpException('Удалять чаты ушедших сотрудников может ответственный за услугу.');
        }
        return $deal;
    }

    private static function chats(int $deal): Query
    {
        return (new Query())->from(['c' => ChatApi::CHAT])->where(['c.space_deal_id' => $deal]);
    }

    private static function found(int $deal): array
    {
        $rows = self::chats($deal)->select(['person' => 'c.owner_id', 'chats' => 'COUNT(*)'])->groupBy('c.owner_id')->all();
        $people = $rows ? Clients::people($deal) : [];
        $rows = array_filter($rows, static fn(array $r): bool => !in_array((int)$r['person'], $people, true));
        $names = $rows ? UnitCrm::userNames(array_map('intval', array_column($rows, 'person'))) : [];
        $result = array_map(static fn(array $r): array => ['person' => (int)$r['person'], 'name' => (string)($names[(int)$r['person']] ?? 'Без имени'), 'chats' => (int)$r['chats']], array_values($rows));
        usort($result, static fn(array $a, array $b): int => [$a['name'], $a['person']] <=> [$b['name'], $b['person']]);
        return $result;
    }
}
