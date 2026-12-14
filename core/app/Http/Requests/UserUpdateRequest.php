<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\LowercasesInput;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\WorkloadChange;
use App\Models\User;
use App\Rules\AccountCpuLimit;
use App\Rules\AccountMemoryLimit;
use App\Rules\DiskSpaceAboveZero;
use App\Rules\DomainName;
use App\Rules\FreeMainDomain;
use App\Rules\InodesAboveZero;
use App\Rules\LsphpWorkerCount;
use App\Rules\PhpFpmPoolSizes;
use App\Rules\RedisConfigValues;
use App\Rules\RuntimeSettingsLines;
use App\Rules\UnlimitedOrAtLeastZero;
use App\System\Projects;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Reports problems so a refused memory_limit carries its code, as on create.
 */
class UserUpdateRequest extends FormRequest
{
    use LowercasesInput;
    use RefusesUnknownFields;
    use ReportsProblems;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
        $this->lowercaseInput('domain');
    }

    /**
     * The domain takes UserStoreRequest's hostname grammar: it becomes a vhost filename,
     * a certificate path and a directory under the account.
     * -1 means unlimited for every limit but memory_limit, which every project runs with:
     * it can be changed, never removed.
     */
    public function rules(): array
    {
        return [
            'domain' => [
                'string',
                'regex:'.DomainName::REGEX,
                new FreeMainDomain((string) $this->route('username')),
            ],
            'email' => 'nullable|email',
            'disk_space_limit' => ['nullable', 'integer', new UnlimitedOrAtLeastZero, new DiskSpaceAboveZero, 'max:'.ResourceLimit::MAX_DISK_SPACE_MB],
            'memory_limit' => ['sometimes', 'integer', new AccountMemoryLimit(container: $this->updatesContainerProject())],
            'cpu_limit' => ['nullable', 'numeric', new UnlimitedOrAtLeastZero, new AccountCpuLimit],
            'device_read_bps' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'device_write_bps' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'bandwidth_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'mysql_databases_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'pgsql_databases_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'ftp_accounts_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'sftp_accounts_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'addon_domains_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'subdomains_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero],
            'inodes_limit' => ['integer', 'nullable', new UnlimitedOrAtLeastZero, new InodesAboveZero, 'max:'.ResourceLimit::MAX_INODES],
            'php_fpm_pool_settings' => ['nullable', 'string', RuntimeSettingsLines::fpmPool(), new PhpFpmPoolSizes],
            'lsphp_settings' => ['nullable', 'string', RuntimeSettingsLines::lsphp(), new LsphpWorkerCount],
            'redis_config' => ['nullable', 'string', new RedisConfigValues],
            WorkloadChange::FIELD => ['sometimes', 'string', 'in:'.implode(',', Workload::VALUES), $this->workloadFits()],
        ];
    }

    /** A worker runs in a container project, keeps no domain, and is not renamed onto one in the same request. */
    private function workloadFits(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $user = User::findByUsername((string) $this->route('username'));
            if ($user === null || ! is_string($value)) {
                return;
            }
            if ($value === Workload::WORKER && $this->has('domain')) {
                $fail('A worker has no domain: send workload or domain, not both.');

                return;
            }
            try {
                WorkloadChange::assertFits($user, $value);
            } catch (ProblemException $e) {
                $fail($e->getMessage());
            }
        };
    }

    /** A container project's account runs its own Docker daemon, so its memory floor is higher. */
    private function updatesContainerProject(): bool
    {
        $username = (string) $this->route('username');
        $user = $username === '' ? null : User::findByUsername($username);

        return $user !== null && Projects::isDind($user);
    }
}
