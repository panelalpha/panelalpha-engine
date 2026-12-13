<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\Rules\DomainName;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A name longer than the engine can name a vhost after is refused with a 422 wherever a
 * domain comes in, before any copy starts, as it would break the webserver rebuild of every other project.
 */
class OverLongDomainRefusalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        Setting::setRuntimeSettings([PublicRoutingGrants::SETTING => '']);
        $source = $this->makeUser('source', ['template' => 'dind']);
        $this->makeMainDomain($source, 'source.example.test');
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_staging_copy_with_a_254_character_name_is_refused(): void
    {
        $this->postJson('/api/projects/source/staging', ['new_username' => 'srcstage', 'domain' => self::longName(254)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');
        $this->postJson('/api/projects/source/staging', ['new_username' => 'srcstage', 'domain' => self::longName(DomainName::MAX_LENGTH + 1)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');

        $this->assertNothingCreated();
    }

    public function test_a_clone_and_a_new_project_with_a_255_character_name_are_refused(): void
    {
        $this->postJson('/api/projects/source/clone', ['new_username' => 'srccopy', 'domain' => self::longName(255)])
            ->assertStatus(422);
        $this->postJson('/api/projects', ['name' => 'fresh', 'domain' => ['name' => self::longName(255)]])
            ->assertStatus(422);

        $this->assertNothingCreated();
    }

    public function test_an_addon_domain_or_alias_over_the_limit_is_refused(): void
    {
        $this->postJson('/api/projects/source/domains', ['domain' => self::longName(DomainName::MAX_LENGTH + 1), 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');
        $this->postJson('/api/projects/source/domains', ['domain' => 'blog.test', 'type' => 'addon', 'aliases' => [self::longName(240)]])
            ->assertStatus(422)
            ->assertJsonPath('errors.aliases.0', 'Invalid alias domain name.');
        $this->putJson('/api/projects/source/domains/source.example.test', ['aliases' => [self::longName(240)]])
            ->assertStatus(422)
            ->assertJsonPath('errors.aliases.0', 'Invalid alias domain name.');

        $this->assertSame(['source.example.test'], Domain::query()->pluck('domain')->all());
        $this->assertSame([], Domain::query()->firstOrFail()->getAliases());
    }

    public function test_moving_a_project_to_an_over_long_name_is_refused(): void
    {
        $this->putJson('/api/projects/source', ['domain' => self::longName(254)])->assertStatus(422);

        $this->assertSame('source.example.test', User::findByUsername('source')?->domain);
    }

    /** The staging name generated in front of a 225-character source is 233 characters: refused before anything is made. */
    public function test_a_staging_copy_whose_generated_name_is_over_the_limit_is_refused(): void
    {
        $long = $this->makeUser('longsrc', ['template' => 'dind'], self::longName(225));
        $this->makeMainDomain($long, self::longName(225));

        $this->postJson('/api/projects/longsrc/staging', ['new_username' => 'longstage'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', 'domain_too_long');

        $this->assertSame(['longsrc', 'source'], User::query()->orderBy('username')->pluck('username')->all());
        $this->assertNull(User::findByUsername('longsrc')?->staging);
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(['source'], User::query()->pluck('username')->all());
        $this->assertSame(['source.example.test'], Domain::query()->pluck('domain')->all());
    }

    /** Labels of 63 characters, then the rest, then `.test`: a hostname in every other respect. */
    private static function longName(int $length): string
    {
        $labels = [];
        $left = $length - 5;
        while ($left > 64) {
            $labels[] = str_repeat('a', 63);
            $left -= 64;
        }
        $labels[] = str_repeat('b', $left);

        return implode('.', $labels).'.test';
    }
}
