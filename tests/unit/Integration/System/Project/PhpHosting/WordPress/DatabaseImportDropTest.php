<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Database;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\WpCli;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\DroppedDatabases;
use Illuminate\Database\Eloquent\Collection;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * `wp db import` runs as the install's MySQL user, which holds DROP on its database: a dump that drops it fails the
 * import, and the database is made again, empty, as the MySQL import route does.
 */
class DatabaseImportDropTest extends TestCase
{
    /** @var list<string> databases on the server */
    public array $server = ['alice_wp', 'alice_logs'];

    /** @var list<string> */
    public array $created = [];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_dump_that_drops_the_sites_database_fails_and_the_database_is_made_again(): void
    {
        $op = $this->database(dropsOnImport: ['alice_wp']);

        try {
            $op->import('/home/alice/drop.sql');
            $this->fail('an import that dropped its database answered success');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('the dump dropped alice_wp (DROP DATABASE)', $e->getMessage());
        }

        $this->assertSame(['alice_wp'], $this->created);
    }

    public function test_an_import_that_drops_nothing_succeeds_as_before(): void
    {
        $body = $this->database(dropsOnImport: [])->import('/home/alice/dump.sql');

        $this->assertSame("Success: Imported from '/home/alice/dump.sql'.", $body['message']);
        $this->assertSame([], $this->created);
    }

    public function test_a_listed_database_that_was_already_missing_is_not_made_by_the_import(): void
    {
        $this->server = ['alice_wp'];

        $this->database(dropsOnImport: [])->import('/home/alice/dump.sql');

        $this->assertSame([], $this->created);
    }

    public function test_a_project_without_databases_imports_without_asking_the_server(): void
    {
        $this->server = [];

        $body = $this->database(dropsOnImport: [], databases: [], unreachable: true)->import('/home/alice/dump.sql');

        $this->assertSame("Success: Imported from '/home/alice/dump.sql'.", $body['message']);
    }

    public function test_a_project_without_a_main_domain_is_refused_before_the_server_is_asked(): void
    {
        try {
            $this->database(dropsOnImport: [], mainDomain: false, unreachable: true)->import('/home/alice/dump.sql');
            $this->fail('a project without a main domain was imported into');
        } catch (\RuntimeException $e) {
            $this->assertSame("Project 'alice' has no main domain.", $e->getMessage());
        }
    }

    /**
     * @param  list<string>  $dropsOnImport
     * @param  list<string>  $databases  the databases the engine lists for the project
     * @param  bool  $unreachable  whether asking the MySQL server fails
     */
    private function database(
        array $dropsOnImport,
        array $databases = ['alice_wp', 'alice_logs'],
        bool $mainDomain = true,
        bool $unreachable = false,
    ): Database {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setRelation('mysqlDatabases', new Collection(array_map(
            static fn (string $name): MysqlDatabase => new MysqlDatabase(['database' => $name]),
            $databases,
        )));
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(function (array $args) use ($dropsOnImport): array {
            $this->server = array_values(array_diff($this->server, $dropsOnImport));

            return ['exit_code' => 0, 'stdout' => "Success: Imported from '{$args[2]}'.\n", 'stderr' => ''];
        });
        $user->shouldReceive('project')->andReturn($project);
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($mainDomain ? $domain : null);

        return new Database(WpCli::for($user), new DroppedDatabases($this->mysql($unreachable), $user));
    }

    private function mysql(bool $unreachable): Mysql
    {
        return new class($this, $unreachable) extends Mysql
        {
            public function __construct(private readonly DatabaseImportDropTest $test, private readonly bool $unreachable)
            {
                parent::__construct();
            }

            public function databases(): Databases
            {
                if ($this->unreachable) {
                    throw new \RuntimeException('the MySQL server was asked');
                }

                return new class($this->test) extends Databases
                {
                    public function __construct(private readonly DatabaseImportDropTest $test) {}

                    public function databaseExists(string $name): bool
                    {
                        return in_array($name, $this->test->server, true);
                    }

                    public function createDatabase(string $name): void
                    {
                        $this->test->created[] = $name;
                        $this->test->server[] = $name;
                    }
                };
            }
        };
    }
}
