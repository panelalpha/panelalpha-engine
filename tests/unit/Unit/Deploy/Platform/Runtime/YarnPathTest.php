<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\YarnPath;
use PHPUnit\Framework\TestCase;

/** oppia's .yarnrc names `../oppia_tools/yarn-1.22.15/bin/yarn`, next to its developers' checkout and in no build. */
class YarnPathTest extends TestCase
{
    public function test_a_yarn_1_rc_declares_its_release_quoted_or_not(): void
    {
        $this->assertSame(
            '../oppia_tools/yarn-1.22.15/bin/yarn',
            YarnPath::declared('.yarnrc', "yarn-path \"../oppia_tools/yarn-1.22.15/bin/yarn\"\ncache-folder \"../yarn_cache\"\n")
        );
        $this->assertSame('.yarn/releases/yarn-1.22.19.cjs', YarnPath::declared('.yarnrc', "\"yarn-path\" .yarn/releases/yarn-1.22.19.cjs\n"));
        $this->assertNull(YarnPath::declared('.yarnrc', "registry \"https://registry.yarnpkg.com\"\n"));
    }

    public function test_a_berry_rc_declares_its_release_under_yarn_path(): void
    {
        $this->assertSame('.yarn/releases/yarn-4.5.1.cjs', YarnPath::declared('.yarnrc.yml', "nodeLinker: node-modules\nyarnPath: .yarn/releases/yarn-4.5.1.cjs\n"));
        $this->assertSame('../yarn.cjs', YarnPath::declared('.yarnrc.yml', "yarnPath: '../yarn.cjs' # shared\n"));
        $this->assertNull(YarnPath::declared('.yarnrc.yml', "  yarnPath: nested.cjs\n"));
    }

    public function test_a_path_counts_as_inside_only_while_it_stays_in_the_checkout(): void
    {
        $this->assertSame('.yarn/releases/yarn.cjs', YarnPath::insideCheckout('', './.yarn/releases/yarn.cjs'));
        $this->assertSame('.yarn/releases/yarn.cjs', YarnPath::insideCheckout('web', '../.yarn/releases/yarn.cjs'));
        $this->assertNull(YarnPath::insideCheckout('', '../oppia_tools/yarn-1.22.15/bin/yarn'));
        $this->assertNull(YarnPath::insideCheckout('', '/usr/local/bin/yarn'));
        $this->assertNull(YarnPath::insideCheckout('', '~/yarn.js'));
    }
}
