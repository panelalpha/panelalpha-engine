<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Dind\DindAccountCleanup;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\ProjectCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRoot;

class DindAccountCleanupTest extends TestCase
{
    public function test_host_cleanup_removes_the_node_modules_volume_through_the_broker(): void
    {
        [$store] = DindAccountCleanup::hostCleanupArgvs('acme-shop', '/home/acme-shop');

        $this->assertTrue(LocalRoot::isRequest($store));
        $this->assertSame('--host', $store[1]);
        $this->assertSame('host.removeAccountDockerStore', $store[2]);
        $this->assertSame(
            [HostNodeBuild::nodeModulesVolumeName('acme-shop'), '0'],
            array_slice($store, 4)
        );
    }

    /**
     * Caches are laid out project-first, so removing the project directory covers every cache, including ones added
     * later; that is asserted rather than a list of caches.
     */
    public function test_host_cleanup_removes_every_cache_by_removing_the_project_directory(): void
    {
        [, $files] = DindAccountCleanup::hostCleanupArgvs('acme-shop', '/home/acme-shop');

        $this->assertSame([ProjectCache::dirFor('acme-shop')], array_slice($files, 4, 1));
        foreach (ProjectCache::NAMES as $name) {
            $this->assertStringStartsWith(
                ProjectCache::dirFor('acme-shop') . '/',
                ProjectCache::subdirFor('acme-shop', $name)
            );
        }
        $this->assertStringStartsWith(
            ProjectCache::dirFor('acme-shop') . '/',
            PhpHostBuild::cacheDirFor('acme-shop')
        );
    }

    /**
     * A host upgrading mid-life may still be carrying the old locations for an
     * account that never redeployed onto the new layout.
     */
    public function test_host_cleanup_still_removes_the_pre_project_scoped_directories(): void
    {
        [, $files] = DindAccountCleanup::hostCleanupArgvs('acme-shop', '/home/acme-shop');

        foreach (ProjectCache::legacyDirsFor('acme-shop') as $legacy) {
            $this->assertContains($legacy, $files);
        }
    }

    public function test_host_cleanup_never_reaches_another_account_s_composer_cache(): void
    {
        [, $files] = DindAccountCleanup::hostCleanupArgvs('acme', '/home/acme');

        $this->assertNotContains(PhpHostBuild::cacheDirFor('acme-shop'), $files);
        // The shared parent as an argument of its own would wipe every
        // account's cache, not this one's.
        $this->assertNotContains(ProjectCache::ROOT, $files);
    }

    public function test_host_cleanup_rejects_unsafe_paths(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DindAccountCleanup::hostCleanupArgvs('alice', '/tmp/alice');
    }

    /** `docker images` and `docker ps --format {{.Image}}` both answer one ref per line, parsed and normalised in one place. */
    public function test_parses_one_ref_per_line_and_normalises_each(): void
    {
        $refs = DindAccountCleanup::parseImageRefLines(
            "postgres:16\ndocker.io/library/redis:7\n\n  mysql:8.4  \n"
        );

        $this->assertSame(['postgres:16', 'docker.io/library/redis:7', 'mysql:8.4'], $refs);
    }

    /**
     * An untagged name is the same image the host stored as `:latest`, and
     * asking docker to remove the bare name would miss it.
     */
    public function test_an_untagged_name_is_reported_as_latest(): void
    {
        $this->assertSame(['nginx:latest'], DindAccountCleanup::parseImageRefLines("nginx\n"));
    }

    /**
     * A compose file that interpolated a variable leaves a ref naming no real
     * image. Passing it to `docker rmi` is at best a no-op, so it is dropped.
     */
    public function test_an_unresolved_interpolation_is_not_a_ref(): void
    {
        $this->assertSame([], DindAccountCleanup::parseImageRefLines("app:\${TAG}\n"));
    }

    public function test_the_same_image_listed_twice_is_reported_once(): void
    {
        $refs = DindAccountCleanup::parseImageRefLines("postgres:16\npostgres:16\n");

        $this->assertSame(['postgres:16'], $refs);
    }

    public function test_empty_output_is_no_refs(): void
    {
        $this->assertSame([], DindAccountCleanup::parseImageRefLines(''));
        $this->assertSame([], DindAccountCleanup::parseImageRefLines("\n  \n"));
    }

    public function test_it_reads_windows_line_endings_too(): void
    {
        $refs = DindAccountCleanup::parseImageRefLines("postgres:16\r\nmysql:8.4\r\n");

        $this->assertSame(['postgres:16', 'mysql:8.4'], $refs);
    }
}
