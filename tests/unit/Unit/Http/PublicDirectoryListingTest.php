<?php

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * No .htaccess under public/ turns directory listings on. Core serves public/
 * through nginx, which ignores .htaccess, but someone may front core with
 * Apache or copy the file.
 */
class PublicDirectoryListingTest extends TestCase
{
    public function test_nothing_under_public_turns_directory_listings_on(): void
    {
        $public = dirname(__DIR__, 4) . '/core/public';
        $offenders = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getFilename() !== '.htaccess') {
                continue;
            }
            if (preg_match('/^\s*Options\b[^\n]*\+Indexes/mi', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = substr($file->getPathname(), strlen($public) + 1);
            }
        }

        $this->assertSame([], $offenders);
    }
}
