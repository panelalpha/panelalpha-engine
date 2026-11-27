<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use PHPUnit\Framework\TestCase;

/**
 * Composer's autoload dump throws on a classmap path that does not exist, with
 * or without --optimize-autoloader. ILIAS lists a gitignored directory its own
 * `pre-install-cmd` creates, and `--no-scripts` skips that script.
 */
class PhpHostBuildClassmapTest extends TestCase
{
    private const ILIAS = [
        'autoload' => [
            'classmap' => [
                './public/Customizing/global/plugins',
                './components',
                './vendor/ilias',
                './components/ILIAS/setup_/classes',
            ],
        ],
        'config' => ['vendor-dir' => './vendor/composer/vendor'],
    ];

    public function test_every_plain_directory_is_listed_once_for_the_broker_to_make(): void
    {
        $this->assertSame(
            ['public/Customizing/global/plugins', 'components', 'vendor/ilias', 'components/ILIAS/setup_/classes'],
            PhpHostBuild::classmapDirs((string) json_encode(self::ILIAS))
        );
        $this->assertSame(['legacy'], PhpHostBuild::classmapDirs('{"autoload":{"classmap":["legacy", "./legacy/"]}}'));
        $this->assertSame(
            PhpHostBuild::classmapDirs((string) json_encode(self::ILIAS)),
            PhpHostBuild::steps('composer install --no-dev', '', true, null, false, false, false, (string) json_encode(self::ILIAS))->classmapDirs
        );
    }

    public function test_files_globs_traversal_and_the_vendor_dir_are_left_alone(): void
    {
        $this->assertSame([], PhpHostBuild::classmapDirs((string) json_encode([
            'autoload' => ['classmap' => [
                'lib/legacy.php',
                'src/*/Legacy',
                '../outside',
                'a/../../b',
                '/etc/cron.d',
                'vendor/acme/tool',
                'with space',
                "x'; rm -rf /; '",
            ]],
        ])));
    }

    public function test_no_classmap_means_no_directories(): void
    {
        $this->assertSame([], PhpHostBuild::classmapDirs(null));
        $this->assertSame([], PhpHostBuild::classmapDirs('not json'));
        $this->assertSame([], PhpHostBuild::classmapDirs('{"autoload":{"psr-4":{"App\\\\":"src/"}}}'));
        $this->assertSame([], PhpHostBuild::classmapDirs('{"autoload":"src"}'));
    }
}
