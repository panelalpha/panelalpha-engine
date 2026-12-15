<?php

namespace Tests\Support;

use App\System\Project\Dind;
use App\System\Project\Dind\Source\GitRepository;

/**
 * @internal
 */
final class TestableGitRepository extends GitRepository
{
    use FakeGitExecution;

    /** @var list<int> what the connect probe answers: indexes of the URLs that did not answer */
    public array $unanswered = [];

    /** @var list<list<string>> the URLs each connect probe was asked about */
    public array $probed = [];

    /**
     * @param (callable(list<string>, ?string, int): string)|FakeGitRunner $execute
     */
    public function __construct(
        Dind $project,
        $execute,
        ?string $relativePath = null,
        ?string $absolutePathOverride = null,
    ) {
        parent::__construct($project, $relativePath);
        $this->execute = $execute;
        if ($absolutePathOverride !== null) {
            $this->absolutePath = $absolutePathOverride;
        }
    }

    /** No container to probe from: the answer is the one the test set. */
    protected function unansweredUrls(array $urls): array
    {
        if ($urls !== []) {
            $this->probed[] = $urls;
        }

        return array_values(array_filter($this->unanswered, static fn (int $index): bool => isset($urls[$index])));
    }
}
