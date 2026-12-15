<?php

namespace Tests\Integration\Vault;

use App\Http\Controllers\SecretVaultController;
use App\Models\SecretVaultEntry;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Minting in either scope, addressing by `vault:<key>`, and the config
 * endpoint that lists the globals.
 *
 * The controller is called directly rather than over the route, so these read
 * the mint rules themselves without a bearer token in the way.
 */
class SecretVaultControllerGlobalTest extends VaultTestCase
{
    public function test_project_scope_is_the_default_and_neither_scope_expires(): void
    {
        $project = $this->mint(['type' => 'git_token']);
        $global = $this->mint(['type' => 'git_token', 'scope' => 'global']);

        $this->assertSame('project', $project['scope']);
        $this->assertNull($project['project'], 'Unclaimed until a project is given it.');
        $this->assertSame('global', $global['scope']);

        foreach ([$project, $global] as $data) {
            $this->assertMatchesRegularExpression('/^vault:[A-Za-z0-9]{24}$/', $data['ref']);
            $this->assertArrayNotHasKey('expires_in', $data, 'The secret does not expire.');
            $this->assertSame(SecretVaultEntry::TTL_SECONDS, $data['url_expires_in'], 'Its paste form does.');
        }
    }

    public function test_a_project_secret_can_be_created_for_a_named_project(): void
    {
        // The project need not exist yet.
        $data = $this->mint(['type' => 'git_token', 'project' => 'shop']);

        $this->assertSame('project', $data['scope']);
        $this->assertSame('shop', $data['project']);
        $this->assertSame('shop', SecretVaultEntry::query()->find($data['id'])?->project);
    }

    public function test_a_named_project_is_refused_on_a_global_or_when_it_is_not_a_project_name(): void
    {
        foreach ([
            ['type' => 'git_token', 'scope' => 'global', 'project' => 'shop'],
            ['type' => 'git_token', 'project' => 'Not A Name'],
            ['type' => 'git_token', 'project' => '9shop'],
        ] as $input) {
            try {
                $this->mint($input);
                $this->fail('Refused: '.json_encode($input));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('project', $e->errors());
            }
        }
        $this->assertSame(0, SecretVaultEntry::query()->count());
    }

    public function test_a_secret_can_be_given_an_expiry(): void
    {
        $data = $this->mint(['type' => 'git_token', 'scope' => 'global', 'expires_in' => 86400]);

        $this->assertNotNull($data['expires_at']);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), strtotime($data['expires_at']), 5);
        $this->assertNull($this->mint(['type' => 'git_token'])['expires_at'], 'Without one it never expires.');

        $this->expectException(ValidationException::class);
        $this->mint(['type' => 'git_token', 'expires_in' => 10]);
    }

    /** One that overflows the stored date would make an entry that is expired from the start. */
    public function test_an_expiry_beyond_ten_years_is_rejected(): void
    {
        $this->assertNotNull($this->mint(['type' => 'git_token', 'expires_in' => 10 * 365 * 86400])['expires_at']);

        $this->expectException(ValidationException::class);
        $this->mint(['type' => 'git_token', 'expires_in' => 1000000000000]);
    }

    public function test_an_unknown_scope_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->mint(['type' => 'git_token', 'scope' => 'request']);
    }

    public function test_an_entry_is_addressed_by_its_reference(): void
    {
        [$entry] = $this->projectEntry('git_token', 'ghp_mine', 'shop');

        $data = json_decode((string) (new SecretVaultController)->show($entry->reference())->getContent(), true)['data'];
        $this->assertSame($entry->reference(), $data['ref']);
        $this->assertSame('shop', $data['project']);
        $this->assertSame('filled', $data['status']);
        $this->assertArrayNotHasKey('secret', $data);
    }

    public function test_an_entry_is_never_addressed_by_its_id(): void
    {
        [$entry] = $this->projectEntry('git_token', 'ghp_mine', 'shop');

        foreach ([(string) $entry->id, 'vault:'.$entry->id] as $ref) {
            try {
                (new SecretVaultController)->show($ref);
                $this->fail("{$ref} must not name the entry.");
            } catch (HttpResponseException $e) {
                $this->assertSame(404, $e->getResponse()->getStatusCode());
            }
        }
    }

    public function test_config_lists_every_pasted_global(): void
    {
        [$shop] = $this->globalEntry('git_token', 'ghp_shop');
        [$blog] = $this->globalEntry('git_token', 'ghp_blog');
        $this->globalEntry('cloudflare_api_token'); // minted, never pasted
        $this->projectEntry('git_token', 'ghp_mine');

        $data = json_decode((string) (new SecretVaultController)->config()->getContent(), true)['data'];

        $this->assertSame([$shop->reference(), $blog->reference()], array_column($data['globals'], 'ref'));
    }

    public function test_deleting_a_reference_removes_its_entry(): void
    {
        [$entry] = $this->projectEntry('git_token', 'ghp_mine', 'shop');

        $data = json_decode((string) (new SecretVaultController)->destroy($entry->reference())->getContent(), true)['data'];

        $this->assertSame(['ref' => $entry->reference(), 'deleted' => true], $data);
        $this->assertNull(SecretVaultEntry::findByReference($entry->reference()));
    }

    public function test_deleting_an_unknown_reference_is_a_404(): void
    {
        [$entry] = $this->projectEntry('git_token', 'ghp_mine', 'shop');

        try {
            (new SecretVaultController)->destroy('vault:nosuch');
            $this->fail('An unknown reference must not answer deleted:true.');
        } catch (HttpResponseException $e) {
            $this->assertSame(404, $e->getResponse()->getStatusCode());
        }

        $this->assertNotNull(SecretVaultEntry::findByReference($entry->reference()), 'Nothing else is deleted.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function mint(array $input): array
    {
        $request = Request::create('/api/vault/secrets', 'POST', $input);
        $this->app->instance('request', $request);

        $response = (new SecretVaultController)->store($request);

        /** @var array{data: array<string, mixed>} $body */
        $body = json_decode((string) $response->getContent(), true);

        return $body['data'];
    }
}
