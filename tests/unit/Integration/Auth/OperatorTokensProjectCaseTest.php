<?php

namespace Tests\Integration\Auth;

use App\Auth\CallerScope;
use App\Auth\OperatorTokens;
use App\Auth\TokenAbilities;
use App\Models\PersonalAccessToken;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A scope written in another case than the project's name: MySQL's `exists` rule accepts "pa565A" for pa565a, and
 * the token, which compares names exactly, then reached nothing. The token keeps the name as it is stored.
 */
class OperatorTokensProjectCaseTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeUser('pa565a');
        $this->makeUser('bob');
    }

    public function test_a_minted_scope_keeps_the_stored_project_name(): void
    {
        $token = OperatorTokens::api(CallerScope::everything())->mint('ci', projects: ['pa565A', 'PA565a', 'bob'])->accessToken;

        $abilities = TokenAbilities::of($token);
        $this->assertEqualsCanonicalizing(['pa565a', 'bob'], $abilities->projects());
        $this->assertCount(2, $abilities->projects());
        $this->assertTrue($abilities->mayReachProject('pa565a'));
    }

    public function test_a_changed_scope_keeps_the_stored_project_name(): void
    {
        $tokens = OperatorTokens::mcp(CallerScope::everything());
        $token = $tokens->mint('desk')->accessToken;

        $tokens->scope($token, ['BOB']);

        $abilities = TokenAbilities::of(PersonalAccessToken::findOrFail($token->id));
        $this->assertSame(['bob'], $abilities->projects());
        $this->assertTrue($abilities->mayReachProject('bob'));
    }
}
