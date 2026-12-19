<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\Requirement;
use App\Lib\Deploy\Platform\Runtime\Ruby\Gemfile;
use App\Lib\Deploy\Platform\Runtime\RubyRuntime;
use App\Lib\Deploy\Platform\Runtime\RuntimeImageCatalog;
use App\Lib\Deploy\Platform\Strategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which Ruby a project needs.
 *
 * Ruby is stricter than most about this: a Gemfile.lock resolved under 3.3
 * will refuse to install under 3.2, and native gem extensions are compiled
 * per minor. So the project's own `.ruby-version` is the first thing asked,
 * and the answer has to survive the several ways people write that file.
 */
class RubyRuntimeTest extends TestCase
{
    private string $dir = '';

    private RubyRuntime $runtime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = new RubyRuntime();
        $this->dir = sys_get_temp_dir() . '/pa-ruby-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        // scandir rather than glob: `.ruby-version` is a dotfile, and glob
        // would leave it behind and fail the rmdir.
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->dir . '/' . $entry);
            }
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->dir . '/' . $name, $contents);
    }

    private function resolve(): ?Requirement
    {
        $files = [];
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $files[strtolower($entry)] = true;
            }
        }

        return $this->runtime->resolve(ProjectContext::make($this->dir, $files));
    }

    public function test_a_project_with_no_gemfile_is_not_a_ruby_project(): void
    {
        $this->write('main.rb', 'puts "hi"');

        $this->assertNull($this->resolve());
    }

    public function test_the_projects_declared_version_is_used(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('.ruby-version', "3.4.1\n");

        $requirement = $this->resolve();

        $this->assertSame('3.4.1', $requirement->version);
        $this->assertSame('.ruby-version', $requirement->source);
        $this->assertSame('ruby:3.4.1-slim-bookworm', $this->runtime->image($requirement));
    }

    public function test_an_engine_prefixed_version_is_read(): void
    {
        // rbenv and rvm both write `ruby-3.3.0` into that file.
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('.ruby-version', "ruby-3.3.0\n");

        $this->assertSame('3.3.0', $this->resolve()->version);
    }

    public function test_a_comment_after_the_version_is_dropped(): void
    {
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('.ruby-version', "3.3.0 # pinned for the native gems\n");

        $this->assertSame('3.3.0', $this->resolve()->version);
    }

    public function test_the_raw_declaration_is_kept_as_the_constraint(): void
    {
        // What the project literally wrote, for the report - separate from
        // the version the engine resolved it to.
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('.ruby-version', "ruby-3.3.0\n");

        $this->assertSame('ruby-3.3.0', $this->resolve()->constraint);
    }

    public function test_a_dockerfiles_base_image_is_consulted_next(): void
    {
        // A project that pinned its Ruby in a Dockerfile rather than a
        // version file said which one it wants just as clearly.
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('Dockerfile', "FROM ruby:3.2.2-slim\nWORKDIR /app\n");

        $requirement = $this->resolve();

        $this->assertSame('3.2.2', $requirement->version);
        $this->assertStringContainsString('Dockerfile', $requirement->source);
    }

    public function test_a_version_file_beats_a_dockerfile(): void
    {
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('.ruby-version', '3.4.1');
        $this->write('Dockerfile', 'FROM ruby:3.2.2-slim');

        $this->assertSame('3.4.1', $this->resolve()->version);
    }

    public function test_a_dockerfile_on_another_base_says_nothing_about_ruby(): void
    {
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('Dockerfile', "FROM debian:bookworm\nRUN apt-get install -y ruby\n");

        $requirement = $this->resolve();

        $this->assertSame(RubyRuntime::DEFAULT_MINOR, $requirement->version);
        $this->assertSame('engine default', $requirement->source);
    }

    public function test_a_project_that_says_nothing_gets_the_engines_default(): void
    {
        $this->write('Gemfile', 'source "https://rubygems.org"');

        $requirement = $this->resolve();

        $this->assertSame(RubyRuntime::DEFAULT_MINOR, $requirement->version);
        $this->assertSame('', $requirement->constraint);
        $this->assertSame(RubyRuntime::IMAGE, $this->runtime->image($requirement));
    }

    public function test_the_default_is_one_the_engine_seeds_into_accounts(): void
    {
        // A default outside the seeded set is a cold image pull on every
        // Ruby deploy.
        $this->assertContains(RubyRuntime::DEFAULT_MINOR, RubyRuntime::MINORS);
    }

    public function test_an_empty_version_file_is_treated_as_absent(): void
    {
        $this->write('Gemfile', 'source "https://rubygems.org"');
        $this->write('.ruby-version', "\n");

        $this->assertSame('engine default', $this->resolve()->source);
    }

    // One answer for the deploy and the manifest layer: each case below is a
    // place two separate resolvers could disagree.

    /**
     * rbenv and rvm both write the prefixed form, which the deploy image must
     * strip too: `ruby:ruby-3.3.0-slim-bookworm` is a tag no registry has.
     */
    public function test_the_rbenv_prefix_is_stripped_for_the_deploy_image_too(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('.ruby-version', "ruby-3.3.0\n");

        $this->assertSame('ruby:3.3.0-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    /**
     * A floor is not a version: Huginn's Gemfile says `ruby ">=3.4.0"`, and
     * `ruby:3.4.0-slim-bookworm` is a tag the official image has pruned.
     */
    public function test_a_floor_constraint_resolves_to_its_minor_line(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\nruby '>=3.4.0'\n");

        $requirement = $this->resolve();

        $this->assertSame('3.4', $requirement?->version);
        $this->assertSame('ruby:3.4-slim-bookworm', $this->runtime->image($requirement));
    }

    public function test_a_pessimistic_constraint_resolves_to_its_minor_line(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\nruby '~> 3.4.0'\n");

        $this->assertSame('3.4', $this->resolve()?->version);
    }

    /** `= 3.4.0` asks for that patch and means it. */
    public function test_an_exact_constraint_keeps_its_patch(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\nruby '= 3.4.0'\n");

        $this->assertSame('3.4.0', $this->resolve()?->version);
    }

    /** A constraint the default already satisfies is not moved at all. */
    public function test_a_satisfied_constraint_leaves_the_default_alone(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\nruby '>= 3.2'\n");

        $this->assertSame(RubyRuntime::DEFAULT_MINOR, $this->resolve()?->version);
    }

    /**
     * Rails has generated `ARG RUBY_VERSION=` since 7.1, and its FROM line then
     * names no version at all, so the ARG is what states the Ruby.
     */
    public function test_the_rails_generated_arg_is_read(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('Dockerfile', "ARG RUBY_VERSION=3.2.2\nFROM docker.io/library/ruby:\$RUBY_VERSION-slim\n");

        $requirement = $this->resolve();

        $this->assertSame('3.2.2', $requirement?->version);
        $this->assertSame('ruby:3.2.2-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    public function test_a_quoted_arg_is_read(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('Dockerfile', "ARG RUBY_VERSION=\"3.4.1\"\nFROM ruby:\$RUBY_VERSION\n");

        $this->assertSame('ruby:3.4.1-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    public function test_a_production_dockerfile_is_read_for_the_deploy_image_too(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('Dockerfile.prod', "FROM ruby:3.2.2-slim\n");

        $this->assertSame('ruby:3.2.2-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    /**
     * resolve() answers "is this project mine" and a directory with no Gemfile
     * is not a Ruby application. imageFor() answers a different question, asked
     * by callers already inside a Ruby deploy, so it always has an answer.
     */
    public function test_only_resolve_requires_a_gemfile(): void
    {
        $this->write('.ruby-version', "3.4.1\n");

        $this->assertNull($this->resolve());
        $this->assertSame('ruby:3.4.1-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    public function test_the_declared_version_wins_over_the_supported_set(): void
    {
        // 3.1 is end of life and deliberately not in minors(). Substituting a
        // version the engine prefers would break the install outright: a
        // Gemfile.lock resolved under 3.1 refuses to install under 3.3, and
        // native extensions are compiled per minor. Better an unwarmed pull.
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('.ruby-version', "3.1.3\n");

        $this->assertNotContains('3.1', RubyRuntime::minors());
        // Docker Hub has bookworm images from 3.1.4 on; 3.1.3 is published on bullseye.
        $this->assertSame('ruby:3.1.3-slim-bullseye', RubyRuntime::imageFor($this->context()));
    }

    /**
     * Docker Hub publishes no bookworm image of a Ruby released before bookworm existed, so `<version>-slim-bookworm`
     * is a 404 for every 2.x and 3.0 and for 3.1 before 3.1.4 and 3.2 before 3.2.2: the deploy failed at its first
     * FROM although the version is published on an older Debian.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function publishedVariants(): array
    {
        return [
            'ekylibre: 2.6.6, not on bullseye' => ['2.6.6', 'ruby:2.6.6-slim-buster'],
            'metaflop: 2.7.7' => ['2.7.7', 'ruby:2.7.7-slim-bullseye'],
            '2.6.10, on both' => ['2.6.10', 'ruby:2.6.10-slim-bullseye'],
            '2.5.9' => ['2.5.9', 'ruby:2.5.9-slim-buster'],
            '3.0.5' => ['3.0.5', 'ruby:3.0.5-slim-bullseye'],
            '3.0.1, buster only' => ['3.0.1', 'ruby:3.0.1-slim-buster'],
            '3.1.3' => ['3.1.3', 'ruby:3.1.3-slim-bullseye'],
            '3.1.4, the first bookworm 3.1' => ['3.1.4', 'ruby:3.1.4-slim-bookworm'],
            '3.2.1' => ['3.2.1', 'ruby:3.2.1-slim-bullseye'],
            '3.2.2, the first bookworm 3.2' => ['3.2.2', 'ruby:3.2.2-slim-bookworm'],
            'a 2.7 minor tag' => ['2.7', 'ruby:2.7-slim-bullseye'],
            'a 2.5 minor tag' => ['2.5', 'ruby:2.5-slim-buster'],
            'a 3.1 minor tag tracks bookworm' => ['3.1', 'ruby:3.1-slim-bookworm'],
            'current Ruby is unchanged' => ['3.3.6', 'ruby:3.3.6-slim-bookworm'],
            'a future minor is unchanged' => ['3.5.0', 'ruby:3.5.0-slim-bookworm'],
            'Ruby 4 is unchanged' => ['4.0.1', 'ruby:4.0.1-slim-bookworm'],
            'a major alone is unchanged' => ['3', 'ruby:3-slim-bookworm'],
            'stretch only: no older variant we serve' => ['2.3.8', 'ruby:2.3.8-slim-bookworm'],
            'a release never published' => ['2.7.9', 'ruby:2.7.9-slim-bookworm'],
            'a preview is left alone' => ['3.4.0-preview1', 'ruby:3.4.0-preview1-slim-bookworm'],
        ];
    }

    #[DataProvider('publishedVariants')]
    public function test_a_ruby_without_a_bookworm_image_gets_the_newest_variant_that_has_it(string $version, string $image): void
    {
        $this->assertSame($image, RubyRuntime::imageTag($version));
        $this->assertSame($image, $this->runtime->image(new Requirement('ruby', $version, '', 'test')));
    }

    public function test_an_old_ruby_version_file_reaches_the_deploy_image(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('.ruby-version', "2.6.6\n");

        $this->assertSame('ruby:2.6.6-slim-buster', RubyRuntime::imageFor($this->context()));
    }

    /** An operator who points the catalogue at their own Ruby image gets it, old version or not. */
    public function test_an_image_the_operator_configured_is_not_moved_to_an_older_variant(): void
    {
        $catalogue = tempnam(sys_get_temp_dir(), 'pa-images-');
        file_put_contents($catalogue, "runtimes:\n  ruby:\n    image:\n      from: \"registry.example/ruby:{version}\"\n");
        RuntimeImageCatalog::flush();
        RuntimeImageCatalog::useConfig($catalogue);
        try {
            $this->assertSame('registry.example/ruby:2.7.7', RubyRuntime::imageTag('2.7.7'));
        } finally {
            RuntimeImageCatalog::useConfig(null);
            RuntimeImageCatalog::flush();
            unlink($catalogue);
        }
    }

    public function test_the_lockfiles_bundler_version_is_read(): void
    {
        $this->assertSame('2.4.21', Gemfile::fromContents('', "GEM\n  specs:\n\nBUNDLED WITH\n   2.4.21\n")->bundledWith());
        $this->assertSame('2.1.4', Gemfile::fromContents('', "RUBY VERSION\n   ruby 2.7.7p221\n\nBUNDLED WITH\n  2.1.4")->bundledWith());
        $this->assertNull(Gemfile::fromContents('', "GEM\n  specs:\n")->bundledWith());
        $this->assertNull(Gemfile::fromContents('', "BUNDLED WITH\n   2.4; rm -rf /\n")->bundledWith());
    }

    public function test_only_a_ruby_before_3_1_installs_the_locked_bundler(): void
    {
        $gemfile = Gemfile::fromContents("source 'x'\n", "GEM\n\nBUNDLED WITH\n   2.4.12\n");

        $this->assertSame('2.4.12', RubyRuntime::lockedBundler('2.6.6', $gemfile));
        $this->assertSame('2.4.12', RubyRuntime::lockedBundler('3.0', $gemfile));
        $this->assertNull(RubyRuntime::lockedBundler('3.1.3', $gemfile));
        $this->assertNull(RubyRuntime::lockedBundler('3.3.6', $gemfile));
        $this->assertNull(RubyRuntime::lockedBundler('2.7.7', Gemfile::fromContents("source 'x'\n")));
    }

    /** Only bookworm has a trixie twin to swap to; an older variant is kept. */
    public function test_an_older_variant_is_never_swapped_for_trixie(): void
    {
        $this->assertNull(RubyRuntime::newerGlibcImage('ruby:2.7.7-slim-bullseye'));
        $this->assertNull(RubyRuntime::newerGlibcImage('ruby:2.6.6-slim-buster'));
    }

    public function test_a_project_stating_nothing_gets_the_configured_default(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");

        $this->assertSame(
            'ruby:' . RubyRuntime::defaultMinor() . '-slim-bookworm',
            RubyRuntime::imageFor($this->context())
        );
    }

    /** The same context resolve() builds, so both halves see one project. */
    private function context(): ProjectContext
    {
        $files = [];
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $files[strtolower($entry)] = true;
            }
        }

        return ProjectContext::make($this->dir, $files);
    }

    // The Gemfile's own `ruby` directive

    /**
     * A Gemfile pinning a version exactly is read too: bundler refuses any
     * other (`Your Ruby version is 3.3.0, but your Gemfile specified 3.2.2`).
     */
    public function test_an_exact_gemfile_pin_is_honoured(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\nruby '3.2.2'\n");

        $requirement = $this->resolve();

        $this->assertSame('3.2.2', $requirement?->version);
        $this->assertSame('Gemfile ruby directive', $requirement?->source);
        $this->assertSame('ruby:3.2.2-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    /**
     * A range constrains rather than dictates. heroku/ruby-getting-started
     * says `>= 3.2, < 4.0`, which the engine default already satisfies —
     * moving to the range's floor would hand the project an older Ruby than
     * either it or the engine asked for.
     */
    public function test_a_satisfied_range_leaves_the_chosen_version_alone(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '>= 3.2', '< 4.0'\n");

        $this->assertSame(RubyRuntime::defaultMinor(), $this->resolve()?->version);
    }

    public function test_a_ruby_version_file_that_satisfies_the_gemfile_still_wins(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '>= 3.2'\n");
        $this->write('.ruby-version', "3.4.5\n");

        $requirement = $this->resolve();

        $this->assertSame('3.4.5', $requirement?->version);
        $this->assertSame('.ruby-version', $requirement?->source);
        // Both statements are reported: showing one alone makes the other look
        // absent.
        $this->assertStringContainsString('3.4.5', (string) $requirement?->constraint);
        $this->assertStringContainsString('>= 3.2', (string) $requirement?->constraint);
    }

    /**
     * When the two disagree the Gemfile has to win, because bundler enforces
     * it and the deploy fails otherwise.
     */
    public function test_the_gemfile_overrides_a_version_file_it_forbids(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '3.4.1'\n");
        $this->write('.ruby-version', "3.2\n");

        $this->assertSame('3.4.1', $this->resolve()?->version);
    }

    public function test_a_twiddle_constraint_is_honoured(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '~> 3.3.0'\n");

        // `3.3` rather than `3.3.0`: both honour the constraint, and only one
        // of them is a tag Docker Hub still has. See the floor tests above.
        $this->assertSame('3.3', $this->resolve()?->version);
    }

    /** RubyGems reads `~> 3` as `>= 3, < 4`, so bundler refuses a 4.0.1 the version file asks for. */
    public function test_a_major_twiddle_forbids_the_next_major(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '~> 3'\n");
        $this->write('.ruby-version', "4.0.1\n");

        $this->assertSame('3', $this->resolve()?->version);
        $this->assertSame('Gemfile ruby directive', $this->resolve()?->source);
        $this->assertSame('ruby:3-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    public function test_a_major_twiddle_allows_any_release_of_its_major(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '~> 3'\n");
        $this->write('.ruby-version', "3.4.5\n");

        $this->assertSame('3.4.5', $this->resolve()?->version);
    }

    /**
     * A floor that is not the start of its line keeps every digit: the minor
     * line's latest patch could be below it, which would be a Ruby older than
     * the project said it could run on.
     */
    public function test_a_floor_below_its_own_line_is_not_collapsed(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '~> 3.4.9'\n");

        $this->assertSame('3.4.9', $this->resolve()?->version);
    }

    /**
     * `ruby file: '.ruby-version'` is a pointer, not a constraint, and it
     * points at something already read first.
     */
    public function test_a_gemfile_deferring_to_the_version_file_changes_nothing(): void
    {
        $this->write('Gemfile', "source 'x'\nruby file: '.ruby-version'\n");
        $this->write('.ruby-version', "3.4.5\n");

        $requirement = $this->resolve();

        $this->assertSame('3.4.5', $requirement?->version);
        $this->assertSame('.ruby-version', $requirement?->source);
    }

    /**
     * resolve() and imageFor() must never disagree — that split is what
     * folding Ruby\RubyImage into this class existed to end, and the Gemfile
     * directive is exactly the kind of addition that could reopen it.
     */
    public function test_both_entry_points_agree_about_the_gemfile(): void
    {
        $this->write('Gemfile', "source 'x'\nruby '3.2.2'\n");

        $this->assertSame(
            (new RubyRuntime())->image($this->resolve()),
            RubyRuntime::imageFor($this->context())
        );
    }

    /**
     * libv8-node 24.12's Linux prebuild references `__isoc23_strtoll` (glibc 2.38), so on bookworm's 2.36
     * greasyfork-org/greasyfork and openjournals/joss built, then restart-looped at
     * `mini_racer_extension.so: undefined symbol: __isoc23_strtoll`. Debian 13 carries glibc 2.41.
     */
    public function test_a_lockfile_with_libv8_node_24_12_gets_the_trixie_image(): void
    {
        $this->write('Gemfile', "source 'x'\ngem 'mini_racer'\n");
        $this->write('.ruby-version', "3.4.7\n");
        $this->write('Gemfile.lock', "GEM\n  specs:\n    libv8-node (24.12.0)\n    libv8-node (24.12.0-x86_64-linux)\n"
            . "    mini_racer (0.22.2)\n      libv8-node (~> 24.12.0)\n");

        $this->assertSame('ruby:3.4.7-slim-trixie', RubyRuntime::imageFor($this->context()));
        $this->assertSame(['ruby:3.4.7-slim-trixie'], Images::preloadImagesFor(Strategies::RUBY, null, $this->dir));
    }

    /** 24.1 still loads on glibc 2.36, and a lockfile without libv8-node changes nothing. */
    public function test_an_older_libv8_node_keeps_the_bookworm_image(): void
    {
        $this->write('Gemfile', "source 'x'\ngem 'mini_racer'\n");
        $this->write('.ruby-version', "3.4.7\n");
        $this->write('Gemfile.lock', "GEM\n  specs:\n    libv8-node (24.1.0.0-x86_64-linux)\n    mini_racer (0.19.0)\n");

        $this->assertSame('ruby:3.4.7-slim-bookworm', RubyRuntime::imageFor($this->context()));
    }

    /** Only the official bookworm tag has a trixie twin; an operator's own image is left alone. */
    public function test_only_an_official_bookworm_tag_is_swapped(): void
    {
        $this->assertSame('ruby:4.0.1-slim-trixie', RubyRuntime::newerGlibcImage('ruby:4.0.1-slim-bookworm'));
        $this->assertSame('ruby:3.3-slim-trixie', RubyRuntime::newerGlibcImage('docker.io/library/ruby:3.3-slim-bookworm'));
        $this->assertNull(RubyRuntime::newerGlibcImage('registry.example/ruby:3.3-slim-bookworm'));
        $this->assertNull(RubyRuntime::newerGlibcImage('ruby:3.3-alpine'));
    }

    /** Docker Hub has trixie images only from 3.2.9, 3.3.9 and 3.4.5 on; a tag that does not exist fails the build. */
    public function test_a_ruby_without_a_trixie_image_keeps_the_bookworm_one(): void
    {
        foreach (['3.1', '3.1.7', '3.2.8', '3.3.4', '3.4.4'] as $version) {
            $this->assertNull(RubyRuntime::newerGlibcImage("ruby:{$version}-slim-bookworm"), $version);
        }
        foreach (['3.2', '3.2.9', '3.3.10', '3.4.5', '4.0', '4'] as $version) {
            $this->assertSame("ruby:{$version}-slim-trixie", RubyRuntime::newerGlibcImage("ruby:{$version}-slim-bookworm"));
        }
    }
}
