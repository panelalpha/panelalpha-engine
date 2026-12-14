<?php

namespace Tests\Integration\Files;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\Models\User;
use App\System;
use Symfony\Component\Process\Process;
use Tests\Support\BrokerScripts;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A domain delete keeps its `/<domain>` folder and tells the user to remove it with the file tools. The home is root's,
 * so the account alone cannot remove a folder directly in it.
 */
class FileRemoveLeftDomainFolderTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->tmpRoot = sys_get_temp_dir().'/pa-file-remove-left-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/home/alice/public_html', 0777, true);
        mkdir($this->tmpRoot.'/home/alice/alice.test/public_html', 0777, true);

        $this->user = $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001], 'alice.test');
        $this->makeMainDomain($this->user, 'alice.test');

        $this->app->instance(System::class, $this->fakeSystem($this->tmpRoot));
        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_the_folder_a_deleted_domain_left_can_be_removed(): void
    {
        $kept = $this->addAndDeleteDomain('shop.test');
        $this->assertContains('/shop.test', $kept);

        $this->deleteJson('/api/projects/alice/files/remove?path=/shop.test&recursive=1')->assertOk();

        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/shop.test');
    }

    public function test_the_main_document_root_is_still_refused(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=/public_html&recursive=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable');

        $this->assertDirectoryExists($this->tmpRoot.'/home/alice/public_html');
    }

    public function test_the_folder_of_the_main_domain_is_still_refused(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=/alice.test&recursive=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable');

        $this->assertDirectoryExists($this->tmpRoot.'/home/alice/alice.test/public_html');
    }

    public function test_the_folder_of_a_domain_still_there_is_still_refused(): void
    {
        $this->addDomain('blog.test');

        $this->deleteJson('/api/projects/alice/files/remove?path=/blog.test&recursive=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable');

        $this->assertDirectoryExists($this->tmpRoot.'/home/alice/blog.test/public_html');
    }

    public function test_a_folder_another_domain_serves_from_is_still_refused(): void
    {
        $this->addAndDeleteDomain('old.test');
        $this->addDomain('new.test', '/old.test/public_html');

        $this->deleteJson('/api/projects/alice/files/remove?path=/old.test&recursive=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable');

        $this->assertDirectoryExists($this->tmpRoot.'/home/alice/old.test/public_html');
    }

    /** @return list<string> what the delete keeps */
    private function addAndDeleteDomain(string $name): array
    {
        $domain = $this->addDomain($name);
        file_put_contents($this->tmpRoot."/home/alice/{$name}/public_html/index.php", '<?php echo 1;');
        $kept = $domain->directoriesKeptOnDelete();
        $domain->delete();

        return $kept;
    }

    private function addDomain(string $name, ?string $documentRoot = null): Domain
    {
        @mkdir($this->tmpRoot."/home/alice/{$name}/public_html", 0777, true);
        $domain = Domain::create([
            'user_id' => $this->user->id,
            'domain' => $name,
            'type' => 'addon',
            'details' => $documentRoot === null ? [] : ['document_root' => $documentRoot],
        ]);
        $this->assertInstanceOf(Domain::class, $domain);

        return $domain;
    }

    private function fakeSystem(string $root): System
    {
        return new class($root) extends System
        {
            public function __construct(private string $root) {}

            public function engineDirPath(): string
            {
                return $this->root.'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            /** As the broker would, as this process; the account's remove answers as it does directly in the root-owned home. */
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = LocalRoot::plain((array) $cmd);
                if (in_array(BrokerScripts::removeEntry(), $argv, true)) {
                    $path = rtrim((string) end($argv), '/');
                    $argv = dirname($path) === $this->root.'/home/alice'
                        ? ['sh', '-c', 'printf %s "$0"; exit 6', dirname($path)]
                        : ['rm', '-rf', '--', $path];
                }
                $process = new Process($argv);
                $process->run();

                return $process;
            }
        };
    }
}
