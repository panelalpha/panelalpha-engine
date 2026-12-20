<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Database;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A WordPress database import copied the whole dump through sed whenever the word DEFINER appeared anywhere in it, a
 * comment or a row included, so a valid 42 MB dump failed near the disk limit. Only a dump with a line the DEFINER
 * removal changes is copied.
 */
class DatabaseDefinerCopyTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/database-definer-copy-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->remove($this->tmp);
        Mockery::close();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function dumpsWithoutClauses(): iterable
    {
        yield 'the word in a leading comment' => ["-- Dump with no DEFINER clause\nCREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\n"];
        yield 'a clause written in row data' => ["INSERT INTO t VALUES ('DEFINER=`root`@`localhost`');\n"];
        yield 'SQL SECURITY DEFINER with no clause' => ["/*!50013 SQL SECURITY DEFINER */\n"];
    }

    #[DataProvider('dumpsWithoutClauses')]
    public function test_a_dump_without_a_definer_clause_is_read_where_it_is_without_a_copy(string $dump): void
    {
        $file = $this->tmp.'/dump.sql';
        file_put_contents($file, $dump);
        $inode = fileinode($file);

        $run = $this->runRemoveDefinerCode($file);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertSame((string) $inode, $run->getOutput(), 'the import reads the uploaded file itself');
    }

    /** @return iterable<string, array{string}> */
    public static function dumpsWithClauses(): iterable
    {
        yield 'a view' => ["/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n"];
        yield 'a procedure' => ["CREATE DEFINER=`root`@`localhost` PROCEDURE `p`()\n"];
        yield 'a trigger quoted with single quotes' => ["/*!50003 CREATE*/ /*!50017 DEFINER='u'@'h'*/ /*!50003 TRIGGER t */;;\n"];
    }

    #[DataProvider('dumpsWithClauses')]
    public function test_a_dump_with_a_definer_clause_is_still_read_from_a_stripped_copy(string $dump): void
    {
        $file = $this->tmp.'/dump.sql';
        file_put_contents($file, $dump);
        $inode = fileinode($file);

        $run = $this->runRemoveDefinerCode($file);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertNotSame((string) $inode, $run->getOutput(), 'the import reads a stripped copy under the name');
        $this->assertSame($dump, file_get_contents($file), 'the upload is put back afterwards');
    }

    /** The import's --exec code as WP-CLI evaluates it, then the inode of the file `db import` reads in the same run. */
    private function runRemoveDefinerCode(string $file): Process
    {
        $sequence = [];
        $this->database($sequence)->import($file);
        $code = substr($sequence[0][3], strlen('--exec='));
        $runner = 'class WP_CLI { public static function error(string $m): void { fwrite(STDERR, "Error: $m\n"); exit(1); } }';
        $read = ' clearstatcache(); echo fileinode('.var_export($file, true).');';
        $process = new Process([PHP_BINARY, '-r', $runner.$code.$read]);
        $process->run();

        return $process;
    }

    /** @param  list<list<string>>  $sequence */
    private function database(array &$sequence): Database
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn($this->tmp);
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(function (array $args) use (&$sequence): array {
            $sequence[] = $args;

            return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        $user->shouldReceive('project')->andReturn($project);
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return new Database(WpCli::for($user));
    }
}
