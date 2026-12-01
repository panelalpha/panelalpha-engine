<?php

namespace App\Http\Requests;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\NormalizesBackupContainerCredentials;
use App\Lib\Backup\ContainerRemoval;
use App\Models\BackupContainer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class BackupContainerUpdateRequest extends FormRequest
{
    use NormalizesBackupContainerCredentials;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        BackupContainer::findOrFail((int) $this->route('id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('backup_containers', 'name')->ignore($this->route('id'))],
            'driver' => ['sometimes', Rule::in(['local', 's3', 'ftp', 'ftps', 'sftp'])],
            'location' => ['sometimes', 'string', 'max:1024'],
            'credentials' => ['nullable', 'array'],
            'default' => ['sometimes', 'boolean'],
            'read_only' => ['sometimes', 'boolean'],
        ];
    }

    /** Whether the store is read-only after this request: what was sent, else what it is. */
    public function readOnly(BackupContainer $container): bool
    {
        return $this->has('read_only') ? $this->boolean('read_only') : (bool) $container->read_only;
    }

    /** Any truthy `default` the boolean rule accepts (true, 1, "1", "true") makes the store the default one. */
    public function makesDefault(): bool
    {
        return $this->boolean('default');
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $container = BackupContainer::find((int) $this->route('id'));
            $driver = $this->input('driver');
            $resolvedDriver = is_string($driver) ? $driver : $container?->driver;

            if ($this->has('default') && ! $this->boolean('default') && $container?->is_default) {
                $validator->errors()->add(
                    'default',
                    'Make another store the default first; the host must keep one.',
                );
            }

            if ($resolvedDriver === 'local') {
                $this->checkEffectiveLocalLocation($validator, $container);
            }

            $this->refuseRelocatingBackups($container);
            $this->refuseReadOnlyDefault($container);

            if (! is_string($driver) || $driver === 'local' || $this->has('credentials')) {
                return;
            }

            if ($container !== null && $container->credentials === null) {
                $validator->errors()->add(
                    'credentials',
                    'Credentials are required for non-local backup storage.',
                );
            }
        });
    }

    /** @throws ProblemException 409 when a store holding backups would move away from them */
    private function refuseRelocatingBackups(?BackupContainer $container): void
    {
        $refusal = $container === null ? null : ContainerRemoval::relocationRefusal($container, [
            'driver' => $this->input('driver'),
            'location' => $this->input('location'),
        ]);
        if ($refusal !== null) {
            throw ProblemException::conflict('location', ContainerRemoval::HAS_BACKUPS, $refusal);
        }
    }

    /** A read-only store is never the default one, and the default one is never made read-only: both answer 409. */
    private function refuseReadOnlyDefault(?BackupContainer $container): void
    {
        if ($container === null || ! $this->readOnly($container)) {
            return;
        }
        if ($this->makesDefault()) {
            throw BackupContainerReadOnlyException::of($container, 'it cannot be the default container');
        }
        if ($container->is_default) {
            throw ProblemException::conflict('read_only', ContainerRemoval::IS_DEFAULT,
                "Backup container '{$container->name}' is the default one, which the host backs up into. Make another store the default first.");
        }
    }

    /** The location a local store ends up with, the one sent or the one it keeps, must pass the local rules. */
    private function checkEffectiveLocalLocation(Validator $validator, ?BackupContainer $container): void
    {
        $sent = $this->input('location');
        $location = is_string($sent) && $sent !== ''
            ? $sent
            : (is_string($container?->location) ? $container->location : '');

        try {
            $this->assertLocalLocationIsSafe($location);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }
    }
}
