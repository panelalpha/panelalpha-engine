<?php

namespace Tests\Integration\Deploy\Registry;

use App\Lib\Deploy\Registry\ImageLookup;
use App\Lib\Deploy\Registry\ImageReference;
use App\Lib\Deploy\Registry\RegistryClient;
use App\Lib\Deploy\Registry\RegistryCredential;
use App\Lib\Deploy\Registry\RegistryHttp;
use App\Lib\Http\OutboundUrl;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The registry is asked the way `docker pull` asks it, whichever registry it is: anonymously first, then with the
 * token its challenge names, the project's login sent only to the registry and its token endpoint.
 */
class RegistryClientTest extends TestCase
{
    private const CONFIG = 'sha256:'.'c0'.'ffee';

    private const AMD64 = 'sha256:amd64manifest';

    protected function setUp(): void
    {
        parent::setUp();
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::routable(4)]);
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        parent::tearDown();
    }

    public function test_a_docker_hub_image_is_read_through_an_anonymous_token_and_its_platform_manifest(): void
    {
        Http::fake(function (Request $request) {
            return match (true) {
                $request->url() === 'https://auth.docker.io/token?service=registry.docker.io&scope=repository%3An8nio%2Fn8n%3Apull' => Http::response(['token' => 'anon']),
                ! $request->hasHeader('Authorization') => self::challenge('https://auth.docker.io/token', 'registry.docker.io'),
                str_ends_with($request->url(), '/manifests/1.80.0') => Http::response(self::index()),
                str_ends_with($request->url(), '/manifests/'.self::AMD64) => Http::response(self::manifest()),
                str_ends_with($request->url(), '/blobs/'.self::CONFIG) => Http::response(self::config(['5678/tcp' => []], ['/home/node/.n8n' => []])),
                default => Http::response('', 500),
            };
        });

        $lookup = $this->client()->lookup(ImageReference::parse('n8nio/n8n:1.80.0'));

        $this->assertSame(ImageLookup::FOUND, $lookup->status);
        $this->assertSame([5678], $lookup->ports);
        $this->assertSame(['/home/node/.n8n'], $lookup->volumes);
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://registry-1.docker.io/v2/n8nio/n8n/manifests/')
            && $r->header('Authorization') === ['Bearer anon']);
    }

    public function test_a_private_ghcr_image_is_read_with_the_login_sent_to_its_token_endpoint(): void
    {
        Http::fake(function (Request $request) {
            return match (true) {
                str_starts_with($request->url(), 'https://ghcr.io/token') => $request->header('Authorization') === ['Basic '.base64_encode('bot:ghp_secret')]
                    ? Http::response(['token' => 'scoped'])
                    : Http::response(['errors' => [['message' => 'denied']]], 403),
                $request->header('Authorization') !== ['Bearer scoped'] => self::challenge('https://ghcr.io/token', 'ghcr.io'),
                str_contains($request->url(), '/manifests/') => Http::response(self::manifest()),
                default => Http::response(self::config(['3000/tcp' => [], '9229/tcp' => []], [])),
            };
        });

        $lookup = $this->client()->lookup(ImageReference::parse('ghcr.io/acme/app:1.4.0'), new RegistryCredential('bot', 'ghp_secret'));

        $this->assertSame(ImageLookup::FOUND, $lookup->status);
        $this->assertSame([3000, 9229], $lookup->ports);
    }

    public function test_the_same_image_without_the_login_is_denied(): void
    {
        Http::fake(function (Request $request) {
            return str_starts_with($request->url(), 'https://ghcr.io/token')
                ? Http::response(['errors' => [['message' => 'denied']]], 403)
                : self::challenge('https://ghcr.io/token', 'ghcr.io');
        });

        $this->assertSame(ImageLookup::DENIED, $this->client()->lookup(ImageReference::parse('ghcr.io/acme/app:1.4.0'))->status);
    }

    public function test_a_tag_the_registry_does_not_have_is_not_found(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['code' => 'MANIFEST_UNKNOWN']]], 404)]);

        $this->assertSame(ImageLookup::NOT_FOUND, $this->client()->lookup(ImageReference::parse('quay.io/minio/minio:nope'))->status);
    }

    public function test_an_image_published_only_for_another_platform_is_named_so(): void
    {
        Http::fake(['*' => Http::response(['manifests' => [['digest' => 'sha256:arm', 'platform' => ['os' => 'linux', 'architecture' => 'arm64']]]])]);

        $lookup = $this->client()->lookup(ImageReference::parse('quay.io/acme/arm-only:1'));

        $this->assertSame(ImageLookup::NO_PLATFORM, $lookup->status);
        $this->assertSame('linux/amd64', $lookup->detail);
    }

    public function test_a_self_hosted_registry_asking_for_basic_auth_gets_the_login(): void
    {
        Http::fake(function (Request $request) {
            if ($request->header('Authorization') !== ['Basic '.base64_encode('ci:pw')]) {
                return Http::response('', 401, ['WWW-Authenticate' => 'Basic realm="Registry Realm"']);
            }

            return str_contains($request->url(), '/manifests/') ? Http::response(self::manifest()) : Http::response(self::config(['8080/tcp' => []], []));
        });

        $lookup = $this->client()->lookup(ImageReference::parse('registry.example.com:5000/team/app:2'), new RegistryCredential('ci', 'pw'));

        $this->assertSame([ImageLookup::FOUND, [8080]], [$lookup->status, $lookup->ports]);
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://registry.example.com:5000/v2/team/app/manifests/2'));
    }

    public function test_the_login_is_not_sent_where_a_blob_redirects(): void
    {
        Http::fake(function (Request $request) {
            return match (true) {
                str_starts_with($request->url(), 'https://cdn.example.net/') => Http::response(self::config(['80/tcp' => []], [])),
                str_contains($request->url(), '/blobs/') => Http::response('', 307, ['Location' => 'https://cdn.example.net/blob?sig=1']),
                default => Http::response(self::manifest()),
            };
        });

        $lookup = $this->client()->lookup(ImageReference::parse('ghcr.io/acme/web:1'), new RegistryCredential('bot', 'tok'));

        $this->assertSame([80], $lookup->ports);
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://cdn.example.net/') && $r->hasHeader('Authorization'));
    }

    public function test_a_registry_that_resolves_to_an_internal_address_is_not_asked(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::private(7)]);
        Http::fake();

        $lookup = $this->client()->lookup(ImageReference::parse('registry.internal.example:5000/app:1'));

        $this->assertSame(ImageLookup::UNKNOWN, $lookup->status);
        Http::assertNothingSent();
    }

    private function client(): RegistryClient
    {
        return new RegistryClient(new RegistryHttp, 'amd64');
    }

    private static function challenge(string $realm, string $service): PromiseInterface
    {
        return Http::response(['errors' => [['code' => 'UNAUTHORIZED']]], 401, [
            'WWW-Authenticate' => "Bearer realm=\"{$realm}\",service=\"{$service}\"",
        ]);
    }

    /** @return array<string, mixed> */
    private static function index(): array
    {
        return ['manifests' => [
            ['digest' => 'sha256:armmanifest', 'platform' => ['os' => 'linux', 'architecture' => 'arm64']],
            ['digest' => self::AMD64, 'platform' => ['os' => 'linux', 'architecture' => 'amd64']],
        ]];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return ['config' => ['digest' => self::CONFIG]];
    }

    /**
     * @param  array<string, mixed>  $ports
     * @param  array<string, mixed>  $volumes
     * @return array<string, mixed>
     */
    private static function config(array $ports, array $volumes): array
    {
        return ['config' => array_filter(['ExposedPorts' => $ports, 'Volumes' => $volumes])];
    }
}
