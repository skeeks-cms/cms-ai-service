<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsProject;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\db\ActiveQuery;
use yii\helpers\Url;

/**
 * Records of the CRM as kinds of links. The codes are the names of the tables, as in the API of the CRM (`cms_deal_get`),
 * because the words of the interface have moved: «Сделка» is `cms_lead`, «Услуга» is `cms_deal`.
 *
 * Rights are those of the CRM and nothing else: the administration, the permission of the section and the scope of its
 * lists and cards (`forManager()`, for companies and clients CrmAccess::applyClientVisibility(), the current site).
 */
final class CrmLinkKind extends LinkKind
{
    /** @var class-string<\yii\db\ActiveRecord> */
    public string $model = '';
    public string $permission = '';
    /** Controller of the card. */
    public string $route = '';

    public function allowed(): bool
    {
        return class_exists($this->model) && Yii::$app->has('user') && !Yii::$app->user->isGuest
            && Yii::$app->user->can(CmsManager::PERMISSION_ADMIN_ACCESS) && Yii::$app->user->can($this->permission);
    }

    public function find(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return $ids ? $this->names($this->numbers($this->visible()->andWhere([$this->id() => $ids]), count($ids))) : [];
    }

    public function search(string $q, int $limit): array
    {
        $query = $this->visible();
        if ($q !== '') {
            $this->model === CmsDeal::class ? $this->searchDeals($query, $q) : $query->search($q);
        }
        return $this->names($this->numbers($query, $limit));
    }

    public function url(int $id): ?string
    {
        return Url::to(BackendUrlHelper::createByParams(['/' . $this->route . '/view', 'pk' => $id])->url, true);
    }

    /** A service is made for its client: the company, else the person. */
    public function related(int $id): array
    {
        if ($this->model !== CmsDeal::class) {
            return [];
        }
        $deal = CmsDeal::find()->andWhere([$this->id() => $id])->select(['cms_company_id', 'cms_user_id'])->asArray()->one();
        return !$deal ? [] : ($deal['cms_company_id'] ? [['cms_company', (int)$deal['cms_company_id']]]
            : ($deal['cms_user_id'] ? [['cms_user', (int)$deal['cms_user_id']]] : []));
    }

    public function numberOf(object $model): ?int
    {
        return $model instanceof $this->model && !($model instanceof CmsUser && $model->is_worker) && $model->id ? (int)$model->id : null;
    }

    /** What the lists and the cards of the section show to the employee. */
    private function visible(): ActiveQuery
    {
        $query = $this->model::find();
        if (in_array($this->model, [CmsCompany::class, CmsUser::class], true) && method_exists(CrmAccess::class, 'applyClientVisibility')) {
            CrmAccess::applyClientVisibility($query);
        } else {
            $query->forManager();
        }
        if ($this->model::getTableSchema()->getColumn('cms_site_id') !== null) {
            $query->cmsSite();
        }
        if ($this->model === CmsUser::class) {
            $query->andWhere([$this->model::tableName() . '.is_worker' => 0]);
        }
        return $query;
    }

    /** A service by its name, its number or its client; the general search of the core goes through dates and sums too. */
    private function searchDeals(ActiveQuery $query, string $q): void
    {
        $table = CmsDeal::tableName();
        $query->andWhere(['or', ['like', $table . '.name', $q], ctype_digit($q) ? [$table . '.id' => (int)$q] : '0=1',
            [$table . '.cms_company_id' => CmsCompany::find()->search($q)->select(CmsCompany::tableName() . '.id')],
            [$table . '.cms_user_id' => CmsUser::find()->search($q)->select(CmsUser::tableName() . '.id')]]);
    }

    /** Numbers only: the scopes join tables, and a model of every row would load its relations. @return int[] the latest first */
    private function numbers(ActiveQuery $query, int $limit): array
    {
        return array_map('intval', $query->select($this->id())->groupBy($this->id())->orderBy([$this->id() => SORT_DESC])->limit($limit)->column());
    }

    /** @param int[] $ids @return array<int,string> in the order of $ids */
    private function names(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $person = $this->model === CmsUser::class;
        $rows = $this->model::find()->andWhere([$this->id() => $ids])->indexBy('id')->asArray()
            ->select($person ? ['id', 'is_company', 'company_name', 'last_name', 'first_name'] : ['id', 'name'])->all();
        $result = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $row = $rows[$id];
                // A person without a name is known in the CRM by the phone or the email; those stay in the card.
                $name = $person ? ($row['is_company'] ? (string)$row['company_name'] : trim($row['last_name'] . ' ' . $row['first_name'])) : (string)$row['name'];
                $result[$id] = trim($name) !== '' ? trim($name) : $this->title . ' №' . $id;
            }
        }
        return $result;
    }

    private function id(): string
    {
        return $this->model::tableName() . '.id';
    }

    /** The kinds of the CRM for params `cmsAiLinks.kinds` (config/common.php), in the order of the choice. */
    public static function config(): array
    {
        $kind = static fn(string $title, string $model, string $permission, string $route, array $more = []): array
            => ['class' => self::class, 'title' => $title, 'model' => $model, 'permission' => $permission, 'route' => $route] + $more;
        return [
            'cms_company' => $kind('Компания', CmsCompany::class, 'cms/admin-company', 'cms/admin-cms-company'),
            'cms_user' => $kind('Клиент', CmsUser::class, 'cms/admin-user', 'cms/admin-user'),
            'cms_deal' => $kind('Услуга', CmsDeal::class, 'cms/admin-company', 'cms/admin-cms-deal'),
            'cms_lead' => $kind('Сделка', \skeeks\cms\models\CmsLead::class, 'cms/admin-lead', 'cms/admin-cms-lead'),
            // Links made by the migration of the former CRM projects of chats (m261222_200000); not offered for new ones.
            'cms_project' => $kind('Проект CRM', CmsProject::class, 'cms/admin-company', 'cms/admin-cms-project', ['offered' => false]),
        ];
    }
}
