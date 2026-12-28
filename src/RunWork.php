<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\base\BaseObject;
use yii\web\BadRequestHttpException;

/**
 * A special work a project may be under (README, «Особая работа в проекте»): one that is ordered by a button and not only by words, is gathered and shown in the chat, may be paid
 * by somebody else, run on another engine and take longer. What it is, another package knows: it gives its class by Extension::work(). This class is the answer of an
 * installation without one — every run is an ordinary order: on the engine of its chat, for the time of its project, from the units of its account.
 *
 * Who pays is decided when a run is accepted and is kept with it: cms_ai_run.free (a word of the extension, null — the person or the service as ever) and the account
 * of the run. ChatApi asks, the extension answers, in the same transaction and under the same locks (the chat, then the account).
 */
class RunWork extends BaseObject
{
    final public static function get(): self
    {
        return Extension::first('work') ?? new self();
    }

    // ---------- the chat ----------

    /** What has been gathered for the work, for the card in the chat (`brief` of ChatApi::chat); null — nothing. */
    public function view(array $chat): ?array
    {
        return null;
    }

    /** Is the message an order of the work whose every step is asked for and which is not over: then the rest of it may be confirmed at once (ChatApi::confirm). */
    public function steps(int $message, int $project): bool
    {
        return false;
    }

    // ---------- who pays and what it runs on ----------

    /** Before the transaction that accepts a message: will somebody else pay for it. $order — it is an order of the work by its button. */
    public function covers(int $project, ?int $space, bool $order): bool
    {
        return false;
    }

    /** An order of the work is accepted: the word for cms_ai_run.free, null — it is paid as ever. Inside the transaction that writes the run. */
    public function begin(int $project, ?int $space): ?string
    {
        return null;
    }

    /** The same for an ordinary message. */
    public function talk(int $project, ?int $space): ?string
    {
        return null;
    }

    /** The same for a confirmed step of $message. */
    public function inherited(int $message, ?array $confirmation): ?string
    {
        return null;
    }

    /** The account that pays for runs with such a word. */
    public function account(): ?int
    {
        return null;
    }

    /** The engine orders of the work run on: [engine, model, effort]; null — that of the chat. */
    public function engine(): ?array
    {
        return null;
    }

    /** Why that engine cannot be started now, in words for the person; null — it can. */
    public function delay(array $engine): ?string
    {
        return null;
    }

    /** The engine an order of the work has been begun on, by its message: its confirmed steps go on with the same; null — no such order. */
    public function engineOf(int $message): ?array
    {
        return null;
    }

    /** Is it a run nothing may be added to: words of the person wait for a run of their own. Asked by `free` alone. */
    public function whole(array $run): bool
    {
        return false;
    }

    /** What the person is told when the limit of the connection has stopped such a run (whole()); $until — when it is renewed, if known. */
    public function later(?int $until): string
    {
        return '';
    }

    /**
     * The run is closing, before the debit (ChatApi::finish). $made — files or a proposal in its answer.
     *
     * @return array the run with the account it is to be debited from
     */
    public function settle(array $run, bool $made, ?array $pending): array
    {
        return $run;
    }

    /** What the entry in the journal of units is for; null — nothing special. */
    public function comment(array $run): ?string
    {
        return null;
    }

    // ---------- the run ----------

    /** Seconds the run may take, above the time of the project; 0 — nothing special. $order — paid as an order of the work by its button. */
    public function seconds(array $chat, bool $auto, bool $order): int
    {
        return 0;
    }

    /** The run waits for another one of its sort: [line for the job, seconds it may wait, what the person is told after that]; null — it goes. */
    public function waits(array $run): ?array
    {
        return null;
    }

    /**
     * For the executor (agentStart): `brief` — the work itself, null — an ordinary order; `mode` — which skills it reads and how (Skills); `scripts` — may pages have a
     * script. $data — what the executor says it can, $site — the site of the run (RunTargets::issued).
     *
     * @return array{brief:?array,mode:array,scripts:bool}
     */
    public function start(array $run, array $chat, array $data, ?array $site): array
    {
        return ['brief' => null, 'mode' => [], 'scripts' => false];
    }

    /** For the executor: what a run somebody else pays for may do; null — nothing special. */
    public function limits(array $run, array $chat): ?array
    {
        return null;
    }

    /** A change of the work told by the executor (agentBrief). */
    public function report(array $run, array $chat, array $data): array
    {
        throw new BadRequestHttpException();
    }

    /** What is added to every answer to a word of the executor. */
    public function signals(array $run, array $chat): array
    {
        return [];
    }

    /** «3,1 млн юнитов» for the progress of the run, by the tokens told in the middle of it; null — nothing is told. */
    public function spent(array $run, $usage): ?string
    {
        return null;
    }

    /** May this one change still be made though the run has been stopped (RunActions::begin). */
    public function closing(array $run, array $chat, string $tool, array $args): bool
    {
        return false;
    }

    /** «Вернуть как было» has put back what the answer to $message had changed. */
    public function reverted(int $project, int $message): void
    {
    }

    // ---------- skills and settings ----------

    /** Skills shown in the settings of a project with such a site, as `mode` of start(). */
    public function listed(?string $target): array
    {
        return [];
    }

    /** Skills whose files the run may take, as `mode` of start(). */
    public function skillsOf(array $run, ?string $target): array
    {
        return [];
    }

    /** Fields added to the settings of the project (Projects::settings), for employees. */
    public function settings(int $project): array
    {
        return [];
    }

    /** Settings of its own among $data, checked: what is to be done in the transaction that saves the rest; null — nothing has changed. Rights are its own to check. */
    public function saveSettings(int $project, array $data): ?callable
    {
        return null;
    }

    // ---------- the card of the service, the end ----------

    /** Works of the service that cannot go on at somebody else's expense until an employee allows it: [id, name, attempts]. */
    public function stuck(int $deal): array
    {
        return [];
    }

    /** An employee allows one more try. */
    public function allow(int $deal, int $id): void
    {
        throw new BadRequestHttpException();
    }

    /** The daily cleaning (StorageSync): what it has done, for the summary. @return array<string,int> */
    public function sweep(): array
    {
        return [];
    }

    /** The project is removed for good; inside the transaction. */
    public function forget(int $project): void
    {
    }
}
