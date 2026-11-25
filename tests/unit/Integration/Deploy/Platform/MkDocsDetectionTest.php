<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\DetectProjectStrategy;
use PHPUnit\Framework\TestCase;

/**
 * An mkdocs.yml is the site of a repository with nothing else to serve: httpx and pydantic got the Python recipe's
 * "did not start" placeholder, mkdocs itself its CLI as the server, and pi-hole/docs `npm start`, which ran
 * `mkdocs serve` in Node's image. A Python web app, or another language's program, keeps its own recipe.
 */
class MkDocsDetectionTest extends TestCase
{
    private const VENV_PIP = '/tmp/mkdocs/bin/pip install';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mkdocs-detect-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_python_library_with_nothing_to_start_is_built_as_its_mkdocs_site(): void
    {
        $this->library('httpx');
        $this->write('requirements.txt', "-e .[brotli]\nmkdocs==1.6.1\nmkdocs-material==9.6.18\npytest\n");

        $decision = $this->detect();

        $this->assertSame(
            ['mkdocs', 'nginx', 'site', 'python:3.12-bookworm', ''],
            [$decision['strategy'], $decision['runtime'], $decision['output_directory'], $decision['image'], $decision['start_command']]
        );
        $this->assertSame('python -m venv /tmp/mkdocs && '.self::VENV_PIP.' -r requirements.txt', $decision['install_command']);
        $this->assertSame('/tmp/mkdocs/bin/mkdocs build', $decision['build_command']);
    }

    public function test_a_package_whose_only_start_is_its_command_line_is_built_as_its_site(): void
    {
        $this->write('mkdocs.yml', "site_name: MkDocs\n");
        $this->write('pyproject.toml', "[build-system]\nrequires = ['hatchling']\nbuild-backend = 'hatchling.build'\n\n[project]\nname = 'mkdocs'\n\n[project.scripts]\nmkdocs = 'mkdocs.__main__:cli'\n");
        $this->write('mkdocs/__init__.py', '');

        $this->assertSame('mkdocs', $this->detect()['strategy']);
    }

    public function test_a_python_web_app_with_an_mkdocs_yml_stays_the_app(): void
    {
        $this->write('mkdocs.yml', "site_name: Shop\n");
        $this->write('requirements.txt', "flask\ngunicorn\nmkdocs-material\n");
        $this->write('app.py', "from flask import Flask\napp = Flask(__name__)\n");

        $decision = $this->detect();

        $this->assertSame('python', $decision['strategy']);
        $this->assertStringContainsString('gunicorn', $decision['start_command']);
    }

    public function test_a_python_program_run_as_a_script_with_an_mkdocs_yml_stays_the_program(): void
    {
        $this->write('mkdocs.yml', "site_name: Bot\n");
        $this->write('requirements.txt', "requests\n");
        $this->write('run.py', "if __name__ == '__main__':\n    print('serving')\n");

        $this->assertSame('python', $this->detect()['strategy']);
    }

    public function test_a_django_app_with_an_mkdocs_yml_stays_django(): void
    {
        $this->write('mkdocs.yml', "site_name: NetBox\n");
        $this->write('requirements.txt', "Django>=5.0\n");
        $this->write('netbox/manage.py', "import django\n");
        $this->write('netbox/netbox/settings.py', "INSTALLED_APPS = []\n");

        $this->assertSame('django', $this->detect()['strategy']);
    }

    public function test_a_go_program_documented_with_mkdocs_stays_go(): void
    {
        $this->write('mkdocs.yml', "site_name: Trivy\n");
        $this->write('go.mod', "module example.com/trivy\n\ngo 1.22\n");
        $this->write('main.go', "package main\n\nfunc main() {}\n");

        $this->assertSame('go', $this->detect()['strategy']);
    }

    public function test_a_node_server_beside_an_mkdocs_yml_stays_node(): void
    {
        $this->write('mkdocs.yml', "site_name: Api\n");
        $this->write('requirements.txt', "mkdocs-material\n");
        $this->write('package.json', '{"name":"api","scripts":{"start":"node server.js"}}');
        $this->write('server.js', "require('http').createServer().listen(3000);\n");

        $this->assertSame('node', $this->detect()['strategy']);
    }

    /** pi-hole/docs: `npm start` is `npm run serve`, which is `mkdocs serve`; its package.json is lint tooling. */
    public function test_a_package_json_that_only_starts_mkdocs_is_the_sites_tooling(): void
    {
        $this->write('mkdocs.yml', "site_name: Pi-hole\n");
        $this->write('requirements.txt', "mkdocs==1.6.1\nmkdocs-material==9.8.1\n");
        $this->write('package.json', '{"name":"docs","private":true,"scripts":{"serve":"mkdocs serve","start":"npm run serve","test":"markdownlint-cli2"}}');

        $decision = $this->detect();

        $this->assertSame(['mkdocs', 'python -m venv /tmp/mkdocs && '.self::VENV_PIP.' -r requirements.txt'], [$decision['strategy'], $decision['install_command']]);
    }

    public function test_a_docs_only_repository_without_requirements_installs_what_its_config_names(): void
    {
        $this->write('mkdocs.yml', "site_name: PiKVM\ntheme:\n  name: material\nplugins:\n  - search\n  - redirects\n");
        $this->write('docs/index.md', "# PiKVM\n");

        $decision = $this->detect();

        $this->assertSame('mkdocs', $decision['strategy']);
        $this->assertSame(
            'python -m venv /tmp/mkdocs && '.self::VENV_PIP.' mkdocs && /tmp/mkdocs/bin/mkdocs get-deps | xargs -r '.self::VENV_PIP,
            $decision['install_command']
        );
    }

    public function test_docs_requirement_files_win_over_the_rest_and_mkdocstrings_installs_the_project(): void
    {
        $this->library('mkdocs', "plugins:\n  - search\n  - mkdocstrings:\n      handlers:\n        python: {}\n");
        $this->write('requirements/requirements-docs.txt', "mkdocs-material\nmkdocstrings-python\n");
        $this->write('requirements/requirements-style.txt', "black\n");
        $this->write('requirements.txt', "click\n");

        $this->assertSame(
            'python -m venv /tmp/mkdocs && '.self::VENV_PIP.' -r requirements/requirements-docs.txt && '.self::VENV_PIP.' .',
            $this->detect()['install_command']
        );
    }

    public function test_a_theme_package_is_installed_for_the_site_it_themes(): void
    {
        $this->library('mkdocs-material');
        $this->write('requirements.txt', "mkdocs>=1.6\n");
        file_put_contents($this->dir.'/pyproject.toml', "\n[project.entry-points.\"mkdocs.themes\"]\nmaterial = 'material.templates'\n", FILE_APPEND);

        $this->assertStringEndsWith(' && '.self::VENV_PIP.' .', $this->detect()['install_command']);
    }

    public function test_a_docs_dependency_group_is_synced_from_uv_lock(): void
    {
        $this->library('pydantic', "plugins:\n  - mkdocstrings\n", "\n[dependency-groups]\ndev = ['pytest']\ndocs = ['mkdocs', 'mkdocs-material', 'mkdocstrings-python']\n");
        $this->write('uv.lock', "version = 1\n");

        $this->assertSame(
            'python -m venv /tmp/mkdocs && '.self::VENV_PIP.' uv && UV_PYTHON_DOWNLOADS=never UV_PYTHON="$(command -v python)" '
                .'UV_PROJECT_ENVIRONMENT=/tmp/mkdocs /tmp/mkdocs/bin/uv sync --frozen --no-default-groups --group docs',
            $this->detect()['install_command']
        );
    }

    public function test_a_docs_dependency_group_without_a_lock_is_installed_by_pip(): void
    {
        $this->library('rest-framework', '', "\n[dependency-groups]\ndocs = ['mkdocs==1.6.1']\n");

        $this->assertSame(
            'python -m venv /tmp/mkdocs && '.self::VENV_PIP." 'pip>=25.1' && ".self::VENV_PIP.' --group docs',
            $this->detect()['install_command']
        );
    }

    public function test_a_docs_extra_installs_the_project_with_it(): void
    {
        $this->library('lib', "plugins:\n  - mkdocstrings\n", "\n[project.optional-dependencies]\ndocs = ['mkdocs-material']\n");

        $this->assertSame('python -m venv /tmp/mkdocs && '.self::VENV_PIP." '.[docs]'", $this->detect()['install_command']);
    }

    /** encode/starlette: its docs group builds with Zensical, which reads mkdocs.yml and needs no MkDocs. */
    public function test_a_site_whose_docs_dependencies_name_zensical_is_built_by_it(): void
    {
        $this->library('starlette', '', "\n[dependency-groups]\ndocs = ['mkdocstrings>=1.0.2', 'mkdocstrings-python>=2.0.1', 'zensical>=0.0.19']\n");
        $this->write('uv.lock', "version = 1\n");

        $this->assertSame('/tmp/mkdocs/bin/zensical build --clean', $this->detect()['build_command']);
    }

    public function test_the_site_is_served_from_the_folder_its_config_builds_into(): void
    {
        $this->write('mkdocs.yml', "site_name: OwnTracks\nsite_dir: '_site'   # published\n");
        $this->write('requirements.txt', "mkdocs==1.5.3\n");

        $this->assertSame('_site', $this->detect()['output_directory']);
    }

    private function library(string $name, string $config = '', string $pyproject = ''): void
    {
        $this->write('mkdocs.yml', "site_name: {$name}\n".$config);
        $this->write('pyproject.toml', "[build-system]\nrequires = ['hatchling']\nbuild-backend = 'hatchling.build'\n\n[project]\nname = '{$name}'\n".$pyproject);
        $this->write(str_replace('-', '_', $name).'/__init__.py', '');
    }

    /** @return array<string, mixed> */
    private function detect(): array
    {
        return DetectProjectStrategy::detect($this->dir);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
