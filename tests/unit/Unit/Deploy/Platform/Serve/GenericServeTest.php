<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\GenericServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/**
 * A static build is served from the one folder it wrote an index.html into, where it wrote it: jaeger-ui built
 * packages/jaeger-ui/build and dashi-taskboard dist/web while the recipe predicted `dist`.
 */
class GenericServeTest extends TestCase
{
    use BuiltTree;

    private const VITE = ['strategy' => 'vite', 'runtime' => 'nginx', 'output_directory' => 'dist'];

    public function test_the_predicted_folder_the_build_wrote_is_served(): void
    {
        $this->built('dist/index.html');
        $this->built('other/index.html');

        $plan = $this->resolve(self::VITE);

        $this->assertSame(['nginx', 'dist', ServePlan::SITE_SPA], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame('Serving dist/ as a single-page app: the build wrote dist/index.html', $plan->describe(self::VITE));
    }

    public function test_a_workspace_members_output_is_served_where_it_was_written(): void
    {
        $this->put('packages/jaeger-ui/index.html');
        $this->built('packages/jaeger-ui/build/index.html');

        $plan = $this->resolve(self::VITE);

        $this->assertSame('packages/jaeger-ui/build', $plan->root);
        $this->assertSame('the build wrote packages/jaeger-ui/build/index.html', $plan->reason);
        $this->assertDirectoryDoesNotExist($this->dir.'/dist');
    }

    public function test_an_output_inside_the_predicted_folder_is_served_as_it_is(): void
    {
        $this->built('dist/cli.js');
        $this->built('dist/web/index.html');

        $this->assertSame('dist/web', $this->resolve(self::VITE)->root);
        $this->assertFileExists($this->dir.'/dist/cli.js');
    }

    public function test_an_output_around_a_nested_prediction_is_served(): void
    {
        $this->built('build/index.html');

        $this->assertSame('build', $this->resolve(['output_directory' => 'build/client'] + self::VITE)->root);
    }

    public function test_several_new_pages_are_named_rather_than_guessed(): void
    {
        $this->built('apps/a/dist/index.html');
        $this->built('apps/b/dist/index.html');

        $this->expectExceptionMessage(
            'Static build finished but dist/index.html is missing; the build wrote index.html in several directories: apps/a/dist, apps/b/dist'
        );

        $this->resolve(self::VITE);
    }

    public function test_only_old_pages_fail_as_before(): void
    {
        $this->put('web/index.html');
        $this->built('public/index.html');

        $this->expectExceptionMessage('Static build finished but dist/index.html is missing');

        $this->resolve(self::VITE);
    }

    /** A build that copies with times preserved leaves the page it served before. */
    public function test_a_predicted_page_the_build_kept_is_served(): void
    {
        $this->put('dist/index.html');

        $plan = $this->resolve(self::VITE);

        $this->assertSame('dist', $plan->root);
        $this->assertSame('dist/index.html is there, though this build did not write it', $plan->reason);
    }

    public function test_a_fresh_page_elsewhere_wins_over_a_stale_prediction(): void
    {
        $this->put('dist/index.html');
        $this->built('site/index.html');

        $this->assertSame('site', $this->resolve(self::VITE)->root);
    }

    public function test_a_site_generators_pages_are_a_site_of_pages(): void
    {
        $this->built('public/index.html');

        $plan = $this->resolve(['strategy' => 'hugo', 'runtime' => 'nginx', 'output_directory' => 'public']);

        $this->assertSame(['public', ServePlan::SITE_PAGES], [$plan->root, $plan->site]);
    }

    public function test_the_static_strategy_serves_the_checkout_itself(): void
    {
        $this->put('index.html');

        $this->assertSame('.', $this->resolve(['strategy' => 'static', 'runtime' => 'nginx'])->root);
    }

    public function test_the_checkout_is_never_taken_for_a_build_that_wrote_elsewhere(): void
    {
        $this->built('site/index.html');

        $this->expectExceptionMessage('Static build finished but ./index.html is missing');

        $this->resolve(['strategy' => 'static', 'runtime' => 'nginx']);
    }

    public function test_a_process_is_served_as_the_recipe_declares(): void
    {
        $decision = ['strategy' => 'express', 'runtime' => 'node', 'output_directory' => 'dist', 'start_command' => 'npm run start'];

        $plan = $this->resolve($decision);

        $this->assertSame(['node', null], [$plan->runtime, $plan->root]);
        $this->assertSame($decision, $plan->applyTo($decision));
        $this->assertSame("Running npm run start: the recipe's own start command", $plan->describe($decision));
    }

    public function test_an_app_roots_folder_is_named_from_the_checkout(): void
    {
        $this->built('web/dist/index.html');

        $this->assertSame('web/dist', (new GenericServe)->resolve($this->buildOf(self::VITE, 'web'))->root);
    }

    public function test_an_app_roots_folder_is_recorded_below_the_app_root(): void
    {
        $this->built('docs/_site/index.html');
        $decision = ['app_root' => 'docs', 'output_directory' => '_site'] + self::VITE;

        $plan = (new GenericServe)->resolve($this->buildOf($decision, 'docs'));

        $this->assertSame('_site', $plan->applyTo($decision)['output_directory']);
        $this->assertStringStartsWith('Serving docs/_site/ as', $plan->describe($decision));
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new GenericServe)->resolve($this->buildOf($decision));
    }
}
