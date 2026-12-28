<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\base\BaseObject;

/**
 * A kind of targets: records of another package that are sites SkeekS AI may manage (platform-plan crm/ai-quick-sites.md,
 * section 3; step З7-1). Kinds are listed in params `cmsAiTargets.kinds` — code => class or a config array
 * (ProjectTargets::kinds()), `false` takes one away. The code is stored, so it never changes. This package has none of its own
 * and knows nothing of hosting.
 *
 * A link (LinkKind) gives no access, a target does: whoever is in the project and has the right to the record works with the
 * site through a short key of that site. Every method names the employee: the worker asks too, and it has no signed-in user.
 */
abstract class TargetKind extends BaseObject
{
    public const READY = 'ready';
    public const CLOSED = 'closed';

    /** Set by the registry. */
    public string $code = '';
    /** «Быстрый сайт». */
    public string $title = '';
    /** The longest life of a key, seconds. */
    public int $maxSeconds = 14400;
    /** The kind judges scripts of pages (`scripts` of an action, `text` of a .js file): without it no assistant is offered to write one. */
    public bool $scripts = false;

    /**
     * The record for the employee now, by the CRM's own data: called for every opened chat and before every write, so no
     * requests to other machines. Null — there is no such record or he has no right to it (the two are not told apart).
     *
     *   name     what people call the site
     *   url      its address for people, https://…
     *   address  the origin its REST API answers on: the technical address on the platform's domain, never the client's own
     *   card     the record's card in the CRM, or null
     *   state    READY, or CLOSED: being made, switched off, broken, being deleted
     *   status   the state in a word: «Работает», «Создаётся», «Отключён»
     *   reason   why it is closed, a sentence for the employee; null when ready
     *   development  optional, true — the site is being made and is nobody's yet: an employee in «Подтверждать за меня» is asked nothing (Approval)
     *
     * @return array{name:string,url:string,address:string,card:?string,state:string,status:string,reason:?string,development?:bool}|null
     */
    abstract public function describe(int $id, int $user): ?array;

    /**
     * The site as its client will see it, whoever asks: `url` — for people, `reason` — why it cannot be shown to him now, a sentence for the employee; null — it can.
     * $ask — also open the site and see that it answers (a few seconds), otherwise by the CRM's own data only. SiteHandovers asks before the link is given to the client.
     *
     * @return array{url:string,reason:?string}
     */
    public function open(int $id, bool $ask = false): array
    {
        return ['url' => '', 'reason' => 'Сайты этого вида клиенту отсюда не передают.'];
    }

    /** The client has got the link to the site for the first time (SiteLife): it is nobody's no more, `development` of describe() is over. */
    public function given(int $id): void
    {
    }

    /**
     * What will be gone with the site, for the window of its removal (SiteRemoval): `what` — lines of a list, `reason` — why it cannot be removed now. Null — the employee has no
     * right to remove it, or sites of this kind are not removed from here.
     *
     * @return array{what:string[],reason:?string}|null
     */
    public function removal(int $id, int $user): ?array
    {
        return null;
    }

    /**
     * Removes the site for good, itself or by a job. $end — the end of its service the employee has decided by: right before anything is removed the kind looks at the service again and
     * removes nothing if it is another or has not come. \RuntimeException with words for the employee — refused.
     */
    public function remove(int $id, int $user, int $end): void
    {
        throw new \RuntimeException('Сайты этого вида отсюда не удаляют.');
    }

    /**
     * The same as describe() for a client's SkeekS AI service (cms_deal, its number): the record when it belongs to that very client —
     * the company or the person of the service. Whether the studio has opened it to the service is not asked here (Clients::openSite), so
     * is no right of an employee. `card` is not shown to clients. Null — no such record, another client's, or the kind is not for clients.
     */
    public function describeFor(int $id, int $deal): ?array
    {
        return null;
    }

    /** Numbers of the records that belong to the client of this service, for the choice of an employee (Clients::openSite). @return int[] */
    public function ofClient(int $deal): array
    {
        return [];
    }

    /**
     * A new key of the site for $seconds (at most $maxSeconds): content of this one site only. $ref — our name of the key; the
     * kind keeps it with the key, for revoke(). Must answer within a minute. TargetClosed — the site refused and issued
     * nothing; any other exception — not known whether a key was made (it is withdrawn by $ref, then asked for anew).
     *
     * @return array{key:string,expires_at:int}
     */
    abstract public function issue(int $id, int $seconds, string $ref): array;

    /**
     * Withdraws every key issued under $ref. Repeated and unknown ones, a site that is gone — all are a success; an exception
     * means «not known» and the call is repeated. Must answer within a minute.
     */
    abstract public function revoke(int $id, string $ref): void;

    /**
     * May the assistant do this in the mode «Подтверждать за меня» by itself (RunActions)? The list of what is allowed lives
     * here, beside the rights: whatever is not in it — an unknown tool, field or value — is `ask`. A kind without a list always asks.
     *
     *   $action   tool; args — what would be sent; now — the record as it is (null — there is none or it was not read); parent —
     *             what a new record is made in; file — [name, size, text?] of an upload, its bytes are not in args; scripts — [src, text] of every script named in the text of a page
     *   $context  url, address — of the site; made — records made in this chat, `<object>:<number>`; development — true: nothing
     *             may be asked, `do` or `no` only, an `ask` is taken for `no`
     *
     * decision — do, ask (reason for the employee) or no (reason for the assistant, nothing will be done); title — what it is,
     * in words of a person; object — the type of the record; patch — arguments to put over the sent ones (`attributes` and
     * `config` are merged by key); notice — what the assistant should know about the result.
     *
     * @return array{decision:string,reason?:string,title?:string,object?:string,patch?:array,notice?:string}
     */
    public function judge(array $action, array $context): array
    {
        return ['decision' => 'ask', 'reason' => 'На этом сайте каждое изменение подтверждает сотрудник.'];
    }

    // ---------- choosing and cards; a kind without them is attached by its number only ----------

    /**
     * Is the record still there, whoever asks: false makes the target of a project a deleted site, which any member may take
     * away and the daily check does (ProjectTargets::sweep). When it cannot be told — an exception.
     */
    public function exists(int $id): bool
    {
        return true;
    }

    /** May the employee choose sites of this kind for his projects at all: whether the window offers the choice. */
    public function offered(int $user): bool
    {
        return false;
    }

    /**
     * Records open to the employee by a word of the search, the empty word — the latest ones; $except — numbers that have a
     * project already.
     *
     * @param int[] $except
     * @return array<int,string> number => name
     */
    public function search(string $q, int $limit, int $user, array $except = []): array
    {
        return [];
    }

    // ---------- a new site for a client (SiteOrders); a kind without them is only chosen ----------

    /** May the employee make a site of this kind: `domain` — what follows the code in its address; null — no. */
    public function makes(int $user): ?array
    {
        return null;
    }

    /** A free code of an address like the name. */
    public function codeFor(string $name): string
    {
        return '';
    }

    /**
     * A new site of the client, its number; it may be still being made. Whose it is, is written down at once. \RuntimeException with words for the employee —
     * refused, nothing is made. `price` — of a period of the service that is made together with the site; without it the service has none.
     *
     * @param array{company?:int,user?:int,price?:float} $owner
     */
    public function make(string $code, array $owner, int $user): int
    {
        throw new \RuntimeException('Создать сайт этого вида здесь нельзя.');
    }

    /** The site of this client with this code: whether make() had been done before the process was cut short. @param array{company?:int,user?:int} $owner */
    public function made(string $code, array $owner): ?int
    {
        return null;
    }

    /** Sites of the client open to the employee. @param array{company?:int,user?:int} $owner @return array<int,string> number => name */
    public function forOwner(array $owner, int $user): array
    {
        return [];
    }

    /** Records a project made for this site is linked to: [[code of LinkKind, number], …]. Closed ones are skipped by the caller. */
    public function links(int $id): array
    {
        return [];
    }

    /** The number of the record when $model is one of this kind (the card asks), else null. */
    public function numberOf(object $model): ?int
    {
        return null;
    }
}
