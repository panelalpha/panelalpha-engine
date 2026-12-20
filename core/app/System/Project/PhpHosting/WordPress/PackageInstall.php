<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Models\User;

/**
 * A plugin or theme installed from a ZIP that is not on wordpress.org. With force it replaces the installed copy in
 * place, so WordPress keeps it active; the answer says what was there before and what is there now.
 */
final class PackageInstall
{
    public function __construct(
        private User $user,
        private WpCli $cli,
        private ?PackageHandover $handover = null,
    ) {
        $this->handover ??= new PackageHandover($user, $cli->runsInContainer());
    }

    /**
     * The upload is discarded only once installed: a file refused as no package, even wp-config.php, stays where it was.
     *
     * @param  ExtensionPackage::PLUGIN|ExtensionPackage::THEME  $kind
     * @return array<string, string|null>
     */
    public function install(string $kind, PackageSource $source, bool $force): array
    {
        $local = $source->copyToTemp($this->user);
        try {
            $installed = $this->installZip($kind, $local, $source->field, $force);
        } finally {
            @unlink($local);
        }
        $source->discard($this->user);

        return $installed;
    }

    /**
     * $zip, a file of core's, installed; a ZIP that is no such package is a 422 on $field.
     *
     * @param  ExtensionPackage::PLUGIN|ExtensionPackage::THEME  $kind
     * @return array<string, string|null> the slug under $kind, then what {@see installRead()} answers
     */
    public function installZip(string $kind, string $zip, string $field, bool $force): array
    {
        $package = ExtensionPackage::read($zip, $kind, $field);

        return [$kind => $package->slug] + $this->installRead($kind, $package->slug, $zip, $force);
    }

    /** @return array{action: 'installed'|'updated', version_before: ?string, version_after: ?string, status_before: ?string, status_after: ?string, message: string} */
    private function installRead(string $kind, string $slug, string $zip, bool $force): array
    {
        $before = $this->state($kind, $slug);
        $message = $this->installStaged($kind, $zip, $force);
        $after = $this->state($kind, $slug);

        return [
            'action' => $before === null ? 'installed' : 'updated',
            'version_before' => $before['version'] ?? null,
            'version_after' => $after['version'] ?? null,
            'status_before' => $before['status'] ?? null,
            'status_after' => $after['status'] ?? null,
            'message' => $message,
        ];
    }

    private function installStaged(string $kind, string $zip, bool $force): string
    {
        try {
            $staged = $this->handover->put($zip);
        } catch (\Exception $e) {
            throw QuotaExceeded::in($e->getMessage()) ? new QuotaExceeded : $e;
        }
        try {
            $args = [$kind, 'install', $staged['cli']];
            if ($force) {
                $args[] = '--force';
            }

            return trim($this->cli->runOrFail($args)['stdout']);
        } finally {
            $this->handover->remove($staged['host']);
        }
    }

    /** @return array{version: ?string, status: ?string}|null null when it is not installed */
    private function state(string $kind, string $slug): ?array
    {
        $extensions = $kind === ExtensionPackage::PLUGIN ? new Plugins($this->cli) : new Themes($this->cli);
        if (! $extensions->isInstalled($slug)['installed']) {
            return null;
        }
        $details = $extensions->get($slug, 'version,status');

        return [
            'version' => self::stringOrNull($details['version'] ?? null),
            'status' => self::stringOrNull($details['status'] ?? null),
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
