<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;

/**
 * A Procfile `release:` line that exits non-zero. The engine's own sentence for it only says the release failed, so
 * the cause has to come from what the app printed under it. The samples are the ones Monitoring grouped as
 * problem group b1090c6ba3dfa2d1 (Engine 2.3.0), where the failure carried no rule and no sentence.
 */
class DeployFailureExplainerReleaseTest extends TestCase
{
    /** github.com/AllYourBot/hostedgpt: `db:prepare` in the release refuses to run without the master key. */
    public function test_a_release_without_the_rails_master_key_says_how_to_set_it(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."Network project_default Creating\n"
            ."Network project_default Created\n"
            ."Container project-release-run-ed63c9fa40bb Created\n"
            ."bin/rails aborted!\n"
            ."###############################################################################################\n"
            ."## ERROR: You are running in production but RAILS_MASTER_KEY is not set!\n"
            ."## If you are on Render go to: Dashboard > (your web service) > Environment > Add Environment Variable\n"
            ."###############################################################################################\n"
            ."/rails/lib/tasks/db/prepare.rake:74:in 'Object#ensure_master_key'\n"
            ."Tasks: TOP => db:prepare => db:setup_encryption\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-missing-rails-master-key', $match['rule'] ?? null);
        $this->assertStringContainsString('production without RAILS_MASTER_KEY', $match['message'] ?? '');
        $this->assertStringContainsString("application's environment variables", $match['message'] ?? '');
    }

    /** github.com/solectrus/solectrus: `db:migrate` in the release cannot resolve the host its `.env` names. */
    public function test_a_release_whose_database_host_does_not_resolve_names_the_host(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."Container project-redis-1 Created\n"
            ."Container project-redis-1 Started\n"
            ."Container project-release-run-ed63c9fa40bb Created\n"
            ."bin/rails aborted!\n"
            ."ActiveRecord::DatabaseConnectionError: There is an issue connecting to your database with your username/password, username: postgres. (ActiveRecord::DatabaseConnectionError)\n"
            ."Please check your database configuration to ensure the username/password are valid.\n"
            ."Caused by:\n"
            ."PG::ConnectionBad: could not translate host name \"postgresql\" to address: Name has no usable address (PG::ConnectionBad)\n"
            ."Tasks: TOP => db:migrate\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-database-host-unresolved', $match['rule'] ?? null);
        $this->assertStringContainsString('host `postgresql`', $match['message'] ?? '');
    }

    /** github.com/rughh/on_ruby: a Dockerfile that sets `BUNDLE_PATH` and never installs the bundle, so the release's `bundle exec` finds no gems. */
    public function test_a_release_whose_image_lacks_the_bundle_points_at_the_dockerfile(): void
    {
        // Monitoring fingerprint 79a0a27a…, Engine 2.3.0, exactly as Monitoring stored it: the gem list is cut
        // off mid-entry and `<ip>` is its redaction of the Rails version.
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."bundler: failed to load command: rake (/usr/local/bin/rake)\n"
            ."/usr/local/lib/ruby/site_ruby/4.0.0/bundler/definition.rb:817:in 'Bundler::Definition#materialize': "
            .'Could not find rails-<ip>, json-2.21.2, acts_as_api-1.0.1, addressable-2.9.2, administrate-1.0.0, '
            .'appsignal-4.10.3, decent_exposure-3.0.4, dotenv-rails-3.1.7, geocoder-1.8.5, kaminari-1.2.2, '
            .'link_thumbnailer-3.4.0, omniauth-2.3.1, omniauth-rails_csrf_protection-1.0.2, omniauth-github-2.0.1, '
            ."omniauth-google-oauth2-1.2.2, pg-1.4.6, public_suffix-7.0.5, puma-…\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-bundler-missing-gems', $match['rule'] ?? null);
        $this->assertStringContainsString('image does not contain the gems its lockfile requires', $match['message'] ?? '');
        $this->assertStringContainsString('Add `bundle install` to the Dockerfile', $match['message'] ?? '');
    }

    /** A bundler announcement is not the diagnosis: the line under it is what the generic rule quotes. */
    public function test_a_bare_bundler_announcement_is_not_quoted_as_the_cause(): void
    {
        $output = "The Procfile release process exited with code 127; the new version was not started.\n"
            ."bundler: command not found: rails\n"
            ."Install missing gem executables with `bundle install`\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-command-failed', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The application said: Install missing gem executables with `bundle install`.',
            $match['message'] ?? ''
        );
        $this->assertStringNotContainsString('bundler: command not found', $match['message'] ?? '');
    }

    /** A Django app whose migrate cannot see its tables: nothing to name beyond its own line. */
    public function test_any_other_failed_release_quotes_what_the_application_said(): void
    {
        $output = "The Procfile release process exited with code 2; the new version was not started.\n"
            ."Container project-db-1 Started\n"
            ."Traceback (most recent call last):\n"
            ."django.db.utils.OperationalError: no such table: auth_user\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-command-failed', $match['rule'] ?? null);
        // The compose lines come first in the log and must not be quoted as the cause.
        $this->assertStringContainsString(
            'The application said: django.db.utils.OperationalError: no such table: auth_user.',
            $match['message'] ?? ''
        );
        $this->assertStringContainsString('exited with code 2', $match['message'] ?? '');
    }

    public function test_a_release_that_printed_nothing_still_says_it_failed(): void
    {
        $match = DeployFailureExplainer::match(
            "The Procfile release process exited with code 137; the new version was not started.\n"
        );

        $this->assertSame('release-command-failed', $match['rule'] ?? null);
        $this->assertStringContainsString('printed nothing about why', $match['message'] ?? '');
    }

    /** A release starts its dependencies, and the rule naming a stopped service says more than the release does. */
    public function test_a_dependency_the_release_could_not_start_keeps_its_own_rule(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."error: service db did not start (unhealthy)\n";

        $this->assertSame('dependency-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
    }
}
