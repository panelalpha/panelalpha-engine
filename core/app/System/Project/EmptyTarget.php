<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\SourceAttacher;
use App\Models\Domain;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\Migration\ProjectDocroot;
use App\System\Projects;
use Closure;

/**
 * A project a copy of another may fill: nothing was deployed into it yet. A PHP hosting project's every docroot holds
 * nothing but the placeholder index.html; a container project has no source and has never run an application.
 */
final class EmptyTarget
{
    /** @var Closure(User, Domain, string): bool */
    private Closure $docrootIsEmpty;

    /** @param  (Closure(User, Domain, string): bool)|null  $docrootIsEmpty  whether a docroot holds only the placeholder; tests replace it */
    public function __construct(?Closure $docrootIsEmpty = null)
    {
        $this->docrootIsEmpty = $docrootIsEmpty ?? (new ProjectDocroot)->holdsOnlyPlaceholder(...);
    }

    /**
     * $fillingFrom names the project a fill already accepted copies from, whose source the target records meanwhile.
     *
     * @throws ProblemException 409 `project_not_eligible` or `project_not_empty`, naming `source.type`
     */
    public function assert(User $target, ?string $fillingFrom = null): void
    {
        $this->assertEligible($target);
        Projects::isDind($target)
            ? $this->assertNoApplication($target, $fillingFrom)
            : $this->assertOnlyPlaceholders($target);
    }

    private function assertEligible(User $target): void
    {
        if ($target->status === 'pending') {
            throw self::notEligible("Project '{$target->username}' is still being created.");
        }
        if ($target->isStaging()) {
            throw self::notEligible("Project '{$target->username}' is a staging project; it is filled by its own staging copy.");
        }
        if ($target->getMainDomain() === null) {
            throw self::notEligible("Project '{$target->username}' has no main domain to serve the copy on.");
        }
    }

    private function assertNoApplication(User $target, ?string $fillingFrom): void
    {
        if ($target->hasGitProject() || self::recordsOtherSource($target, $fillingFrom)) {
            throw self::notEmpty("Project '{$target->username}' already has a source to deploy from.");
        }
        if (SourceAttacher::producedAnApplication($target) || $target->project()->hasUserApp()) {
            throw self::notEmpty("Project '{$target->username}' already runs an application.");
        }
    }

    private static function recordsOtherSource(User $target, ?string $fillingFrom): bool
    {
        $source = $target->getDetails()['source'] ?? null;
        if (! is_array($source)) {
            return false;
        }

        return $fillingFrom === null
            || ($source['type'] ?? null) !== CreateShape::SOURCE_PROJECT
            || ($source['from'] ?? null) !== $fillingFrom;
    }

    private function assertOnlyPlaceholders(User $target): void
    {
        foreach (Domain::query()->where('user_id', $target->id)->get() as $domain) {
            if (! ($this->docrootIsEmpty)($target, $domain, '')) {
                throw self::notEmpty(self::holdsASite($target, $domain));
            }
        }
    }

    private static function holdsASite(User $target, Domain $domain): string
    {
        return "Project '{$target->username}' already holds a site: the document root of {$domain->domain} has more "
            .'than the placeholder index.html.';
    }

    private static function notEligible(string $message): ProblemException
    {
        return ProblemException::conflict('source.type', 'project_not_eligible', $message);
    }

    private static function notEmpty(string $message): ProblemException
    {
        return ProblemException::conflict('source.type', 'project_not_empty', $message);
    }
}
