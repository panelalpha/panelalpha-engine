<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\Platform\Runtime\Php\ComposerStaleLock;
use PHPUnit\Framework\TestCase;

class ComposerStaleLockTest extends TestCase
{
    /** github.com/Zakarialabib/myStockMaster: composer.json requires two packages the lock predates. */
    public function test_a_package_missing_from_the_lock_is_a_stale_lock(): void
    {
        $output = "Installing dependencies from lock file\n"
            ."Verifying lock file contents can be installed on current platform.\n"
            .'Warning: The lock file is not up to date with the latest changes in composer.json. You may be getting outdated '
            ."dependencies. It is recommended that you run `composer update` or `composer update <package name>`.\n"
            ."- Required package \"carlos-meneses/laravel-mpdf\" is not present in the lock file.\n"
            ."- Required package \"milon/barcode\" is not present in the lock file.\n";

        $this->assertTrue(ComposerStaleLock::refusedBy($output));
        $this->assertSame(['carlos-meneses/laravel-mpdf', 'milon/barcode'], ComposerStaleLock::packages($output));
    }

    /** github.com/bpocallaghan/laravel-admin-starter: the lock pins a version below the declared constraint. */
    public function test_a_locked_version_outside_the_constraint_is_a_stale_lock(): void
    {
        $output = 'Warning: The lock file is not up to date with the latest changes in composer.json. You may be getting outdated '
            ."dependencies. It is recommended that you run `composer update` or `composer update <package name>`.\n"
            ."- Required package \"bpocallaghan/titan\" is in the lock file as \"1.1.1\" but that does not satisfy your constraint \"^1.2\".\n";

        $this->assertTrue(ComposerStaleLock::refusedBy($output));
        $this->assertSame(['bpocallaghan/titan'], ComposerStaleLock::packages($output));
    }

    /** The refusal alone, without composer's warning line, is not this class. */
    public function test_the_refusal_without_the_warning_is_not_matched(): void
    {
        $output = "- Required package \"acme/a\" is not present in the lock file.\n";

        $this->assertFalse(ComposerStaleLock::refusedBy($output));
    }

    /** A lock merely newer than composer.json warns and installs; only the refusal is one. */
    public function test_the_warning_alone_is_not_matched(): void
    {
        $output = "Warning: The lock file is not up to date with the latest changes in composer.json.\n"
            ."Installing dependencies from lock file\nGenerating optimized autoload files\n";

        $this->assertFalse(ComposerStaleLock::refusedBy($output));
    }

    /** github.com/xpressengine/xpressengine: a third-party repository answering 503 is not a lock problem. */
    public function test_a_repository_download_failure_is_not_matched(): void
    {
        $output = "Loading composer repositories with package information\n"
            ."In CurlDownloader.php line 966:\n"
            ."  The \"https://store.xehub.io/packages.json\" file could not be downloaded (HTTP/2 503 ):\n";

        $this->assertFalse(ComposerStaleLock::refusedBy($output));
    }
}
