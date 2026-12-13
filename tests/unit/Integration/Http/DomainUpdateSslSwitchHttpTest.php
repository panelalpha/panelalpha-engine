<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PUT /projects/{username}/domains/{domain} cannot switch SSL on or off, so `no_ssl` and `ssl_disabled` are refused
 * rather than dropped. Every case here is refused or passed by validation, before the host is touched.
 */
class DomainUpdateSslSwitchHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const SSL_IS_FIXED = 'SSL is turned on or off when a domain is added (no_ssl), and an update cannot change it.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $user = $this->makeUser('alice', ['template' => 'dind'], 'shop.test');
        $this->makeMainDomain($user, 'shop.test');
        $plain = $this->makeMainDomain($user, 'plain.test');
        $plain->type = 'addon';
        $plain->setDetails(['ssl_disabled' => true]);
        $plain->save();
    }

    /**
     * Each body also carries a field validation refuses, so a branch without the refusal stops at validation too and
     * never reaches the host.
     */
    public function test_turning_ssl_on_for_a_domain_added_without_it_is_refused(): void
    {
        foreach (['no_ssl', 'ssl_disabled'] as $field) {
            $this->putJson('/api/projects/alice/domains/plain.test', [$field => false, 'redirect_enabled' => 'yes-please'])
                ->assertStatus(422)
                ->assertJsonPath("errors.{$field}.0", self::SSL_IS_FIXED);
        }
    }

    public function test_turning_ssl_off_for_a_domain_that_has_it_is_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['no_ssl' => true, 'redirect_enabled' => 'yes-please'])
            ->assertStatus(422)
            ->assertJsonPath('errors.no_ssl.0', self::SSL_IS_FIXED);
    }

    /** A client that sends the whole domain back names what it already is: refused only for the field that is wrong. */
    public function test_a_value_that_says_what_the_domain_already_is_is_not_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/plain.test', ['no_ssl' => true, 'redirect_enabled' => 'yes-please'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['redirect_enabled'])
            ->assertJsonMissingValidationErrors(['no_ssl']);
    }
}
