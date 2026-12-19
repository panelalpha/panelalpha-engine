<?php

namespace Tests\Unit\Deploy\Platform\Dockerfile;

use App\Lib\Deploy\Platform\Dockerfile\ArchivedDebianSources;
use PHPUnit\Framework\TestCase;

/**
 * bullseye's mirror lists security updates whose files are gone (404) and buster has no Release file there any
 * more, so an image on either needs apt pointed at archive.debian.org before it can install anything.
 */
class ArchivedDebianSourcesTest extends TestCase
{
    public function test_the_release_is_read_from_the_tag(): void
    {
        $this->assertSame('bullseye', ArchivedDebianSources::releaseOf('ruby:2.7.8-slim-bullseye'));
        $this->assertSame('buster', ArchivedDebianSources::releaseOf('ruby:2.6.6-slim-buster'));
        $this->assertSame('bullseye', ArchivedDebianSources::releaseOf('debian:bullseye'));
    }

    public function test_a_supported_release_or_an_untagged_image_has_none(): void
    {
        $this->assertNull(ArchivedDebianSources::releaseOf('ruby:3.3.6-slim-bookworm'));
        $this->assertNull(ArchivedDebianSources::releaseOf('ruby:3.4.7-slim-trixie'));
        $this->assertNull(ArchivedDebianSources::releaseOf('python:3.12-slim'));
        $this->assertNull(ArchivedDebianSources::releaseOf('registry.example:5000/buster'));
        $this->assertNull(ArchivedDebianSources::releaseOf(''));
        // A host-built base already carries its packages and runs no apt.
        $this->assertNull(ArchivedDebianSources::releaseOf('panelalpha/ruby:2.6.6-slim-buster-pa1234abcd'));
        $this->assertSame('', ArchivedDebianSources::runLine('ruby:3.3.6-slim-bookworm'));
    }

    public function test_bullseye_is_pointed_at_the_archive_with_its_security_suite(): void
    {
        $line = ArchivedDebianSources::runLine('ruby:2.7.8-slim-bullseye');

        $this->assertStringStartsWith('RUN ', $line);
        $this->assertStringContainsString("'deb http://archive.debian.org/debian bullseye main'", $line);
        $this->assertStringContainsString("'deb http://archive.debian.org/debian-security bullseye-security main'", $line);
        $this->assertStringContainsString('> /etc/apt/sources.list', $line);
        $this->assertStringContainsString('rm -f /etc/apt/sources.list.d/*.list', $line);
    }

    /** Before Debian 11 the security suite was `<codename>/updates`. */
    public function test_buster_keeps_its_old_security_suite_name(): void
    {
        $line = ArchivedDebianSources::runLine('ruby:2.6.6-slim-buster');

        $this->assertStringContainsString("'deb http://archive.debian.org/debian buster main'", $line);
        $this->assertStringContainsString("'deb http://archive.debian.org/debian-security buster/updates main'", $line);
    }
}
