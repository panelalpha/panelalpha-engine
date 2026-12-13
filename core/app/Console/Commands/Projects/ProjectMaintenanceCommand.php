<?php

namespace App\Console\Commands\Projects;

use App\Models\User;
use App\System\Project\MaintenanceMode;
use Illuminate\Console\Command;
use Throwable;

class ProjectMaintenanceCommand extends Command
{
    protected $signature = 'project:maintenance
        {project : Project username}
        {action=status : status, on or off}
        {--page= : Path to an HTML file for the maintenance page}
        {--retry-after= : Seconds the browser waits before retrying (60-86400)}
        {--bypass-ip=* : IP address or CIDR range allowed through}
        {--until= : ISO 8601 time at which maintenance ends}
        {--rotate-bypass : Issue a new bypass cookie}
        {--force : Skip confirmation}';

    protected $description = 'Read, turn on, or turn off edge maintenance mode for a project';

    public function handle(): int
    {
        $user = User::findByUsername((string) $this->argument('project'));
        if (! $user) {
            $this->error("No such project: '{$this->argument('project')}'");

            return self::FAILURE;
        }

        return match (strtolower((string) $this->argument('action'))) {
            'status' => $this->status($user),
            'on' => $this->enable($user),
            'off' => $this->disable($user),
            default => $this->unknownAction(),
        };
    }

    private function status(User $user): int
    {
        $state = MaintenanceMode::config($user);

        $this->line('Maintenance: '.($state['enabled'] ? 'on' : 'off'));
        if (! $state['enabled']) {
            return self::SUCCESS;
        }

        $this->line("Retry-After: {$state['retry_after_seconds']} seconds");
        $this->line('Bypass IPs: '.($state['bypass_ips'] === [] ? '(none)' : implode(', ', $state['bypass_ips'])));
        $this->line('Ends at: '.($state['ends_at'] ?? '(not scheduled)'));
        $this->line('Page: '.($state['page_html'] === null ? 'engine default' : 'custom'));
        $this->printBypass($user);

        return self::SUCCESS;
    }

    private function enable(User $user): int
    {
        $settings = $this->settings();
        if ($settings === null) {
            return self::FAILURE;
        }
        if (! $this->confirmed("Turn on maintenance mode for '{$user->username}'?")) {
            return self::SUCCESS;
        }

        try {
            $reloaded = MaintenanceMode::enable($user, $settings);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Maintenance mode enabled for '{$user->username}'.");
        $this->printBypass($user);
        $this->printPendingReload($reloaded);

        return self::SUCCESS;
    }

    private function disable(User $user): int
    {
        if (! MaintenanceMode::isEnabled($user)) {
            $this->info("Maintenance mode is already off for '{$user->username}'.");

            return self::SUCCESS;
        }
        if (! $this->confirmed("Turn off maintenance mode for '{$user->username}'?")) {
            return self::SUCCESS;
        }

        try {
            $reloaded = MaintenanceMode::disable($user);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Maintenance mode disabled for '{$user->username}'.");
        $this->printPendingReload($reloaded);

        return self::SUCCESS;
    }

    private function confirmed(string $question): bool
    {
        if ($this->option('force') || $this->confirm($question, true)) {
            return true;
        }

        $this->info('Aborted.');

        return false;
    }

    private function printBypass(User $user): void
    {
        $cookie = MaintenanceMode::cookieValue($user);
        if ($cookie === null) {
            return;
        }

        $this->line("Bypass cookie: {$cookie}");
        $this->line('Bypass URL: '.(MaintenanceMode::bypassUrl($user) ?? '(no main domain)'));
    }

    private function printPendingReload(bool $reloaded): void
    {
        if (! $reloaded) {
            $this->line('Webserver reload is pending.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function settings(): ?array
    {
        $page = $this->pageOption();
        $retryAfter = $page === false ? false : $this->retryAfterOption();
        if ($retryAfter === false) {
            return null;
        }

        return array_filter([
            'enabled' => true,
            'page_html' => $page,
            'retry_after_seconds' => $retryAfter,
            'bypass_ips' => array_values((array) $this->option('bypass-ip')) ?: null,
            'ends_at' => ((string) $this->option('until')) ?: null,
            'rotate_bypass_token' => $this->option('rotate-bypass') ? true : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** The page file's HTML, null without --page, false when it cannot be read. */
    private function pageOption(): string|false|null
    {
        $page = (string) $this->option('page');
        if ($page === '') {
            return null;
        }

        $html = @file_get_contents($page);
        if (! is_string($html)) {
            $this->error("Could not read the maintenance page '{$page}'.");

            return false;
        }

        return $html;
    }

    /** Seconds from --retry-after, null without it, false when it is not a number. */
    private function retryAfterOption(): int|false|null
    {
        $retryAfter = (string) $this->option('retry-after');
        if ($retryAfter === '') {
            return null;
        }

        if (! is_numeric($retryAfter)) {
            $this->error('--retry-after must be a number of seconds.');

            return false;
        }

        return (int) $retryAfter;
    }

    private function unknownAction(): int
    {
        $this->error('Action must be status, on or off.');

        return self::FAILURE;
    }
}
