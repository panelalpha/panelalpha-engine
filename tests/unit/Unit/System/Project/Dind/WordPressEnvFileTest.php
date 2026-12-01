<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\WordPressEnvFile;
use App\System\Project\PhpHosting\WordPress\TemplateSite;
use PHPUnit\Framework\TestCase;

/** The keys and salts of the engine's container WordPress, made new for a project made from a template. */
class WordPressEnvFileTest extends TestCase
{
    public function test_every_key_and_salt_is_new_and_the_database_password_stays(): void
    {
        $old = "WORDPRESS_DB_PASSWORD=dbpass\n".implode("\n", array_map(
            static fn (string $name): string => "WORDPRESS_{$name}=old",
            TemplateSite::SALTS,
        ))."\n";

        $renewed = WordPressEnvFile::renewed($old);

        $this->assertStringContainsString("WORDPRESS_DB_PASSWORD=dbpass\n", $renewed);
        $this->assertStringNotContainsString('=old', $renewed);
        foreach (TemplateSite::SALTS as $name) {
            $this->assertSame(1, preg_match_all("/^WORDPRESS_{$name}=[0-9a-f]{64}$/m", $renewed));
        }
    }

    public function test_a_missing_salt_is_added(): void
    {
        $renewed = WordPressEnvFile::renewed("WORDPRESS_DB_PASSWORD=dbpass\nWORDPRESS_AUTH_KEY=old\n");

        $this->assertSame(count(TemplateSite::SALTS), preg_match_all('/^WORDPRESS_\w+_(KEY|SALT)=/m', $renewed));
    }

    public function test_two_renewals_differ(): void
    {
        $this->assertNotSame(WordPressEnvFile::renewed(''), WordPressEnvFile::renewed(''));
        $this->assertNotSame(TemplateSite::salt(), TemplateSite::salt());
        $this->assertSame(64, strlen(TemplateSite::salt()));
        $this->assertDoesNotMatchRegularExpression('/[\'"\\\\$]/', TemplateSite::salt());
    }
}
