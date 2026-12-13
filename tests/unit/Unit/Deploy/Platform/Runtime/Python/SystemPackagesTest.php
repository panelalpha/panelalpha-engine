<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\CacheManager\BuiltImage;
use App\Lib\Deploy\CacheManager\PythonBaseImage;
use App\Lib\Deploy\Platform\Runtime\Python\SystemPackages;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemPackagesFixtures;

/**
 * What a Python image needs installed before pip can build anything: with no wheel for the interpreter, pip falls back
 * to C sources (`psycopg2-binary` needs `pg_config`), and python:3.12-slim has neither a compiler nor libpq headers.
 */
class SystemPackagesTest extends TestCase
{
    use SystemPackagesFixtures;

    public function test_a_compiler_is_always_present(): void
    {
        $packages = SystemPackages::for(["flask\n"]);

        $this->assertContains('build-essential', $packages);
        // Many setup.py builds shell out to pkg-config, and its absence reads
        // as a missing library rather than a missing tool.
        $this->assertContains('pkg-config', $packages);
    }

    /** The exact failure this fixes. */
    public function test_psycopg2_binary_gets_the_postgres_headers(): void
    {
        $this->assertContains('libpq-dev', SystemPackages::for(["Django\npsycopg2-binary==2.9.9\n"]));
    }

    public function test_psycopg2_from_source_gets_them_too(): void
    {
        $this->assertContains('libpq-dev', SystemPackages::for(["psycopg2==2.9.9\n"]));
    }

    public function test_a_mysql_project_gets_the_mysql_headers(): void
    {
        $packages = SystemPackages::for(["Django\nmysqlclient\n"]);

        $this->assertContains('default-libmysqlclient-dev', $packages);
    }

    public function test_pillow_gets_its_image_libraries(): void
    {
        $packages = SystemPackages::for(["Pillow==11.0.0\n"]);

        $this->assertContains('libjpeg-dev', $packages);
        $this->assertContains('zlib1g-dev', $packages);
    }

    /**
     * pycairo publishes no wheel, and its meson build stops at `Dependency
     * "cairo" not found (tried pkg-config)`: pkg-config is there, the cairo
     * development package is not.
     */
    public function test_pycairo_gets_the_cairo_development_package(): void
    {
        $packages = SystemPackages::for(["wxPython\npycairo>=1.16\n"]);

        $this->assertContains('libcairo2-dev', $packages);
        $this->assertContains('pkg-config', $packages);
    }

    /**
     * A Jupyter package's sdist builds its frontend while pip prepares its
     * metadata: hatch-jupyter-builder's jlpm looks for `node` and stops with
     * "Please install Node.js and npm" in an image that has neither.
     */
    public function test_a_jupyter_sdist_build_gets_node(): void
    {
        $packages = SystemPackages::for([
            "[build-system]\nrequires = [\"hatch-jupyter-builder>=0.5\"]\n",
        ]);

        $this->assertContains('nodejs', $packages);
        $this->assertContains('npm', $packages);
    }

    /**
     * `dimensionalOS/dimos`: PyAudio publishes source distributions, so pip
     * compiles its PortAudio extension and gcc stops at `fatal error: portaudio.h: No such
     * file or directory` — the image carries neither the header nor the library it wraps.
     */
    public function test_pyaudio_gets_the_portaudio_development_package(): void
    {
        $packages = SystemPackages::for(["dimos\nunitree-webrtc-connect\npyaudio==0.2.14\n"]);

        $this->assertContains('portaudio19-dev', $packages);
        $this->assertContains('build-essential', $packages);
    }

    /**
     * `dimensionalOS/dimos` never names pyaudio: its `unitree` extra pulls it in through
     * `unitree-webrtc-connect`, which is the name the manifest and so this catalogue see.
     */
    public function test_the_package_that_pulls_pyaudio_in_gets_it_too(): void
    {
        $packages = SystemPackages::for([
            "[project.optional-dependencies]\nunitree = [\n  \"unitree-webrtc-connect>=2.1.2\",\n]\n",
        ]);

        $this->assertContains('portaudio19-dev', $packages);
        // The project's own type stub is not the library and must not match.
        $this->assertNotContains('portaudio19-dev', SystemPackages::for(["types-pyaudio\n"]));
    }

    /**
     * PortAudio is for projects that build PyAudio from source, not for every Python app.
     */
    public function test_portaudio_is_not_added_to_a_project_that_does_not_ask_for_it(): void
    {
        $this->assertNotContains('portaudio19-dev', SystemPackages::for(["flask\n"]));
    }

    /** The base every project shares, whatever it declares. */
    public function test_a_project_naming_no_known_library_gets_no_extra_headers(): void
    {
        $this->assertNotContains('libcairo2-dev', SystemPackages::for(["flask\n"]));
        $this->assertNotContains('nodejs', SystemPackages::for(["flask\n"]));
        $this->assertNotContains('libavformat-dev', SystemPackages::for(["flask\n"]));
        $this->assertNotContains('portaudio19-dev', SystemPackages::for(["flask\n"]));
    }

    /**
     * `av` 14.x is published as source only, so pip compiles PyAV's FFmpeg bindings and
     * pkg-config answers `Package libavformat was not found` for all seven modules on an
     * image that carries none of them.
     */
    public function test_pyav_gets_the_ffmpeg_development_packages(): void
    {
        $packages = SystemPackages::for(["fastapi\nuvicorn\nav>=14,<15\n"]);

        foreach (
            [
                'libavformat-dev',
                'libavcodec-dev',
                'libavdevice-dev',
                'libavutil-dev',
                'libavfilter-dev',
                'libswscale-dev',
                'libswresample-dev',
            ] as $library
        ) {
            $this->assertContains($library, $packages);
        }
        $this->assertContains('pkg-config', $packages);
    }

    /**
     * `av` is two letters, so it has to stay bounded: it must not fire inside a name that
     * merely contains it, or every manifest mentioning such a package carries 7 extra
     * apt packages.
     */
    public function test_pyav_matching_stays_bounded(): void
    {
        $this->assertNotContains('libavformat-dev', SystemPackages::for(["pyav\n"]));
        $this->assertNotContains('libavformat-dev', SystemPackages::for(["numpy\nscavenger\n"]));
    }

    /**
     * Postgres is the guess when nothing is recognised — Django's default, and
     * an unused -dev package costs host build time once rather than a failed
     * deploy in an account.
     */
    public function test_an_unrecognised_project_still_gets_a_database_client(): void
    {
        $this->assertContains('libpq-dev', SystemPackages::for(["flask\ngunicorn\n"]));
    }

    /**
     * Distribution names are substrings of each other constantly, so matching
     * is bounded. `psycopg` must not fire inside `psycopg2-binary` and add a
     * package the more specific entry already covers, and a comment naming an
     * unrelated project must not add anything at all.
     */
    public function test_matching_is_bounded_to_whole_distribution_names(): void
    {
        $packages = SystemPackages::for(["# see https://example.com/not-pillow-really\nflask\n"]);

        $this->assertNotContains('libjpeg-dev', $packages);
    }

    public function test_the_set_is_deterministic_regardless_of_manifest_order(): void
    {
        $a = SystemPackages::for(["psycopg2-binary\nPillow\n"]);
        $b = SystemPackages::for(["Pillow\npsycopg2-binary\n"]);

        $this->assertSame(
            PythonBaseImage::normalizePackages($a),
            PythonBaseImage::normalizePackages($b)
        );
    }

    /**
     * PowerDNS-Admin's ordinary requirements.txt matches many entries; it still gets a base image, since the stock
     * `python:3.12-slim` has neither pkg-config nor a compiler.
     */
    public function test_a_manifest_that_matches_many_entries_still_gets_an_image(): void
    {
        $packages = SystemPackages::for([
            "Authlib==1.9.1\nbcrypt==4.3.0\ncffi==2.1.0\ncryptography==50.0.2\nFlask==3.1.3\n"
                . "lxml==6.1.1\nmysqlclient==2.3.0\nPyYAML==6.0.3\npython-ldap==3.4.7\npsycopg==3.3.9\n",
        ]);

        $this->assertCount(13, $packages);
        $this->assertNotNull(PythonBaseImage::tag('python:3.12-slim', $packages));
    }

    /**
     * dimos installs `pyaudio` through `unitree-webrtc-connect`, so its pyproject.toml names neither and only the
     * lockfile says `pyaudio`, whose build needs `portaudio.h`.
     */
    public function test_a_native_dependency_only_the_lockfile_names_gets_its_headers(): void
    {
        $packages = SystemPackages::for(
            ["[project]\nname = \"dimos\"\ndependencies = [\"torch\"]\n\n[tool.uv]\ndev-dependencies = [\"dimos\[tests\]\"]\n"],
            ["[[package]]\nname = \"pyaudio\"\nversion = \"0.2.14\"\nsource = { registry = \"https://pypi.org/simple\" }\n"]
        );

        $this->assertContains('portaudio19-dev', $packages);
    }

    /**
     * The lockfile is read for the names on the transitive list and nothing else: a resolved
     * dependency tree names half of {@see PACKAGE_LIBRARIES}, and installing all of it is how a base
     * image goes over {@see PythonBaseImage::MAX_PACKAGES} and the project loses it entirely.
     */
    public function test_a_lockfile_does_not_pull_in_every_manifest_library(): void
    {
        $packages = SystemPackages::for(
            ["[project]\nname = \"app\"\n"],
            ["[[package]]\nname = \"cryptography\"\n\n[[package]]\nname = \"lxml\"\n\n[[package]]\nname = \"pycurl\"\n"]
        );

        $this->assertNotContains('libssl-dev', $packages);
        $this->assertNotContains('libxml2-dev', $packages);
        $this->assertNotContains('libcurl4-openssl-dev', $packages);
    }

    // The image built from them

    public function test_the_tag_is_derived_from_the_official_python_tag(): void
    {
        $tag = PythonBaseImage::tag('python:3.12-slim', ['build-essential', 'libpq-dev']);

        $this->assertNotNull($tag);
        $this->assertStringStartsWith(PythonBaseImage::repository() . ':3.12-slim-pa', $tag);
    }

    public function test_a_changed_package_set_changes_the_tag(): void
    {
        $this->assertNotSame(
            PythonBaseImage::tag('python:3.12-slim', ['build-essential']),
            PythonBaseImage::tag('python:3.12-slim', ['build-essential', 'libpq-dev'])
        );
    }

    public function test_no_tag_for_images_we_do_not_build(): void
    {
        $this->assertNull(PythonBaseImage::tag('ghcr.io/acme/python:3.12', ['build-essential']));
        $this->assertNull(PythonBaseImage::tag('python:3.12-slim', []));
        // A long tail of unusual libraries is not worth another image on the
        // host, and the stock image still builds whatever ships a wheel.
        $this->assertNull(PythonBaseImage::tag('python:3.12-slim', array_map(
            static fn (int $i): string => "lib{$i}-dev",
            range(1, PythonBaseImage::MAX_PACKAGES + 1)
        )));
    }

    /**
     * Nothing publishes `panelalpha/python`, so a tag we fail to recognise as
     * ours goes to a registry that 404s and then to a pull inside the
     * account's nested NAT.
     */
    public function test_the_built_tag_is_recognised_as_ours(): void
    {
        $tag = (string) PythonBaseImage::tag('python:3.12-slim', ['build-essential', 'libpq-dev']);

        $this->assertTrue(BuiltImage::isOurs($tag));
        $this->assertSame('python', BuiltImage::runtimeFor($tag));
        $this->assertSame('python:3.12-slim', BuiltImage::sourceImage($tag));
        $this->assertSame('python:3.12-slim', PythonBaseImage::sourceImage($tag));
    }

    public function test_a_ruby_tag_is_not_a_python_one(): void
    {
        $this->assertNull(PythonBaseImage::sourceImage('panelalpha/ruby:3.3-slim-bookworm-pa0c53db49'));
    }

    public function test_the_dockerfile_installs_what_was_asked_for(): void
    {
        $dockerfile = PythonBaseImage::dockerfile('python:3.12-slim', ['libpq-dev', 'build-essential']);

        $this->assertStringContainsString('FROM python:3.12-slim', $dockerfile);
        $this->assertStringContainsString('build-essential libpq-dev', $dockerfile);
    }
}
