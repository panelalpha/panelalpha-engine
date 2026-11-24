<?php

namespace Tests\Integration\System\Services;

use App\Lib\Modsec\AuditLogFiles;
use App\System;
use Tests\TestCase;

/** A plain and a rotated audit log download the same way: their bytes as stored, under one content type. */
class ModsecAuditLogDownloadTest extends TestCase
{
    private string $root;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-modsec-download-'.bin2hex(random_bytes(4));
        $this->dir = $this->root.'/logs/modsecurity';
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        @rmdir($this->root.'/logs');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_a_plain_and_a_gzipped_log_are_both_bytes_under_one_content_type(): void
    {
        $line = json_encode(['transaction' => ['unique_id' => 'id-1']])."\n";
        file_put_contents($this->dir.'/audit.log', $line);
        file_put_contents($this->dir.'/audit.log.1.gz', (string) gzencode($line));
        $files = new AuditLogFiles($this->system());

        foreach (['audit.log' => $line, 'audit.log.1.gz' => (string) gzencode($line)] as $name => $bytes) {
            $response = $files->download($name);

            $this->assertNotNull($response, $name);
            $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'), $name);
            $this->assertSame("attachment; filename={$name}", $response->headers->get('Content-Disposition'), $name);
            $this->assertSame($bytes, (string) file_get_contents($response->getFile()->getPathname()), $name);
        }
        $this->assertNull($files->download('missing.log'));
    }

    private function system(): System
    {
        return new class($this->root) extends System
        {
            public function __construct(private string $root) {}

            public function engineDirPath(): string
            {
                return $this->root;
            }
        };
    }
}
