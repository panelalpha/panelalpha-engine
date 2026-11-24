<?php

namespace Tests\Integration\WordpressMigration;

use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use ErrorException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

/**
 * Under Laravel a PHP warning is an ErrorException: a failed write must still end in the repack's own message,
 * with the work directory it made removed.
 */
class WordpressMigratorZipWriteFailureTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/wp-migrator-write-failure-'.bin2hex(random_bytes(4));
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp));
        parent::tearDown();
    }

    public function test_an_extract_directory_taken_by_a_file_is_refused_with_the_repack_message(): void
    {
        $this->writeTagZip();
        mkdir($this->tmp.'/work');
        file_put_contents($this->tmp.'/work/extracted', 'x');

        $this->assertRefusal('Could not create extract directory for migrator archive', $this->tmp.'/work');
    }

    public function test_an_entry_that_fails_its_crc_is_refused_and_the_own_work_directory_removed(): void
    {
        $zip = self::storedZip('migrator-1.1.4/wordpress-migrator.php', "<?php\n/* Version: 1.1.4 */\n");
        file_put_contents($this->tmp.'/tag.zip', substr_replace($zip, 'X', 31 + strlen('migrator-1.1.4/wordpress-migrator.php'), 1));
        $before = self::repackDirs();

        $this->assertRefusal('Could not read migrator archive entry', null);
        $this->assertSame($before, self::repackDirs());
    }

    private function assertRefusal(string $message, ?string $workDir): void
    {
        $reporting = error_reporting(E_ALL);
        set_error_handler(self::throwLikeLaravel(...));
        try {
            (new WordpressMigratorZip)->repackFromTagArchive($this->tmp.'/tag.zip', $workDir);
            $this->fail('the archive was repacked');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ErrorException::class, $e);
            $this->assertSame($message, $e->getMessage());
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }
    }

    private static function throwLikeLaravel(int $level, string $message): bool
    {
        if ((error_reporting() & $level) === 0) {
            return false;
        }
        throw new ErrorException($message, 0, $level);
    }

    private function writeTagZip(): void
    {
        $zip = new ZipArchive;
        $zip->open($this->tmp.'/tag.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('migrator-1.1.4/wordpress-migrator.php', "<?php\n/* Version: 1.1.4 */\n");
        $zip->close();
    }

    /** @return list<string> */
    private static function repackDirs(): array
    {
        return glob(sys_get_temp_dir().'/wp-migrator-repack-*') ?: [];
    }

    /** One stored (uncompressed) entry, written by hand so its data can be made to fail the CRC. */
    private static function storedZip(string $name, string $data): string
    {
        $crc = crc32($data);
        $size = strlen($data);
        $local = pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0).$name.$data;
        $central = pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, 0).$name;

        return $local.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, 1, 1, strlen($central), strlen($local), 0);
    }
}
