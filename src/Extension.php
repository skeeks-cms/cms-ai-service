<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use yii\base\BaseObject;

/**
 * What another package adds to SkeekS AI (README, «Расширения»): operations of the interface for a site of its own, blocks above the list of the section «SkeekS AI», an
 * application of the sign-in server, its say in what is asked and what is closed. The package names its class in params of its config, as with kinds of sites and links:
 *
 *     'params' => ['cmsAiExtensions' => ['kinds' => ['my_package' => MyExtension::class]]]
 *
 * This package knows nothing of who has extended it: every answer here is the one of an installation without extensions, and a question is put to all of them.
 * Blocks in the cards of the CRM, jobs, notifications and things to send are not here: a package gives them to their own owners (CrmCardBlocksWidget, jobRegistry,
 * notifications, communication).
 */
abstract class Extension extends BaseObject
{
    /** The key in params, set by the registry. */
    public string $code = '';

    /** Who may call an operation: the site itself by its secret, a signed-in person, a person in a profile of his. */
    public const SITE = 'site';
    public const PERSON = 'person';
    public const PROFILE = 'profile';

    /** @return array<string,self> */
    final public static function all(): array
    {
        return ProjectLinks::registry('cmsAiExtensions', self::class);
    }

    /**
     * Operations of the interface `skeeks-ai` (ClientApiController), name => [GET or POST, SITE, PERSON or PROFILE, callable].
     *
     *   SITE    fn(?string $authorization, callable $body, callable $file): array — nobody is signed in and nothing is checked yet: the extension checks the secret itself,
     *           and only then asks for the body. $file() — [JSON beside the file, UploadedFile], null — there is no file; POST only.
     *   others  fn(array $data): array — the person and the profile are checked, $data — the body or the query.
     *
     * @return array<string,array{0:string,1:string,2:callable}>
     */
    public function operations(): array
    {
        return [];
    }

    /**
     * Operations of the window of an employee (skeeks/cms-ai, PanelController), «GET projects/<op>», «POST projects/<op>», «POST api/<op>» => fn(array $data): array.
     * The right to SkeekS AI is checked by the caller, every other one — by the operation.
     *
     * @return array<string,callable>
     */
    public function panel(): array
    {
        return [];
    }

    /** The rows of a card block of this extension the window reads anew after a change, by its mark `data-sx-ai-card`; null — the mark is not of this extension. */
    public function cardRows(string $mark): ?string
    {
        return null;
    }

    /**
     * Applications of the sign-in server whose keys open the interface, number => [name, operations — the only ones its keys open]. The words of its consent screen are
     * given by the config of the package (`oauth2Server.ownApps`, ClientSite::ownApp).
     *
     * @return array<string,array{name:string,operations:string[]}>
     */
    public function apps(): array
    {
        return [];
    }

    /** HTML above the list of the section «SkeekS AI»; the rights are the extension's to check. */
    public function sections(): string
    {
        return '';
    }

    /** Actions of the section «SkeekS AI» the blocks need: id => config. @return array<string,array> */
    public function sectionActions(): array
    {
        return [];
    }

    /** Has the site, `kind:number`, been given to its client: then it is no more «в разработке» and every change of it is asked for (Approval). */
    public function handed(string $record): bool
    {
        return false;
    }

    /** Is the CRM closed to the assistant in this project: somebody else's words are in it (RunCredentials). */
    public function closesCrm(int $project): bool
    {
        return false;
    }

    /** What the extension has spent since the day (Y-m-d, days of the CRM) on the connection that also answers it without runs, dollars; null — nothing to tell (EngineCheck::money). */
    public function spent(string $day): ?float
    {
        return null;
    }

    /** A special work projects may be under: how it is gathered, who pays for it, what it runs on (RunWork). One for an installation: the first given is taken. */
    public function work(): ?RunWork
    {
        return null;
    }

    // ---------- questions to all ----------

    /** Does any extension say yes. */
    final public static function any(string $question, ...$of): bool
    {
        foreach (self::all() as $extension) {
            if ($extension->$question(...$of) === true) {
                return true;
            }
        }
        return false;
    }

    /** The first answer that is not null. */
    final public static function first(string $question, ...$of)
    {
        foreach (self::all() as $extension) {
            if (($answer = $extension->$question(...$of)) !== null) {
                return $answer;
            }
        }
        return null;
    }

    /** Lists of all of them in one; a name taken by the first stays his. */
    final public static function merged(string $question): array
    {
        $result = [];
        foreach (self::all() as $extension) {
            $result += $extension->$question();
        }
        return $result;
    }
}
