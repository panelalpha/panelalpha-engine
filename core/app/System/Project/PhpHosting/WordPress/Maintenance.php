<?php

namespace App\System\Project\PhpHosting\WordPress;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Setting the mode the site already has succeeds. Status takes a silent non-zero is-active exit as enabled=false.
 *
 * WordPress treats .maintenance as an upgrader's short window: it ignores a file whose $upgrading is ten minutes old,
 * and the upgrader deletes it after an update. A mode the customer turned on is a setting, so the engine dates the
 * file in the future and puts it back after an update ({@see maintenanceFile()}).
 */
final class Maintenance
{
    /** 2100-01-01T00:00:00Z: WordPress serves the maintenance page while time() - $upgrading is under ten minutes. */
    public const PINNED_UPGRADING = 4102444800;

    public function __construct(
        private WpCli $cli,
        private ?MaintenanceLock $lock = null,
    ) {}

    /**
     * @return array{enabled: bool}
     */
    public function get(): array
    {
        $result = $this->cli->run(['maintenance-mode', 'is-active']);
        $this->refuseFailedRun($result);

        return [
            'enabled' => ($result['exit_code'] ?? 1) === 0,
        ];
    }

    /**
     * Under the install's lock: a change that read the mode back while another change of it ran answered with that
     * one's state, as a 422 that named the opposite of what was asked.
     *
     * @return array{enabled: bool, message: string}
     */
    public function set(bool $enabled): array
    {
        return $this->lock === null ? $this->setNow($enabled) : $this->lock->run(fn (): array => $this->setNow($enabled));
    }

    /**
     * @return array{enabled: bool, message: string}
     */
    private function setNow(bool $enabled): array
    {
        $action = $enabled ? 'activate' : 'deactivate';
        $result = $this->cli->run(['maintenance-mode', $action]);
        if ($result['exit_code'] !== 0) {
            if ($this->alreadyIs($enabled)) {
                if ($enabled) {
                    $this->pin();
                }

                return [
                    'enabled' => $enabled,
                    'message' => $enabled ? 'Maintenance mode already activated.' : 'Maintenance mode already deactivated.',
                ];
            }

            throw new Exception($this->cli->failureMessage($result));
        }
        if ($enabled) {
            $this->pin();
        }
        $this->confirm($enabled);

        return [
            'enabled' => $enabled,
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * WP-CLI refuses to activate what is active ("Error: Maintenance mode already activated.") and to deactivate what
     * is not. Setting the state the site already has is not a failure: read it back rather than match the sentence.
     * A read that fails leaves the refusal as it was. An active mode is dated again, as a fresh activation is.
     */
    private function alreadyIs(bool $enabled): bool
    {
        try {
            return $this->get()['enabled'] === $enabled;
        } catch (Exception) {
            return false;
        }
    }

    /**
     * Runs an update and puts maintenance mode back when it was on before and the upgrader ended it, best effort.
     * When the mode was on, $update gets WP-CLI arguments that restore .maintenance inside the update's own process
     * right after the upgrader deletes it, so the site never serves pages in between.
     *
     * @template T
     *
     * @param  callable(list<string>): T  $update
     * @return T
     */
    public function keptAcross(callable $update): mixed
    {
        $wasOn = $this->isOn();
        try {
            return $update($wasOn ? ['--exec='.self::keepPinnedCode()] : []);
        } finally {
            if ($wasOn) {
                $this->putBack();
            }
        }
    }

    /** Whether the mode is on; an unreadable state counts as off, so a read never blocks an update. */
    private function isOn(): bool
    {
        try {
            return $this->get()['enabled'];
        } catch (Throwable) {
            return false;
        }
    }

    private function putBack(): void
    {
        try {
            if (! $this->isOn()) {
                $this->set(true);
            }
        } catch (Throwable $e) {
            Log::warning('WordPress maintenance mode could not be turned back on after an update.', ['error' => $e->getMessage()]);
        }
    }

    /** Rewrites .maintenance with the future date, so WordPress keeps serving the maintenance page until it is turned off. */
    private function pin(): void
    {
        $this->cli->runOrFail(['eval', self::pinCode()]);
    }

    public static function pinCode(): string
    {
        return sprintf(
            '$f = ABSPATH . ".maintenance"; if (file_put_contents($f, %s) === false) { WP_CLI::error("Cannot write $f."); }',
            var_export(self::maintenanceFile(), true),
        );
    }

    /**
     * The file adds an `enable_maintenance_mode` filter that lets wp-admin, wp-login.php and SSO links (read on
     * `init`) through; an SSO token that logs nobody in still gets the maintenance page. `$upgrading` stays the first
     * statement, as WP-CLI's is-active reads it from the text.
     */
    private static function maintenanceFile(): string
    {
        return sprintf(<<<'PHP'
            <?php $upgrading = %d;
            if (function_exists('add_filter')) {
                add_filter('enable_maintenance_mode', static function ($on) {
                    if (! $on || ! empty($GLOBALS['panelalpha_maintenance_holds'])) {
                        return $on;
                    }
                    if ((defined('WP_ADMIN') && WP_ADMIN) || basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'wp-login.php') {
                        return false;
                    }
                    if (! empty($_REQUEST['panelalpha_sso']) && function_exists('add_action')) {
                        add_action('init', static function () {
                            $GLOBALS['panelalpha_maintenance_holds'] = true;
                            wp_maintenance();
                        }, PHP_INT_MAX);

                        return false;
                    }

                    return $on;
                });
            }

            PHP, self::PINNED_UPGRADING);
    }

    /**
     * PHP for WP-CLI's --exec (it runs before WordPress loads): on the hooks WordPress fires after its upgrader deleted
     * .maintenance (core: `update_feedback` and `_core_updated_successfully`; plugins and themes: the first callback
     * of `upgrader_process_complete`), a missing file is written again with the future date.
     */
    public static function keepPinnedCode(): string
    {
        return sprintf(
            '$panelalphaKeep = static function ($value = null) { $f = ABSPATH . ".maintenance"; if (! file_exists($f)) { @file_put_contents($f, %s); } return $value; };'
            .' foreach (["update_feedback", "_core_updated_successfully", "upgrader_process_complete"] as $panelalphaHook) { WP_CLI::add_wp_hook($panelalphaHook, $panelalphaKeep, PHP_INT_MIN, 1); }',
            var_export(self::maintenanceFile(), true),
        );
    }

    /**
     * is-active answers "off" with a bare exit 1; an error message beside it means WP-CLI could not tell.
     * PHP warnings and deprecations from plugins are not error messages.
     *
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    private function refuseFailedRun(array $result): void
    {
        if (($result['exit_code'] ?? 1) !== 0 && trim(JsonOutput::stripNoise((string) ($result['stderr'] ?? ''))) !== '') {
            throw new Exception($this->cli->failureMessage($result));
        }
    }

    /**
     * WordPress writes .maintenance without checking that it could, so WP-CLI
     * reports success either way; only the state read back tells.
     */
    private function confirm(bool $enabled): void
    {
        if ($this->get()['enabled'] === $enabled) {
            return;
        }

        throw new Exception($enabled
            ? 'Maintenance mode is still off although WP-CLI reported success: WordPress could not create .maintenance in its install directory.'
            : 'Maintenance mode is still on although WP-CLI reported success: WordPress could not remove .maintenance from its install directory.');
    }
}
