<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Health\CheckException;
use App\Lib\Deploy\Health\CheckRegistry;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;

/**
 * A repository's `.panelalpha/checks/` is read as www-data, which sees every account's home: its directory, each group
 * and each check file is read only inside, and a link out is refused by name, never parsed.
 */
class RepositoryChecksInsideTest extends TestCase
{
    use OutsideTheProject;

    private const SECRET = 'bob-git-secret';

    protected function setUp(): void
    {
        parent::setUp();
        CheckRegistry::flush();
        $this->makeTree();
        mkdir($this->outside.'/.git/checks/g', 0777, true);
        file_put_contents($this->outside.'/.git/config', "[remote \"origin\"]\n\turl = https://bob:".self::SECRET."@git.example/bob.git\n");
        file_put_contents($this->outside.'/.git/checks/g/x.yaml', $this->check('x'));
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        CheckRegistry::flush();
        parent::tearDown();
    }

    public function test_a_checks_directory_linked_out_of_the_project_is_none(): void
    {
        $this->dirInProject('.panelalpha');
        $this->linkInProject('.panelalpha/checks', $this->outside.'/.git/checks');

        $this->assertNull(SourceRecipes::checksDirectory($this->project.'/.panelalpha'));
    }

    public function test_a_check_file_linked_out_is_refused_by_name_without_its_contents(): void
    {
        $this->linkInProject('.panelalpha/checks/g/x.yaml', $this->outside.'/.git/config');

        $message = $this->refusal();

        $this->assertSame('recipe g/x.yaml: a link out of the checks directory is not followed', $message);
        $this->assertStringNotContainsString(self::SECRET, $message);
    }

    public function test_a_group_linked_out_is_refused(): void
    {
        $this->dirInProject('.panelalpha/checks');
        $this->linkInProject('.panelalpha/checks/g', $this->outside.'/.git/checks/g');

        $this->assertSame('recipe g: a link out of the checks directory is not followed', $this->refusal());
    }

    public function test_a_link_that_stays_in_the_checks_directory_is_followed(): void
    {
        $this->inProject('.panelalpha/checks/shared/x.yaml', $this->check('x'));
        $this->linkInProject('.panelalpha/checks/g', 'shared');
        $this->linkInProject('.panelalpha/checks/h/x.yaml', '../shared/x.yaml');

        $groups = CheckRegistry::allWithDirectory(SourceRecipes::checksDirectory($this->project.'/.panelalpha'));

        $this->assertSame(['g/x'], array_map(static fn ($c): string => $c->reference(), $groups['g']));
        $this->assertSame(['h/x'], array_map(static fn ($c): string => $c->reference(), $groups['h']));
    }

    private function refusal(): string
    {
        $checks = SourceRecipes::checksDirectory($this->project.'/.panelalpha');
        $this->assertNotNull($checks);

        try {
            CheckRegistry::allWithDirectory($checks);
        } catch (CheckException $e) {
            return $e->getMessage();
        }
        $this->fail('The link out was read.');
    }

    private function check(string $id): string
    {
        return "id: {$id}\nexpect:\n  status: [200]\nmessage: 'Not a 200.'\n";
    }
}
