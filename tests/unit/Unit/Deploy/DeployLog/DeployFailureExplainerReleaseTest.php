<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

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
        $this->assertStringContainsString('`config/master.key`', $match['message'] ?? '');
        $this->assertStringContainsString('`bin/rails credentials:edit`', $match['message'] ?? '');
        // `bin/rails secret` prints a secret_key_base for SECRET_KEY_BASE; it does not make a credentials master key.
        $this->assertStringNotContainsString('bin/rails secret', $match['message'] ?? '');
    }

    /**
     * Rails' own refusal, `ActiveSupport::EncryptedFile::MissingKeyError`, says it differently and has to land on the
     * same rule: the advice is the same, only the app's wording around it differs.
     */
    public function test_the_rails_own_missing_encryption_key_refusal_says_the_same(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."Container project-release-run-ed63c9fa40bb Created\n"
            ."bin/rails aborted!\n"
            .'Missing encryption key to decrypt file with. Ask your team for your master key and write it to config/master.key '
            ."or put it in the ENV['RAILS_MASTER_KEY'].\n"
            ."Tasks: TOP => db:migrate\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-missing-rails-master-key', $match['rule'] ?? null);
        $this->assertStringContainsString('`bin/rails credentials:edit`', $match['message'] ?? '');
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

    /**
     * github.com/themarshallproject/klaxon: a Rails app whose production `database.yml` reads only `DATABASE_URL`,
     * deployed with none, so libpq falls back to the local Unix sockets. Monitoring fingerprint b37408ff…, Engine 2.3.0;
     * reproduced on Engine 2.4.0, which said nothing past the bare exit code.
     */
    public function test_a_release_with_no_database_address_says_to_set_one(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."Container project-release-run-6cb4a07ebcd7 Created\n"
            ."bin/rails aborted!\n"
            .'ActiveRecord::ConnectionNotEstablished: connection to server on socket "/var/run/postgresql/.s.PGSQL.5432" '
            ."failed: No such file or directory (ActiveRecord::ConnectionNotEstablished)\n"
            ."\tIs the server running locally and accepting connections on that socket?\n"
            ."connection to server on socket \"/run/postgresql/.s.PGSQL.5432\" failed: No such file or directory\n"
            ."connection to server on socket \"/tmp/.s.PGSQL.5432\" failed: No such file or directory\n"
            ."/rails/app/models/app_setting.rb:7:in 'AppSetting.default_host_exists?'\n"
            ."Tasks: TOP => db:migrate => db:load_config => environment\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-database-not-configured', $match['rule'] ?? null);
        $this->assertStringContainsString('given no database address', $match['message'] ?? '');
        $this->assertStringContainsString('Postgres server on a socket', $match['message'] ?? '');
        $this->assertStringContainsString('`postgres://user:password@localhost/dbname`', $match['message'] ?? '');
    }

    public function test_a_mysql_release_with_no_database_address_names_mysql(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."bin/rails aborted!\n"
            ."ActiveRecord::ConnectionNotEstablished: Can't connect to local MySQL server through socket "
            ."'/run/mysqld/mysqld.sock' (2) (ActiveRecord::ConnectionNotEstablished)\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-database-not-configured', $match['rule'] ?? null);
        $this->assertStringContainsString('MySQL server on a socket', $match['message'] ?? '');
        $this->assertStringContainsString('`mysql://user:password@localhost/dbname`', $match['message'] ?? '');
    }

    /**
     * github.com/rust-lang/crates.io: a Rust app whose `migrate` release needs a Postgres it does not have. Its
     * `DATABASE_URL` comes from the repository's `.env.sample` blank (the engine copies the template to `.env`), so
     * `url::Url::parse` panics and the app prints `RelativeUrlWithoutBase`. Reconstructed from Monitoring's log tail
     * and the failure signature (fingerprint 9a53645e…, Engine 2.3.0, deploy log entry 269207).
     */
    public function test_a_rust_release_with_a_blank_database_url_names_the_missing_database(): void
    {
        $output = "The Procfile release process exited with code 101; the new version was not started.\n"
            ."Network project_default Creating\n"
            ."Network project_default Created\n"
            ."Container project-release-run-dd32f905638d Creating\n"
            ."Container project-release-run-dd32f905638d Created\n"
            ."WARN crates_io::config::cdn_log_storage: Falling back to in-memory CDN log storage because /app/local_uploads does not exist\n"
            ."WARN crates_io::config::cdn_log_queue: Falling back to mocked CDN log queue\n"
            .'ERROR admin.command: panic: Process panicked: Invalid database URL: RelativeUrlWithoutBase '
            .'error.message="Invalid database URL: RelativeUrlWithoutBase" error.stack=   0: crates_io::util::tracing::install_panic_hook::{closure#0}'."\n"
            ."1: std::panicking::panic_with_hook\n"
            ."7: crates_io::db::connection_url\n"
            ."thread 'main' (1) panicked at src/db.rs:47:58:\n"
            ."Invalid database URL: RelativeUrlWithoutBase\n"
            ."note: run with `RUST_BACKTRACE=1` environment variable to display a backtrace\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-database-url-invalid', $match['rule'] ?? null);
        $this->assertStringContainsString('could not read a database address', $match['message'] ?? '');
        $this->assertStringContainsString('`DATABASE_URL`', $match['message'] ?? '');
        // The WARN lines above are what the generic rule would quote, and they are not the cause.
        $this->assertStringNotContainsString('cdn_log_storage', $match['message'] ?? '');
    }

    /** Rust's tracing prints a WARN for every setting it fell back on; a warning is never the reason a release failed. */
    public function test_a_tracing_warning_is_not_quoted_as_the_cause(): void
    {
        $output = "The Procfile release process exited with code 1; the new version was not started.\n"
            ."WARN app::config: Falling back to defaults because /app/config/local.toml does not exist\n"
            .'Error: could not connect to redis at '.TestNetwork::LOOPBACK.":6379: Connection refused\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-command-failed', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The application said: Error: could not connect to redis at '.TestNetwork::LOOPBACK.':6379: Connection refused.',
            $match['message'] ?? ''
        );
    }

    /** A Rust panic announcement names a file and line, not the cause: the panic message under it does. */
    public function test_a_rust_panic_announcement_is_not_quoted_as_the_cause(): void
    {
        $output = "The Procfile release process exited with code 101; the new version was not started.\n"
            ."thread 'main' (1) panicked at src/main.rs:12:9:\n"
            ."called `Result::unwrap()` on an `Err` value: Connection refused (os error 111)\n"
            ."note: run with `RUST_BACKTRACE=1` environment variable to display a backtrace\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('release-command-failed', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The application said: called `Result::unwrap()` on an `Err` value: Connection refused (os error 111).',
            $match['message'] ?? ''
        );
        $this->assertStringNotContainsString('panicked at src/main.rs', $match['message'] ?? '');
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
