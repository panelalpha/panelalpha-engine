<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;

class DeployFailureExplainerPipTest extends TestCase
{
    private const BACKEND_UNAVAILABLE = <<<'OUT'
ERROR: Exception:
Traceback (most recent call last):
  File "/app/.venv/lib/python3.12/site-packages/pip/_internal/cli/base_command.py", line 106, in _run_wrapper
    status = _inner_run()
  File "/app/.venv/lib/python3.12/site-packages/pip/_internal/distributions/sdist.py", line 126, in _install_build_reqs
    build_reqs = self._get_build_requires_wheel()
  File "/app/.venv/lib/python3.12/site-packages/pip/_internal/distributions/sdist.py", line 103, in _get_build_requires_wheel
    return backend.get_requires_for_build_wheel()
  File "/app/.venv/lib/python3.12/site-packages/pip/_vendor/pyproject_hooks/_impl.py", line 402, in _call_hook
    raise BackendUnavailable(
pip._vendor.pyproject_hooks._impl.BackendUnavailable: Cannot import 'setuptools.build_meta'
OUT;

    private const RESOLUTION_TOO_DEEP = <<<'OUT'
INFO: pip is still looking at multiple versions of transformers to determine which version is compatible with other requirements. This could take a while.
ERROR: Exception:
Traceback (most recent call last):
  File "/app/.venv/lib/python3.12/site-packages/pip/_internal/resolution/resolvelib/resolver.py", line 95, in resolve
    result = self._result = resolver.resolve(
pip._vendor.resolvelib.resolvers.ResolutionTooDeep: 200000
OUT;

    /** hotosm/osm-export-tool: Shapely 1.8.5 has no cp312 wheel and its build pins setuptools<64. */
    private const IMP_IMPORTER = <<<'OUT'
Collecting shapely~=1.6 (from osm-export-tool-python==2.0.17->-r requirements.txt (line 35))
Downloading Shapely-1.8.5.post1.tar.gz (200 kB)
Installing build dependencies: started
Installing build dependencies: finished with status 'done'
Getting requirements to build wheel: started
Getting requirements to build wheel: finished with status 'error'
error: subprocess-exited-with-error
× Getting requirements to build wheel did not run successfully.
│ exit code: 1
╰─> [33 lines of output]
Traceback (most recent call last):
File "/app/.venv/lib/python3.12/site-packages/pip/_vendor/pyproject_hooks/_in_process/_in_process.py", line 70, in _build_backend
obj = import_module(mod_path)
File "/tmp/pip-build-env-pt3tchjn/overlay/lib/python3.12/site-packages/setuptools/version.py", line 1, in <module>
import pkg_resources
File "/tmp/pip-build-env-pt3tchjn/overlay/lib/python3.12/site-packages/pkg_resources/__init__.py", line 2191, in <module>
register_finder(pkgutil.ImpImporter, find_on_path)
^^^^^^^^^^^^^^^^^^^
AttributeError: module 'pkgutil' has no attribute 'ImpImporter'. Did you mean: 'zipimporter'?
[end of output]
note: This error originates from a subprocess, and is likely not a problem with pip.
OUT;

    /** VanGong1999/rss-aigc: django-allauth 0.44.0 ships no [build-system] and its setup.py imports a removed helper. */
    private const SETUPTOOLS_API_REMOVED = <<<'OUT'
Collecting coreschema==0.0.4 (from -r requirements.txt (line 75))
Downloading coreschema-0.0.4.tar.gz (10 kB)
Preparing metadata (pyproject.toml): finished with status 'done'
Collecting django-allauth==0.44.0 (from -r requirements.txt (line 94))
Downloading django-allauth-0.44.0.tar.gz (572 kB)
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ 572.5/572.5 kB 14.8 MB/s eta 0:00:00
Installing build dependencies: started
Installing build dependencies: finished with status 'done'
Getting requirements to build wheel: started
Getting requirements to build wheel: finished with status 'error'
error: subprocess-exited-with-error
× Getting requirements to build wheel did not run successfully.
│ exit code: 1
╰─> [21 lines of output]
Traceback (most recent call last):
File "/tmp/pip-build-env-s_7mt_2a/overlay/lib/python3.12/site-packages/setuptools/build_meta.py", line 317, in run_setup
exec(code, locals())  # noqa: S102 # exec is intentional here
File "<string>", line 9, in <module>
ImportError: cannot import name 'convert_path' from 'setuptools' (/tmp/pip-build-env-s_7mt_2a/overlay/lib/python3.12/site-packages/setuptools/__init__.py)
[end of output]
note: This error originates from a subprocess, and is likely not a problem with pip.
OUT;

    /** uselotus/lotus: backend/pyproject.toml names `readme = "README.md"`, which backend/ does not have. */
    private const POETRY_README_MISSING = <<<'OUT'
Processing /app/backend
Installing build dependencies: started
Installing build dependencies: finished with status 'done'
Getting requirements to build wheel: started
Getting requirements to build wheel: finished with status 'done'
Preparing metadata (pyproject.toml): started
Preparing metadata (pyproject.toml): finished with status 'error'
error: subprocess-exited-with-error
× Preparing metadata (pyproject.toml) did not run successfully.
│ exit code: 1
╰─> [34 lines of output]
Traceback (most recent call last):
File "/tmp/pip-build-env-s7fuzd1z/overlay/lib/python3.12/site-packages/poetry/core/masonry/metadata.py", line 69, in from_package
descriptions.append(readme.read_text(encoding="utf-8"))
FileNotFoundError: [Errno 2] No such file or directory: '/app/backend/README.md'
The above exception was the direct cause of the following exception:
Traceback (most recent call last):
File "/tmp/pip-build-env-s7fuzd1z/overlay/lib/python3.12/site-packages/poetry/core/masonry/metadata.py", line 71, in from_package
raise FileNotFoundError(
FileNotFoundError: Readme path `/app/backend/README.md` does not exist.
[end of output]
note: This error originates from a subprocess, and is likely not a problem with pip.
error: metadata-generation-failed
OUT;

    public function test_a_build_backend_pip_cannot_import_names_the_backend_and_the_old_pin(): void
    {
        $match = DeployFailureExplainer::match(self::BACKEND_UNAVAILABLE);

        $this->assertSame('python-build-backend-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('(`setuptools.build_meta`)', $match['message']);
        $this->assertStringContainsString('`.python-version`', $match['message']);
    }

    public function test_a_resolver_that_gave_up_asks_for_pins_that_agree(): void
    {
        $match = DeployFailureExplainer::match(self::RESOLUTION_TOO_DEEP);

        $this->assertSame('python-dependency-resolution-exhausted', $match['rule'] ?? null);
        $this->assertStringStartsWith('pip gave up resolving the project\'s Python dependencies', $match['message']);
    }

    public function test_the_failure_region_names_the_same_cause(): void
    {
        $this->assertSame(
            'python-build-backend-unavailable',
            DeployFailureExplainer::match(FailureOutput::select(self::BACKEND_UNAVAILABLE))['rule'] ?? null
        );
    }

    public function test_a_buildkit_install_step_is_named_by_the_cause_not_its_error_line(): void
    {
        $output = "#12 23.41 ERROR: Exception:\n"
            ."#12 23.41 pip._vendor.pyproject_hooks._impl.BackendUnavailable: Cannot import 'setuptools.build_meta'\n"
            .'#12 ERROR: process "/bin/sh -c python -m venv .venv && .venv/bin/pip install -r requirements.txt" '
            ."did not complete successfully: exit code: 2\n";

        $this->assertSame('python-build-backend-unavailable', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_a_setuptools_too_old_for_python_3_12_names_the_package_it_was_building(): void
    {
        $match = DeployFailureExplainer::match(self::IMP_IMPORTER);

        $this->assertSame('python-build-backend-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('pip had to build `Shapely` 1.8.5.post1 from source', $match['message']);
        $this->assertStringContainsString('`pkgutil.ImpImporter`', $match['message']);
        $this->assertStringContainsString('`.python-version`', $match['message']);
        $this->assertSame(
            'python-build-backend-unavailable',
            self::reportedRule(self::IMP_IMPORTER)
        );
    }

    public function test_a_backend_unavailable_line_without_a_download_still_reads(): void
    {
        $this->assertStringContainsString(
            'pip had to build one from source and could not import the build backend (`setuptools.build_meta`)',
            DeployFailureExplainer::match(self::BACKEND_UNAVAILABLE)['message'] ?? ''
        );
    }

    public function test_an_sdist_importing_a_helper_setuptools_dropped_names_the_package_and_the_helper(): void
    {
        $match = DeployFailureExplainer::match(self::SETUPTOOLS_API_REMOVED);

        $this->assertSame('python-sdist-setuptools-api-removed', $match['rule'] ?? null);
        $this->assertStringContainsString('pip had to build `django-allauth` 0.44.0 from source', $match['message']);
        $this->assertStringContainsString('imports `convert_path` from `setuptools`', $match['message']);
        $this->assertSame(
            'python-sdist-setuptools-api-removed',
            self::reportedRule(self::SETUPTOOLS_API_REMOVED)
        );
    }

    public function test_a_poetry_readme_the_repository_lacks_names_it_relative_to_the_repository(): void
    {
        $match = DeployFailureExplainer::match(self::POETRY_README_MISSING);

        $this->assertSame('python-poetry-readme-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('names a readme (`backend/README.md`)', $match['message']);
        $this->assertStringContainsString('`package-mode = false`', $match['message']);
        $this->assertSame(
            'python-poetry-readme-missing',
            self::reportedRule(self::POETRY_README_MISSING)
        );
    }

    /** The rule telemetry records, as DeployReport::failure() asks: the selected region first, then the whole output. */
    private static function reportedRule(string $output): ?string
    {
        $region = FailureOutput::select($output);
        $match = DeployFailureExplainer::match($region !== '' ? $region : $output, $output) ?? DeployFailureExplainer::match($output);

        return $match['rule'] ?? null;
    }
}
