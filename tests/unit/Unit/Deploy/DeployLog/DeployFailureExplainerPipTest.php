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
}
