<?php

namespace Tests\Integration\System\Project\Backup;

use App\System\Project\Backup\TarEntries;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The inodes a backup item takes once unpacked, counted from its tar stream as tar lists it: a hard link shares its
 * target's inode, and the headers that carry a long name are not entries of their own.
 */
class TarEntriesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-tar-entries-'.bin2hex(random_bytes(6));
        $long = str_repeat('n', 150);
        mkdir($this->dir.'/home/public_html/'.$long, 0700, true);
        file_put_contents($this->dir.'/home/public_html/index.php', '<?php');
        file_put_contents($this->dir.'/home/public_html/'.$long.'/'.$long.'.php', '<?php');
        file_put_contents($this->dir.'/home/big.bin', random_bytes(3 * 1024 * 1024 + 5));
        link($this->dir.'/home/public_html/index.php', $this->dir.'/home/public_html/hard.php');
        symlink('index.php', $this->dir.'/home/public_html/link.php');
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    /** @return iterable<string, array{list<string>}> */
    public static function formats(): iterable
    {
        yield 'pax, gzipped' => [['--format=pax', '-czf']];
        yield 'GNU, gzipped' => [['--format=gnu', '-czf']];
        yield 'plain tar' => [['--format=gnu', '-cf']];
    }

    /**
     * ., public_html, the long folder, its file, index.php, link.php and big.bin; hard.php is index.php.
     *
     * @param  list<string>  $create
     */
    #[DataProvider('formats')]
    public function test_every_file_folder_and_link_counts_once_and_a_hard_link_not_at_all(array $create): void
    {
        $archive = $this->dir.'/home.tar';
        (new Process(['tar', ...$create, $archive, '-C', $this->dir.'/home', '.']))->mustRun();

        $this->assertSame(7, TarEntries::count($archive));
    }

    public function test_counting_stops_once_past_the_most_asked_for(): void
    {
        $archive = $this->dir.'/home.tar.gz';
        (new Process(['tar', '-czf', $archive, '-C', $this->dir.'/home', '.']))->mustRun();

        $this->assertSame(3, TarEntries::count($archive, 2));
    }
}
