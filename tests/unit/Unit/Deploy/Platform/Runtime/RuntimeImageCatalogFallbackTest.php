<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\RuntimeImageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\RuntimeImageCatalogFallbackFixtures;

/**
 * What a bad config does. A host edits this file, and nothing it can write may stop a deploy: every shape below ends
 * with a project resolving to a version and running on the official image for it. A bad edit only costs the shared
 * bases the engine builds from this file, so accounts install their own extensions. The shipped config never reaches
 * these branches.
 *
 * @see \Tests\Unit\Deploy\Platform\Runtime\RuntimeImageCatalogTest for the
 *      rules the real shipped config has to satisfy.
 */
class RuntimeImageCatalogFallbackTest extends TestCase
{
    use RuntimeImageCatalogFallbackFixtures;

    public function test_a_missing_file_falls_back(): void
    {
        RuntimeImageCatalog::useConfig('/nonexistent/images.yaml');

        $this->assertPhpStillDeploysWithoutABase('a host with no config file still deploys, without a shared base');
    }
}
