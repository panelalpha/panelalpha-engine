<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Exceptions\ProblemException;

/**
 * Auto-updates of core (WP_AUTO_UPDATE_CORE: off|on|minor), plugins and themes (`auto-updates enable|disable --all`),
 * and of single plugins and themes by slug. The read lists every plugin and theme too, since the aggregate cannot show
 * a partly enabled type. It reports the wp-config.php constants that block updates and never fails on an unknown core value.
 * Constants are read as the PHP values WordPress compares, not as text: the string 'false' is not false.
 */
final class AutoUpdate
{
    private const CORE_CONSTANT = 'WP_AUTO_UPDATE_CORE';

    /** The field that sets single items of each type. */
    private const ITEM_FIELDS = ['plugin' => 'plugin_items', 'theme' => 'theme_items'];

    /** The WP-CLI action that gives an item each state. */
    private const ITEM_ACTIONS = ['on' => 'enable', 'off' => 'disable'];

    /** WP_AUTO_UPDATE_CORE values WordPress treats like true: every update, development ones included. */
    private const CORE_ALL_VALUES = ['beta', 'rc', 'development', 'branch-development'];

    /** Constants that block automatic updates when PHP reads them as true, in the order they are reported. */
    private const BLOCKING_CONSTANTS = ['DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED'];

    public function __construct(
        private WpCli $cli,
    ) {}

    /**
     * @return array{
     *     core: string,
     *     plugins: string,
     *     themes: string,
     *     plugin_items: array<string, string>,
     *     theme_items: array<string, string>,
     *     blocked_by: list<string>,
     * }
     */
    public function get(): array
    {
        $core = $this->readCore();
        $pluginItems = $this->readItems('plugin');
        $themeItems = $this->readItems('theme');

        $blockedBy = [];
        foreach (self::BLOCKING_CONSTANTS as $name) {
            if ((bool) $this->readConstant($name)) {
                $blockedBy[] = $name;
            }
        }

        return [
            'core' => $core,
            'plugins' => $this->aggregate($pluginItems),
            'themes' => $this->aggregate($themeItems),
            'plugin_items' => $pluginItems,
            'theme_items' => $themeItems,
            'blocked_by' => $blockedBy,
        ];
    }

    /**
     * A slug that is not installed refuses the whole call before anything is written.
     *
     * @param  array{core?: string, plugins?: string, themes?: string, plugin_items?: array<string, string>, theme_items?: array<string, string>}  $fields
     * @return array{core?: string, plugins?: string, themes?: string, plugin_items?: array<string, string>, theme_items?: array<string, string>}
     */
    public function set(array $fields): array
    {
        $items = [];
        foreach (self::ITEM_FIELDS as $type => $field) {
            if (($fields[$field] ?? []) !== []) {
                $items[$type] = $fields[$field];
            }
        }
        $this->refuseMissingItems($items);

        $written = [];
        if (isset($fields['core'])) {
            $this->writeCore($fields['core']);
            $written['core'] = $fields['core'];
        }
        if (isset($fields['plugins'])) {
            $this->writeTypeStatus('plugin', $fields['plugins']);
            $written['plugins'] = $fields['plugins'];
        }
        if (isset($fields['themes'])) {
            $this->writeTypeStatus('theme', $fields['themes']);
            $written['themes'] = $fields['themes'];
        }
        foreach ($items as $type => $states) {
            $this->writeItemStatuses($type, $states);
            $written[self::ITEM_FIELDS[$type]] = $states;
        }

        return $written;
    }

    /**
     * WordPress compares WP_AUTO_UPDATE_CORE strictly: false turns core updates off, true (or a development channel) on,
     * 'minor' minor only, and anything else, undefined included, leaves its default of minor updates.
     */
    private function readCore(): string
    {
        $value = $this->readConstant(self::CORE_CONSTANT);

        return match (true) {
            $value === false => 'off',
            $value === true, in_array($value, self::CORE_ALL_VALUES, true) => 'on',
            default => 'minor',
        };
    }

    /**
     * true/false are PHP literals and go in raw; 'minor' is a string, and
     * written raw it would be an undefined constant that breaks the site.
     */
    private function writeCore(string $mode): void
    {
        $args = match ($mode) {
            'off' => ['false', '--raw'],
            'on' => ['true', '--raw'],
            'minor' => ['minor'],
            default => throw new Exception("Invalid core auto-update mode: {$mode}."),
        };

        $this->cli->runOrFail(
            ['config', 'set', self::CORE_CONSTANT, $args[0], '--type=constant', ...array_slice($args, 1)],
        );
    }

    /**
     * The constant's value as wp-config.php defines it, null when it is not defined. Read as JSON, since WP-CLI prints a
     * false constant as an empty line; a string JSON cannot carry reads as the plain output.
     */
    private function readConstant(string $name): mixed
    {
        $result = $this->cli->run(['config', 'get', $name, '--type=constant', '--format=json']);
        if (($result['exit_code'] ?? 1) !== 0) {
            return null;
        }
        $output = rtrim($result['stdout'], "\r\n");
        $value = json_decode($output, true);

        return json_last_error() === JSON_ERROR_NONE ? $value : $output;
    }

    /**
     * Per-item auto-update status, as WP-CLI reports it (enabled|disabled). With nothing of the type installed WP-CLI
     * prints no JSON at all, only an empty line or `Success: No plugins installed.`: that is no items.
     *
     * @return array<string, string>
     */
    private function readItems(string $type): array
    {
        $result = $this->cli->runOrFail(
            [$type, 'auto-updates', 'status', '--all', '--format=json'],
        );
        $output = JsonOutput::stripNoise($result['stdout']);
        if ($output === '' || preg_match('/^Success: No (?:plugins|themes) installed\.?$/i', trim($output)) === 1) {
            return [];
        }

        $items = [];
        foreach (JsonOutput::decode($result['stdout']) as $row) {
            if (! is_array($row) || ! isset($row['name'])) {
                continue;
            }
            $items[(string) $row['name']] = strtolower((string) ($row['status'] ?? ''));
        }

        return $items;
    }

    /**
     * on when every item is enabled (or none are installed), otherwise off.
     *
     * @param  array<string, string>  $items
     */
    private function aggregate(array $items): string
    {
        foreach ($items as $status) {
            if (! $this->isEnabled($status)) {
                return 'off';
            }
        }

        return 'on';
    }

    /**
     * WP-CLI exits non-zero when some items already had the state ("Only
     * enabled 3 of 4"). That is success as long as all now have it.
     */
    private function writeTypeStatus(string $type, string $mode): void
    {
        $action = match ($mode) {
            'on' => 'enable',
            'off' => 'disable',
            default => throw new Exception("Invalid {$type} auto-update mode: {$mode}."),
        };

        $result = $this->cli->run([$type, 'auto-updates', $action, '--all']);
        if (($result['exit_code'] ?? 1) === 0) {
            return;
        }

        foreach ($this->readItems($type) as $status) {
            if ($this->isEnabled($status) !== ($mode === 'on')) {
                throw new Exception($this->cli->failureMessage($result));
            }
        }
    }

    /**
     * @param  array<string, array<string, string>>  $items  type => slug => on|off
     *
     * @throws ProblemException 422 on `<field>.<slug>` for each slug that is not installed
     */
    private function refuseMissingItems(array $items): void
    {
        $problems = [];
        foreach ($items as $type => $states) {
            $installed = $this->readItems($type);
            foreach (array_keys($states) as $slug) {
                if (! array_key_exists($slug, $installed)) {
                    $problems[] = [
                        'field' => self::ITEM_FIELDS[$type].'.'.$slug,
                        'code' => $type.'_not_installed',
                        'message' => "No {$type} '{$slug}' is installed.",
                    ];
                }
            }
        }

        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    /**
     * One WP-CLI call per state, with every slug that gets it. WP-CLI exits non-zero when one already had the state
     * ("Auto-updates already enabled"); that is success as long as each now has it.
     *
     * @param  array<string, string>  $states  slug => on|off
     */
    private function writeItemStatuses(string $type, array $states): void
    {
        $failed = [];
        foreach (self::ITEM_ACTIONS as $mode => $action) {
            $slugs = [];
            foreach ($states as $slug => $state) {
                if (! isset(self::ITEM_ACTIONS[$state])) {
                    throw new Exception("Invalid {$type} auto-update mode for {$slug}: {$state}.");
                }
                if ($state === $mode) {
                    $slugs[] = WpCli::positional((string) $slug);
                }
            }
            if ($slugs === []) {
                continue;
            }

            $result = $this->cli->run([$type, 'auto-updates', $action, ...$slugs]);
            if ($result['exit_code'] !== 0) {
                $failed[$mode] = $result;
            }
        }
        if ($failed === []) {
            return;
        }

        $now = $this->readItems($type);
        foreach ($states as $slug => $state) {
            if (isset($failed[$state]) && $this->isEnabled($now[$slug] ?? '') !== ($state === 'on')) {
                throw new Exception($this->cli->failureMessage($failed[$state]));
            }
        }
    }

    private function isEnabled(string $status): bool
    {
        return $status === 'enabled' || $status === 'on';
    }
}
