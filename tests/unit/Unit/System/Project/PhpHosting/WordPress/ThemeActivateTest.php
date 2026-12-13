<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Themes;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Activations of one theme sent together: one that leaves the theme active is a success, as a plugin answers "already
 * activated"; one that does not keeps WP-CLI's error.
 */
class ThemeActivateTest extends TestCase
{
    private const COULD_NOT_SWITCH = ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Could not switch to 'Twenty Twenty-Five' theme."];

    /** @var list<list<string>> */
    private array $calls = [];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_failed_switch_that_left_the_theme_active_is_a_success(): void
    {
        $body = $this->themes(activate: self::COULD_NOT_SWITCH, isActive: 0)->activate('twentytwentyfive');

        $this->assertSame(['theme' => 'twentytwentyfive', 'message' => "Theme 'twentytwentyfive' is already active."], $body);
        $this->assertSame(['theme', 'is-active', 'twentytwentyfive'], array_slice($this->calls[1] ?? [], 0, 3));
    }

    public function test_an_activation_of_the_active_theme_says_so(): void
    {
        $body = $this->themes(activate: ['exit_code' => 0, 'stdout' => '', 'stderr' => "Warning: The 'Twenty Twenty-Five' theme is already active."], isActive: 0)
            ->activate('twentytwentyfive');

        $this->assertSame("Theme 'twentytwentyfive' is already active.", $body['message']);
    }

    public function test_a_failed_switch_with_another_theme_active_keeps_wp_clis_error(): void
    {
        try {
            $this->themes(activate: self::COULD_NOT_SWITCH, isActive: 1)->activate('twentytwentyfive');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame("Error: Could not switch to 'Twenty Twenty-Five' theme.", $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_a_switch_answers_wp_clis_message(): void
    {
        $body = $this->themes(activate: ['exit_code' => 0, 'stdout' => "Success: Switched to 'Twenty Twenty-Five' theme.\n", 'stderr' => ''], isActive: 0)
            ->activate('twentytwentyfive');

        $this->assertSame("Success: Switched to 'Twenty Twenty-Five' theme.", $body['message']);
    }

    /** @param array{exit_code: int, stdout: string, stderr: string} $activate */
    private function themes(array $activate, int $isActive): Themes
    {
        $user = Mockery::mock(User::class)->makePartial();
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use ($activate, $isActive): array {
                $this->calls[] = $args;

                return match ($args[1] ?? '') {
                    'activate' => $activate,
                    'is-active' => ['exit_code' => $isActive, 'stdout' => '', 'stderr' => ''],
                    default => throw new \LogicException('Unexpected WP-CLI command: '.implode(' ', $args)),
                };
            });
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return new Themes(WpCli::for($user, null));
    }
}
