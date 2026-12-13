<?php

namespace Tests\Integration;

use App\Exceptions\ProblemException;
use App\Lib\Project\ProjectRebuild;
use App\Models\User;
use Tests\TestCase;

/**
 * An archive deployed into a project that deploys from git is refused up
 * front, before ~/project is touched, with what to do instead.
 */
class ArchiveOnGitProjectTest extends TestCase
{
    private function refuse(User $user): void
    {
        ProjectRebuild::refuseArchiveOnGitProject($user);
    }

    private function user(?string $repo): User
    {
        $user = new User();
        $user->username = 'arch' . bin2hex(random_bytes(3));
        $user->setDetails(['template' => 'dind', 'git_repo' => $repo]);

        return $user;
    }

    public function test_a_git_project_is_refused_with_a_code_and_the_way_out(): void
    {
        try {
            $this->refuse($this->user('https://x-access-token:secret@github.com/dokuwiki/dokuwiki'));
            $this->fail('an archive into a git project must be refused');
        } catch (ProblemException $e) {
            $problem = $e->problems[0];
            $this->assertSame('zip_path', $problem['field']);
            $this->assertSame('archive_on_git_project', $problem['code']);
            $this->assertStringContainsString('created without a repository', $problem['message']);
            $this->assertStringNotContainsString('secret', $problem['git_repo']);
        }
    }

    /** A DinD project created empty and connected with git/connect has no git_repo, and is still a git project. */
    public function test_a_project_connected_with_git_connect_is_refused_too(): void
    {
        $user = $this->user(null);
        $user->setDetails(['template' => 'dind', 'site_git' => ['project' => [
            'repo_url' => 'https://x-access-token:secret@github.com/octocat/Spoon-Knife.git',
            'branch' => 'main',
        ]]]);

        try {
            $this->refuse($user);
            $this->fail('an archive into a git-connected project must be refused');
        } catch (ProblemException $e) {
            $problem = $e->problems[0];
            $this->assertSame('archive_on_git_project', $problem['code']);
            $this->assertStringContainsString('disconnect git from ~/project', $problem['message']);
            $this->assertStringNotContainsString('secret', $problem['git_repo']);
        }
    }

    public function test_a_project_without_a_repository_takes_archives(): void
    {
        $this->refuse($this->user(null));
        $this->refuse($this->user(''));
        $this->addToAssertionCount(1);
    }

    public function test_both_archive_entry_points_ask_before_touching_anything(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../core/app/Http/Controllers/UserController.php');

        foreach (['public function deployArchive(', 'public function rebuild(string $username'] as $entry) {
            $body = substr($source, (int) strpos($source, $entry));
            $body = substr($body, 0, (int) strpos($body, '$this->startRedeploy('));
            $refuse = strpos($body, 'ProjectRebuild::refuseArchiveOnGitProject($user)');
            $work = strpos($body, 'ProjectRebuild::sentEnvVars(');

            $this->assertNotFalse($refuse, "{$entry} does not refuse an archive into a git project");
            $this->assertNotFalse($work, "{$entry} no longer applies env_vars before it queues");
            $this->assertLessThan($work, $refuse, "{$entry} refuses only after it has started work");
        }
    }
}
