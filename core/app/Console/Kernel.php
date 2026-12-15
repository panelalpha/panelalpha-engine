<?php

namespace App\Console;

use App\Exceptions\Handler;
use App\Models\AppSsoToken;
use App\Models\HubConnection;
use App\Models\MysqlSsoToken;
use App\Models\TokenRotation;
use App\Support\RootConsoleOwnership;
use App\System\Services\Exim;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Throwable;

class Kernel extends ConsoleKernel
{
    /**
     * `withoutOverlapping()` expiry in minutes, per cadence. Laravel's default
     * is 1440, and a `schedule:run` killed by a core restart never releases its
     * mutex, so a stale one should cost a run or two rather than a day.
     */
    private const MUTEX_MINUTE = 5;

    private const MUTEX_FIVE_MINUTES = 5;

    private const MUTEX_HOURLY = 50;

    private const MUTEX_SIX_HOURS = 300;

    private const MUTEX_DAILY = 720;

    private const MUTEX_WEEKLY = 1000;

    /**
     * For a command that can outlast its cadence (uploads, prunes, a `du` of every project): an expiry
     * equal to the cadence let the next tick start a second copy beside a live run. A core restart
     * clears every mutex anyway, so only a run killed on its own waits this out.
     */
    private const MUTEX_LONG_RUNNING = 60;

    /**
     * @return void
     */
    public function bootstrap()
    {
        parent::bootstrap();

        if (App::runningInConsole() && self::effectiveUid() === 0) {
            $this->separateRootViewCache();
        }

        if (RootConsoleOwnership::applies(App::runningInConsole(), self::effectiveUid(), App::runningUnitTests())) {
            RootConsoleOwnership::register();
        }
    }

    /**
     * Collision (a dev dependency, installed on hosts) replaces the exception
     * handler's console rendering with a stack dump; a failure the user can
     * act on stays one plain line either way.
     */
    protected function renderException($output, Throwable $e)
    {
        if (! Handler::renderPlainForConsole($output, $e)) {
            parent::renderException($output, $e);
        }
    }

    /**
     * Define the application's command schedule. Registration order is the
     * order in which commands due in the same minute run.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $this->scheduleLogPruning($schedule);
        $this->scheduleInterruptedWorkRecovery($schedule);
        $this->scheduleMailSenders($schedule);
        $this->scheduleExpiredSecretPurges($schedule);
        $this->scheduleGitCredentialSweep($schedule);
        $this->scheduleTunnelExpiry($schedule);
        $this->scheduleMaintenanceExpiry($schedule);
        $this->scheduleCertificateRenewal($schedule);
        $this->scheduleImportedDomainSwitch($schedule);
        $this->scheduleHostDiskUpkeep($schedule);
        $this->scheduleMonitoring($schedule);
        $this->scheduleHubReports($schedule);
        $this->scheduleAutomaticBackups($schedule);
        $this->scheduleRecipeUpdates($schedule);
    }

    /**
     * The app recipes, once a day: an hourly tick that runs only when the last check is a day old, so a new engine
     * checks within the hour and a missed day is caught up. Each engine ticks at its own minute, from its app key, so
     * engines do not reach the recipes repository all at once.
     */
    private function scheduleRecipeUpdates(Schedule $schedule): void
    {
        $schedule->command('recipes:update --if-due')->hourlyAt(self::recipeMinute((string) config('app.key')))
            ->runInBackground()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
    }

    /** The minute of the hour this engine checks for recipes. */
    public static function recipeMinute(string $appKey): int
    {
        return crc32('recipes:'.$appKey) % 60;
    }

    /**
     * Report to PanelAlpha Connect each minute, in the background: the report waits for this engine's second of the
     * minute, and nothing else scheduled may wait with it. Once connected, every vhost is rendered with the route its
     * admin login arrives on.
     */
    private function scheduleHubReports(Schedule $schedule): void
    {
        $schedule->command('hub:report')->everyMinute()->runInBackground()->when(fn (): bool => HubConnection::isActive());
        $schedule->command('hub:sso-routes')->everyFiveMinutes()->runInBackground()->withoutOverlapping(self::MUTEX_LONG_RUNNING)
            ->when(fn (): bool => HubConnection::isActive());
    }

    /** The uid commands run as, or -1 when POSIX functions are unavailable. */
    private static function effectiveUid(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : -1;
    }

    /** Compile root's Blade views apart, so files it writes never block the web user's own. */
    private function separateRootViewCache(): void
    {
        $compiledPath = (string) Config::get('view.compiled');
        Config::set('view.compiled', $compiledPath.'/console');
    }

    /**
     * Metrics, the deploy log archive, Connect's call log (30 days), and task
     * rows. Task lines are a poll buffer, not the deploy archive: keep the newest
     * 50 deploys per project and 10 of every other job; daily, since one
     * untrimmed deploy writes thousands of lines.
     */
    private function scheduleLogPruning(Schedule $schedule): void
    {
        $schedule->command('metrics:prune')->daily()->withoutOverlapping(self::MUTEX_DAILY);
        $schedule->command('hub:prune')->daily()->withoutOverlapping(self::MUTEX_DAILY);
        $schedule->command('deploy:log:prune')->monthly()->withoutOverlapping(self::MUTEX_WEEKLY);
        $schedule->command('task:prune')->daily()->withoutOverlapping(self::MUTEX_DAILY);
    }

    /**
     * Every minute, finish what a dead process left behind: a task row nobody
     * will mark terminal (after a two-minute grace, so a starting deploy is not
     * raced), a redeploy halfway between app generations (only when its deploy lock is free) and a suspend or
     * unsuspend that saved its status but never applied it.
     */
    private function scheduleInterruptedWorkRecovery(Schedule $schedule): void
    {
        $schedule->command('task:reconcile --older-than=120')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('deploy:generations:sweep')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('project:suspension:reapply --older-than=120')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
    }

    /**
     * The sender domains each project may use follow its domains, where their DNS points and the address its account
     * container starts with. A project's own changes refresh the map at once ({@see Exim::refreshSendersAfterChangeOf()});
     * this run reads every account's address again and catches what changes outside them, DNS among it. Exim reads
     * the map per message; it is restarted only when a system project's address moved, which its reserved connections
     * name. Each domain's DNS answer is reused for {@see Exim::SENDER_DNS_TTL_SECONDS}, so a run asks DNS about few names.
     */
    private function scheduleMailSenders(Schedule $schedule): void
    {
        $schedule->command('system:exim:rebuild --senders')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
    }

    /**
     * Hourly removal of ACME challenges, expired vault entries (after a grace
     * hour, so a status check still says `expired`), spent or expired SSO
     * tokens, since an unredeemed app token still holds a live session cookie,
     * and the source secrets of WordPress imports left idle for days.
     */
    private function scheduleExpiredSecretPurges(Schedule $schedule): void
    {
        $schedule->command('acme:challenge:prune')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('vault:purge')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('ssl:kept:prune')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('wordpress:migrate:expire-secrets')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('uploads:prune')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('model:prune', [
            '--model' => [AppSsoToken::class, MysqlSsoToken::class, TokenRotation::class],
        ])->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
    }

    /**
     * Reaches a project that never runs git again; stale only, so one running now keeps its files.
     */
    private function scheduleGitCredentialSweep(Schedule $schedule): void
    {
        $schedule->command('git:credentials:sweep')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
    }

    /**
     * A tunnel's own `ExpireTunnel` job removes it at the lifetime it was
     * given; this sweep is what removes one whose job never ran, so a preview's
     * day is honoured even then.
     */
    private function scheduleTunnelExpiry(Schedule $schedule): void
    {
        $schedule->command('tunnels:expire')->everyFiveMinutes()->withoutOverlapping(self::MUTEX_FIVE_MINUTES);
    }

    /** A minute is the resolution of an ends_at window. */
    private function scheduleMaintenanceExpiry(Schedule $schedule): void
    {
        $schedule->command('maintenance:expire')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
    }

    /**
     * Renewals are exempt from Let's Encrypt's new-certificate rate limit; off-peak, never two at once.
     * Proxy rules follow the server's certificates hourly, since certbot changes those outside the engine.
     * A new domain's first certificate is tried every five minutes, each name on its own backoff.
     */
    private function scheduleCertificateRenewal(Schedule $schedule): void
    {
        $schedule->command('ssl:project-cert:auto')->everyFiveMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
        $schedule->command('ssl:project-cert:renew')->dailyAt('03:10')->withoutOverlapping(self::MUTEX_DAILY);
        $schedule->command('proxy:rule:refresh-certificates')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
    }

    /**
     * Imported sites waiting for their domain's DNS get their certificate and
     * lose the preview tunnel once the domain points here. A quarter-hour keeps
     * a domain whose authority check fails under Let's Encrypt's five failed
     * validations an hour.
     */
    private function scheduleImportedDomainSwitch(Schedule $schedule): void
    {
        $schedule->command('wordpress:migrate:dns-switch')->everyFifteenMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
    }

    /**
     * Automatic project backups: the command runs the schedules that are due, so a minute is the resolution. The backups
     * kept from deleted projects go once they are past the retention; days are its unit, so once a day. What a failed
     * backup left in a store that was down is tried again hourly, as the store may be back by then.
     */
    private function scheduleAutomaticBackups(Schedule $schedule): void
    {
        $schedule->command('backups:run-scheduled')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('backup:kept:prune')->dailyAt('04:45')->withoutOverlapping(self::MUTEX_DAILY);
        $schedule->command('backup:failed:clean')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
    }

    /**
     * Rebuild base images off-hours so no customer deploy pays for it, and free
     * host disk: build caches of projects idle for 24h, images outside the
     * catalogue (hourly, as it defers while a deploy runs) and, when space runs low, more.
     */
    private function scheduleHostDiskUpkeep(Schedule $schedule): void
    {
        $schedule->command('system:image:prewarm --refresh')->weeklyOn(0, '03:30')->withoutOverlapping(self::MUTEX_WEEKLY);
        $schedule->command('deploy:cache:prune')->dailyAt('04:15')->withoutOverlapping(self::MUTEX_DAILY);
        $schedule->command('system:image:prune --due-after=20h')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('system:disk:guard')->everyFiveMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
    }

    /**
     * Ship spooled telemetry (QUEUE_CONNECTION is `sync`, so a queued job would
     * sit inside the deploy request), repair accounts sysbox unmapped, sample
     * project CPU and memory every minute (minute rows kept two days, hourly
     * averages the month), measure project disk use (`du` walks every file, so
     * a quarter-hour; the API reads the stored figure), this month's transfer
     * and visitors, record whether each PHP hosting project holds WordPress, name
     * the projects and builds the outbound limits stopped, reload (Open)LiteSpeed
     * after a PHP hosting container started, sweep application health, and update
     * the AWStats databases.
     */
    private function scheduleMonitoring(Schedule $schedule): void
    {
        $schedule->command('telemetry:ship')->everyFiveMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
        $schedule->command('project:mapping:check')->everyFiveMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
        $schedule->command('metrics:projects:sample')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('system:egress:sync')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('webserver:reload-after-php-start')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('metrics:projects:rollup')->hourlyAt(2)->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('metrics:projects:disk')->everyFifteenMinutes()->withoutOverlapping(self::MUTEX_LONG_RUNNING);
        $schedule->command('metrics:projects:traffic')->hourly()->withoutOverlapping(self::MUTEX_HOURLY);
        $schedule->command('projects:app-type:sample')->everyMinute()->withoutOverlapping(self::MUTEX_MINUTE);
        $schedule->command('project:health:report')->everySixHours()->withoutOverlapping(self::MUTEX_SIX_HOURS);
        $schedule->command('stats:update')->daily()->withoutOverlapping(self::MUTEX_DAILY);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        /** @psalm-suppress UnresolvableInclude  */
        require base_path('routes/console.php');
    }
}
