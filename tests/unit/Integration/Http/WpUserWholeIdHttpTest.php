<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * WP-CLI reads any numeric user as an ID and casts it to a whole number, so `1.5` changed user 1. Every WordPress user
 * route, and the user a delete reassigns content to, refuse a number that is not a whole one before the project is
 * read; a whole-number ID or a login passes on.
 */
class WpUserWholeIdHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const BASE = '/api/projects/wp1628-missing/wp/users';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function routes(): array
    {
        return [
            'update' => ['PUT', self::BASE.'/%s', ['role' => 'editor']],
            'delete' => ['DELETE', self::BASE.'/%s', []],
            'password' => ['PUT', self::BASE.'/%s/password', ['password' => 'long-password']],
            'sso' => ['POST', self::BASE.'/%s/sso', []],
            'application password create' => ['POST', self::BASE.'/%s/application-passwords', ['name' => 'ci']],
        ];
    }

    /** @param  array<string, string>  $body */
    #[DataProvider('routes')]
    public function test_a_user_that_is_no_whole_number_id_is_a_422(string $method, string $uri, array $body): void
    {
        foreach (['1.5', '1e0', '1.0'] as $user) {
            $response = $this->json($method, sprintf($uri, rawurlencode($user)), $body);

            $this->assertSame(422, $response->getStatusCode(), $user.': '.$response->getContent());
            $this->assertSame(['The user must be a whole-number user ID or a login.'], $response->json('errors.user'), $user);
        }
    }

    /** @param  array<string, string>  $body */
    #[DataProvider('routes')]
    public function test_a_whole_number_id_or_a_login_passes_on(string $method, string $uri, array $body): void
    {
        foreach (['1', '15', 'jdoe', 'j.doe', '1.5beta'] as $user) {
            $this->json($method, sprintf($uri, rawurlencode($user)), $body)->assertStatus(404);
        }
    }

    public function test_a_delete_does_not_reassign_to_a_user_that_is_no_whole_number_id(): void
    {
        $refused = $this->deleteJson(self::BASE.'/editor?reassign=1.5');
        $passes = $this->deleteJson(self::BASE.'/editor?reassign=1');

        $this->assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());
        $this->assertSame(['The reassign must be a whole-number user ID or a login.'], $refused->json('errors.reassign'));
        $passes->assertStatus(404);
    }
}
