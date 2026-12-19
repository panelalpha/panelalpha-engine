<?php

namespace Tests\Unit\System;

use PHPUnit\Framework\TestCase;

/** Every image core runs in builds on php_prod, which installs without recommends: what core execs must be named. */
class CoreImagePackagesTest extends TestCase
{
    /** Deploy keys run ssh-keygen and ssh-keyscan in core; they come with openssh-client, which git only recommends. */
    public function test_the_base_stage_installs_the_ssh_client_deploy_keys_run(): void
    {
        $this->assertContains('openssh-client', self::basePackages());
        $this->assertContains('git', self::basePackages());
    }

    /**
     * The packages the first `apt-get install` of the php_prod stage names.
     *
     * @return list<string>
     */
    private static function basePackages(): array
    {
        $dockerfile = (string) file_get_contents(dirname(__DIR__, 4).'/dockerfiles/Dockerfile-core');
        $stage = preg_split('/^FROM /m', $dockerfile)[1] ?? '';
        self::assertStringStartsWith('debian:trixie-slim AS php_prod', $stage);
        preg_match('/apt-get install -y --no-install-recommends \\\\\n(.*?)\n\s*&&/s', $stage, $m);

        return array_values(array_filter(array_map(
            static fn (string $line): string => trim($line, " \\\t"),
            explode("\n", $m[1] ?? '')
        )));
    }
}
