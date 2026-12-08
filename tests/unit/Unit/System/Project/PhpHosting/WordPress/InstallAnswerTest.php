<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\System\Project\PhpHosting\WordPress\InstallAnswer;
use App\System\Project\PhpHosting\WordPress\InstallState;
use App\System\Project\PhpHosting\WordPress\WordPressNotFound;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeWordPressSite;

/** `wp core is-installed` tells a site that was never installed from one that cannot say yet. */
class InstallAnswerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** @param  bool|\RuntimeException|array{exit_code: int, stdout: string, stderr: string}  $answered */
    #[DataProvider('answers')]
    public function test_the_answer_of_wp_cli_is_read_as(bool|\RuntimeException|array $answered, InstallState $state): void
    {
        $site = new FakeWordPressSite([], []);
        $site->installed = $answered;

        $answer = InstallAnswer::from($site->wordPress()->cli());

        $this->assertSame($state, $answer->state);
        $this->assertSame($state === InstallState::Installed, $answer->isInstalled());
    }

    /** @return array<string, array{bool|\RuntimeException|array{exit_code: int, stdout: string, stderr: string}, InstallState}> */
    public static function answers(): array
    {
        return [
            'exit 0' => [true, InstallState::Installed],
            'exit 1 in silence: the database answers without the tables' => [false, InstallState::NotInstalled],
            'exit 1 with PHP diagnostics only' => [self::failed("PHP Warning:  Undefined array key \"HTTP_HOST\" in /var/www/html/wp-config.php on line 12\nDeprecated: strlen() in x.php"), InstallState::NotInstalled],
            'no core at the path' => [self::failed('Error: This does not seem to be a WordPress installation.'), InstallState::NotInstalled],
            'core without wp-config.php' => [self::failed("Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`."), InstallState::NotInstalled],
            'no WordPress in the containers' => [new WordPressNotFound('No WordPress install was found in this project\'s containers.'), InstallState::NotInstalled],
            'the database does not answer' => [self::failed('Error: Error establishing a database connection.'), InstallState::NotAnswering],
            'the database error in the site\'s language' => [self::failed('Error: Błąd podczas łączenia się z bazą danych.'), InstallState::NotAnswering],
            'a fatal error while loading' => [self::failed('PHP Fatal error:  Uncaught Error: Call to undefined function x()', 255), InstallState::NotAnswering],
            'the stack is not running' => [new \RuntimeException('The application is not running. Deploy or start the project, then try again.'), InstallState::NotAnswering],
        ];
    }

    public function test_what_wp_cli_said_is_kept(): void
    {
        $site = new FakeWordPressSite([], []);
        $site->installed = ['exit_code' => 1, 'stdout' => "partial\n", 'stderr' => "Error: Error establishing a database connection.\n"];

        $this->assertSame("Error: Error establishing a database connection.\n\npartial", InstallAnswer::from($site->wordPress()->cli())->said);
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private static function failed(string $stderr, int $exitCode = 1): array
    {
        return ['exit_code' => $exitCode, 'stdout' => '', 'stderr' => $stderr];
    }
}
