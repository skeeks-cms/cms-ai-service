<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\base\BaseObject;

/**
 * A kind of records a project of SkeekS AI can be linked to (platform-plan crm/ai-projects.md, 5.1; step П3): a company, a
 * client, a service… Kinds are listed in params `cmsAiLinks.kinds` — code => class or a config array (ProjectLinks::kinds());
 * another package adds its own there, `false` takes one away. The code is stored in cms_ai_project_link, so it never changes.
 *
 * Every method speaks for the signed-in employee and gives only what he may open himself: a record missing from the answer
 * of find() is shown to him as «Связь недоступна», whether it is closed to him or deleted.
 */
abstract class LinkKind extends BaseObject
{
    /** Set by the registry. */
    public string $code = '';
    /** «Компания»: before the name of a record, in the choice of a kind. */
    public string $title = '';
    /** Offered for new links. One that is not is still shown where a link of it exists. */
    public bool $offered = true;

    /** May the employee use the section of these records at all. */
    abstract public function allowed(): bool;

    /**
     * Names of those of the records which the employee sees; the number of queries does not depend on how many are asked.
     *
     * @param int[] $ids
     * @return array<int,string>
     */
    abstract public function find(array $ids): array;

    /** Records the employee sees by a word of the search, the empty word — the latest ones. @return array<int,string> */
    abstract public function search(string $q, int $limit): array;

    /** The card of the record. */
    abstract public function url(int $id): ?string;

    /** Records a project made for this one is linked to as well: [[code, number], …]. Closed ones are skipped by the caller. */
    public function related(int $id): array
    {
        return [];
    }

    /** The number of the record when $model is one of this kind (the card asks), else null. */
    public function numberOf(object $model): ?int
    {
        return null;
    }
}
