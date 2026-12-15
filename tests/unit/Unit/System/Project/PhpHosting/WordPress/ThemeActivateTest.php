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
 * activated"; one that does not keeps WP-CLI's error. A theme whose PHP fails when WordPress loads it is refused
 * before the switch, and a theme that fails while active can still be switched away from.
 */
class ThemeActivateTest extends TestCase
{
    private const PATH = '--path=/home/alice/example.test/public_html';

    private const OK = ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];

    private const COULD_NOT_SWITCH = ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Could not switch to 'Twenty Twenty-Five' theme."];

    private const THEME_FATAL = [
        'exit_code' => 1,
        'stdout' => '',
        'stderr' => 'Error: There has been a critical error on this website. Uncaught Error: Call to undefined function broken_call() in /home/alice/example.test/public_html/wp-content/themes/broken/functions.php:2',
    ];

    private const SWITCHED = ['exit_code' => 0, 'stdout' => "Success: Switched to 'Twenty Twenty-Five' theme.\n", 'stderr' => ''];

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
        $this->assertContains(['theme', 'is-active', 'twentytwentyfive', self::PATH], $this->calls);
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
        $body = $this->themes(activate: self::SWITCHED, isActive: 0)->activate('twentytwentyfive');

        $this->assertSame("Success: Switched to 'Twenty Twenty-Five' theme.", $body['message']);
        $this->assertSame([['theme', 'activate', 'twentytwentyfive', self::PATH]], $this->activations());
    }

    public function test_the_theme_is_loaded_as_the_active_one_before_the_switch(): void
    {
        $this->themes(activate: self::SWITCHED, isActive: 0)->activate('twentytwentyfive');

        $this->assertSame(
            ['theme', 'is-installed', 'twentytwentyfive', '--exec='.Themes::previewing('twentytwentyfive'), self::PATH],
            $this->calls[0] ?? null,
        );
    }

    public function test_a_theme_that_fails_when_loaded_is_refused_before_the_switch(): void
    {
        try {
            $this->themes(activate: self::SWITCHED, isActive: 1, previewed: self::THEME_FATAL)->activate('broken');
            $this->fail('A theme that fails when loaded was activated');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringStartsWith("Theme 'broken' was not activated: WordPress fails when it loads the theme.", $e->getMessage());
            $this->assertStringContainsString('Call to undefined function broken_call()', $e->getMessage());
        }

        $this->assertSame(['theme', 'is-installed', 'broken', '--skip-themes', self::PATH], $this->calls[1] ?? null);
        $this->assertSame([], $this->activations(), 'the switch ran');
    }

    public function test_a_site_that_fails_without_any_theme_is_left_to_the_switch(): void
    {
        $pluginFatal = ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: There has been a critical error on this website.'];
        try {
            $this->themes(activate: $pluginFatal, isActive: 1, previewed: $pluginFatal, withoutThemes: $pluginFatal, withoutActiveTheme: $pluginFatal)
                ->activate('twentytwentyfive');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: There has been a critical error on this website.', $e->getMessage());
        }

        $this->assertNotSame([], $this->activations());
    }

    public function test_a_theme_that_fails_while_active_is_switched_away_from_without_loading_it(): void
    {
        $body = $this->themes(activate: self::THEME_FATAL, isActive: 1, withoutActiveTheme: self::SWITCHED)->activate('twentytwentyfive');

        $this->assertSame(['theme' => 'twentytwentyfive', 'message' => "Success: Switched to 'Twenty Twenty-Five' theme."], $body);
        $this->assertSame(
            [['theme', 'activate', 'twentytwentyfive', self::PATH], ['theme', 'activate', 'twentytwentyfive', '--skip-themes', self::PATH]],
            $this->activations(),
        );
    }

    public function test_a_switch_that_fails_without_the_active_theme_too_keeps_the_first_error(): void
    {
        try {
            $this->themes(activate: self::THEME_FATAL, isActive: 1, withoutActiveTheme: self::COULD_NOT_SWITCH)->activate('twentytwentyfive');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringContainsString('Call to undefined function broken_call()', $e->getMessage());
        }
    }

    public function test_the_preview_is_valid_php_for_any_slug(): void
    {
        foreach (['twentytwentyfive', "o'brien", 'back\\slash', '"; exit; //'] as $slug) {
            $code = Themes::previewing($slug);

            token_get_all('<?php '.$code, TOKEN_PARSE);
            $this->assertStringContainsString(var_export($slug, true), $code, $slug);
            $this->assertStringContainsString("'pre_option_stylesheet'", $code);
            $this->assertStringContainsString("'pre_option_template'", $code);
        }
    }

    /** @return list<list<string>> */
    private function activations(): array
    {
        return array_values(array_filter($this->calls, static fn (array $args): bool => ($args[1] ?? '') === 'activate'));
    }

    /**
     * @param  array{exit_code: int, stdout: string, stderr: string}  $activate
     * @param  array{exit_code: int, stdout: string, stderr: string}  $previewed  the theme loaded as the active one
     * @param  array{exit_code: int, stdout: string, stderr: string}  $withoutThemes  WordPress loaded without any theme
     * @param  array{exit_code: int, stdout: string, stderr: string}  $withoutActiveTheme  the switch made again with --skip-themes
     */
    private function themes(
        array $activate,
        int $isActive,
        array $previewed = self::OK,
        array $withoutThemes = self::OK,
        array $withoutActiveTheme = self::COULD_NOT_SWITCH,
    ): Themes {
        $user = Mockery::mock(User::class)->makePartial();
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use ($activate, $isActive, $previewed, $withoutThemes, $withoutActiveTheme): array {
                $this->calls[] = $args;
                $skipsThemes = in_array('--skip-themes', $args, true);

                return match ($args[1] ?? '') {
                    'activate' => $skipsThemes ? $withoutActiveTheme : $activate,
                    'is-installed' => $skipsThemes ? $withoutThemes : $previewed,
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
