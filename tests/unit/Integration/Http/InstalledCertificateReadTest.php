<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain as DomainModel;
use App\System;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Integration\Ssl\TestCertificates;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `GET .../installed-ssl-cert` and `installed-ssl-certs` while the certificate files are being written: the engine
 * writes them one after another as root, so a read can find the leaf without its `.ca`, or a `.crt` the engine cannot
 * read yet.
 */
class InstalledCertificateReadTest extends TestCase
{
    use InMemoryDatabase;

    private const DOMAIN = 'read.example.test';

    private const URL = '/api/projects/alice/domains/'.self::DOMAIN.'/installed-ssl-cert';

    private const LIST_URL = '/api/projects/alice/domains/installed-ssl-certs';

    private string $root;

    /** @var list<string> files the host reports present that the engine cannot open */
    private array $listedButGone = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->root = sys_get_temp_dir().'/pa-cert-read-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/users/alice/ssl-certs', 0777, true);
        $this->bindSystem();

        $user = $this->makeUser('alice', ['template' => 'dind'], self::DOMAIN);
        DomainModel::make([
            'user_id' => $user->id,
            'domain' => self::DOMAIN,
            'type' => 'main',
            'details' => ['document_root' => '/'.self::DOMAIN.'/public_html'],
        ])->save();
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function chainStates(): array
    {
        return ['no .ca yet' => ['missing'], 'a .ca root has not opened up yet' => ['unreadable']];
    }

    #[DataProvider('chainStates')]
    public function test_a_leaf_without_a_readable_chain_file_is_read_from_the_leaf(string $state): void
    {
        $pair = TestCertificates::selfSigned([self::DOMAIN]);
        file_put_contents($this->certFile('crt'), trim($pair['cert']).PHP_EOL);
        file_put_contents($this->certFile('key'), trim($pair['key']).PHP_EOL);
        if ($state === 'unreadable') {
            $this->unreadable('ca', trim($pair['cert']).PHP_EOL);
        }

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.cabundle', '')
            ->assertJsonPath('data.common_name', self::DOMAIN)
            ->assertJsonPath('data.certificate', trim($pair['cert']).PHP_EOL);

        $this->getJson(self::LIST_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cabundle', '');
    }

    /** The list held no name, so a project with several domains could not tell whose certificate each entry was. */
    public function test_each_installed_certificate_names_its_domain(): void
    {
        $pair = TestCertificates::selfSigned(['*.example.test']);
        file_put_contents($this->certFile('crt'), trim($pair['cert']).PHP_EOL);
        file_put_contents($this->certFile('key'), trim($pair['key']).PHP_EOL);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.domain', self::DOMAIN)
            ->assertJsonPath('data.common_name', '*.example.test');

        $this->getJson(self::LIST_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.domain', self::DOMAIN);
    }

    public function test_a_leaf_the_engine_cannot_read_yet_is_not_found(): void
    {
        $pair = TestCertificates::selfSigned([self::DOMAIN]);
        $this->unreadable('crt', trim($pair['cert']).PHP_EOL);

        $this->assertNotFoundAndUnlisted();
    }

    public function test_a_leaf_gone_between_the_check_and_the_read_is_not_found(): void
    {
        $this->listedButGone[] = $this->certFile('crt');

        $this->assertNotFoundAndUnlisted();
    }

    private function assertNotFoundAndUnlisted(): void
    {
        $this->getJson(self::URL)
            ->assertNotFound()
            ->assertExactJson(['message' => 'SSL certificate not found']);

        $this->getJson(self::LIST_URL)->assertOk()->assertExactJson(['data' => []]);
    }

    /** As root leaves a file between writing it and opening it up: there, but not for the engine. */
    private function unreadable(string $extension, string $contents): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a file of any mode');
        }
        file_put_contents($this->certFile($extension), $contents);
        chmod($this->certFile($extension), 0);
    }

    private function certFile(string $extension): string
    {
        return $this->root.'/users/alice/ssl-certs/'.self::DOMAIN.'.'.$extension;
    }

    private function bindSystem(): void
    {
        $test = $this;

        $this->app->instance(System::class, new class($test) extends System
        {
            public function __construct(private readonly InstalledCertificateReadTest $test) {}

            public function engineDirPath(): string
            {
                return $this->test->rootForTest().'/engine';
            }

            public function projectDirPath(string $username): string
            {
                return $this->test->rootForTest().'/users/'.$username;
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->test->rootForTest().'/home/'.$username;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (is_array($cmd) && ($cmd[0] ?? '') === 'test' && ($cmd[1] ?? '') === '-e' && isset($cmd[2])) {
                    return $this->test->hostHas($cmd[2]) ? FakeProcess::ok() : FakeProcess::failed();
                }

                return FakeProcess::forCommand($cmd);
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }
        });
    }

    public function rootForTest(): string
    {
        return $this->root;
    }

    public function hostHas(string $path): bool
    {
        return file_exists($path) || in_array($path, $this->listedButGone, true);
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if (! $item->isDir()) {
                chmod($item->getPathname(), 0600);
            }
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
