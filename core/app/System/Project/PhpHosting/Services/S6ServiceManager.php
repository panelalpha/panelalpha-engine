<?php

namespace App\System\Project\PhpHosting\Services;

use App\System\Privileged;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use InvalidArgumentException;

/**
 * s6 as the template sets it up: `services/<name>/run` mounted at {@see SOURCE_DIR}, copied to {@see SCAN_DIR} at boot.
 * The template ships redis and cron; the engine writes the PHP handlers (and Apache), every one in the foreground.
 */
final class S6ServiceManager implements ServiceManager
{
    /** Relative to the project dir. */
    public const SERVICES_DIR = 'services';

    /** The project dir's services/, as the account sees it. */
    public const SOURCE_DIR = '/etc/s6/account';

    /** Where the account's s6-svscan scans. */
    public const SCAN_DIR = '/run/service';

    /** In a service dir: the service drains on SIGQUIT ({@see Service::$drains}). s6 itself ignores the file. */
    public const DRAIN_FILE = 'drain';

    /**
     * How long {@see retire()} waits for a draining service before it kills it: php-fpm's process_control_timeout
     * ({@see PhpErrorLogConfig::FPM_GLOBAL}) plus the few seconds its master takes to exit after it.
     */
    public const DRAIN_MILLISECONDS = 35000;

    /**
     * Kills every process of session $sid but the shell running it. A builtin read per process, not a cat, so an
     * account crowded with stuck processes is gone through inside s6's finish deadline.
     */
    private const KILL_SESSION = <<<'SH'
        for p in /proc/[0-9]*; do
          { read -r s < "$p/stat"; } 2>/dev/null || continue
          set -- ${s##*) }
          [ "$4" = "$sid" ] && [ "${p#/proc/}" != "$$" ] && kill -9 "${p#/proc/}" 2>/dev/null
        done

        SH;

    /**
     * The run file notes its session id, and finish kills what is left of that session, so workers of a
     * master that died hard cannot keep holding the port. A session, not a group: runuser (lsphp) makes its own.
     * A finish s6 cut short at its deadline leaves the id behind, and the next run kills that session first: an
     * Apache master left alive there kept its pid file and refused every new start ("httpd (pid N) already running").
     */
    private const RUN_PREFIX = "#!/bin/bash\n"
        ."if [ -s sid ]; then\n"
        ."sid=\$(cat sid)\n"
        .self::KILL_SESSION
        ."fi\n"
        ."echo \$\$ > sid\n";

    /** The id goes only once its session is gone, so a finish killed halfway leaves it to the next run. */
    private const FINISH = "#!/bin/sh\n"
        ."[ -s sid ] || exit 0\n"
        ."sid=\$(cat sid)\n"
        .self::KILL_SESSION
        ."rm -f sid\n"
        ."exit 0\n";

    public function __construct(private readonly PhpHosting $project) {}

    /** Whether the account was rendered from the s6 template. */
    public static function manages(PhpHosting $project): bool
    {
        return is_dir($project->project()->projectDirPath().'/'.self::SERVICES_DIR);
    }

    public function bootScripts(array $services): array
    {
        return [];
    }

    /**
     * Each service gets a run and a finish file. The template's own services
     * are left alone; the runner's files, if the account still has them, go.
     */
    public function write(array $services): void
    {
        $dir = $this->project->project()->projectDirPath().'/'.self::SERVICES_DIR;

        $wanted = [];
        foreach ($services as $service) {
            $wanted[] = $this->writeService($dir, self::name($service->name), $service->command, $service->drains);
        }
        $this->removeServicesNotIn($dir, $wanted);

        RunnerServiceManager::removeLayout($this->project);
    }

    private function writeService(string $dir, string $name, string $command, bool $drains): string
    {
        $filesystem = $this->project->system()->filesystem();
        $filesystem->filePutContents("{$dir}/{$name}/run", self::RUN_PREFIX."{$command}\n", null, '755');
        $filesystem->filePutContents("{$dir}/{$name}/finish", self::FINISH, null, '755');
        $drain = "{$dir}/{$name}/".self::DRAIN_FILE;
        if ($drains) {
            $filesystem->filePutContents($drain, '');
        } elseif (is_file($drain)) {
            $this->project->system()->exec(Privileged::files()->removeIfExists($drain));
        }

        return $name;
    }

    /**
     * @param  list<string>  $wanted
     */
    private function removeServicesNotIn(string $dir, array $wanted): void
    {
        $system = $this->project->system();
        $templateDir = $system->projectFilesTemplateDirPath($this->project->userModel()->getTemplate()).'/'.self::SERVICES_DIR;
        foreach (glob($dir.'/*', GLOB_ONLYDIR) ?: [] as $path) {
            $name = basename($path);
            if (! in_array($name, $wanted, true) && ! is_dir("{$templateDir}/{$name}")) {
                $system->exec(Privileged::files()->removeTree($path));
            }
        }
    }

    public function sync(): void
    {
        $this->project->system()->runProcess($this->project->execArgv(['sh', '-c', self::syncScript()]));
    }

    /** Fails when a service does not come up, so the caller keeps what it would have retired. */
    public function start(): void
    {
        $this->project->system()->exec($this->project->execArgv(['sh', '-c', self::startScript()]));
    }

    public function retire(): void
    {
        $this->project->system()->runProcess($this->project->execArgv(['sh', '-c', self::retireScript()]));
    }

    public function reload(string $service): void
    {
        $this->project->system()->exec($this->project->execArgv(['s6-svc', '-r', self::SCAN_DIR.'/'.self::name($service)]));
    }

    public function restartArgv(string $service): array
    {
        return ['sh', '-c', self::restartScriptFor($service)];
    }

    /** s6 starts nothing it does not supervise, so there is no stray copy to stop. */
    public function restartScript(string $service, string $mainProcess): string
    {
        return self::restartScriptFor($service);
    }

    /**
     * Inside the account: bring the scan dir in line with services/. A changed run file
     * takes effect at the service's next restart.
     */
    public static function syncScript(): string
    {
        return implode("\n", [
            'set -e',
            self::copyServicesScript(),
            self::retireRemovedServicesScript(),
            self::startServicesScript(),
            self::removeRetiredServicesScript(),
            'true',
        ]);
    }

    /**
     * Inside the account: what {@see syncScript()} adds, nothing it stops. The scan is asked for here, since no
     * retire runs before it to ask for one.
     */
    public static function startScript(): string
    {
        return implode("\n", [
            'set -e',
            self::copyServicesScript(),
            's6-svscanctl -a '.self::SCAN_DIR,
            self::startServicesScript(),
        ]);
    }

    /**
     * Inside the account: what {@see syncScript()} stops, a draining service with SIGQUIT and the time it needs to
     * finish its requests; s6 must not start it again when it exits, and kills it only once that time is up.
     */
    public static function retireScript(): string
    {
        return implode("\n", [
            'set -e',
            self::retireRemovedServicesScript(drain: true),
            self::removeRetiredServicesScript(),
            'true',
        ]);
    }

    private static function copyServicesScript(): string
    {
        $src = self::SOURCE_DIR;
        $scan = self::SCAN_DIR;

        return <<<SH
            for d in {$src}/*/; do
              [ -d "\$d" ] || continue
              n=\$(basename "\$d")
              mkdir -p {$scan}/\$n
              cp -a "\$d." {$scan}/\$n/
            done
            SH;
    }

    /**
     * Stops a service gone from services/ and hides its dir, as s6-svscan ignores dot-names. The dir is moved only
     * once the service is down: s6-svscanctl -n brings down what it no longer finds, which would cut a drain short.
     */
    private static function retireRemovedServicesScript(bool $drain = false): string
    {
        $src = self::SOURCE_DIR;
        $scan = self::SCAN_DIR;
        $stop = 's6-svc -wd -T 10000 -d "$d" || s6-svc -k "$d" || true';
        if ($drain) {
            $file = self::DRAIN_FILE;
            $ms = self::DRAIN_MILLISECONDS;
            $stop = <<<SH
                if [ -f "\${d}{$file}" ]; then
                    s6-svc -O "\$d" || true
                    s6-svc -wd -T {$ms} -q "\$d" || s6-svc -k "\$d" || true
                  else
                    {$stop}
                  fi
                SH;
        }

        return <<<SH
            for d in {$scan}/*/; do
              [ -d "\$d" ] || continue
              n=\$(basename "\$d")
              [ -d {$src}/\$n ] && continue
              {$stop}
              mv "\$d" {$scan}/.retired-\$n-\$\$
            done
            s6-svscanctl -an {$scan}
            SH;
    }

    private static function startServicesScript(): string
    {
        $src = self::SOURCE_DIR;
        $scan = self::SCAN_DIR;

        return <<<SH
            for d in {$src}/*/; do
              [ -d "\$d" ] || continue
              n=\$(basename "\$d")
              i=0; until s6-svok {$scan}/\$n || [ \$i -ge 50 ]; do sleep 0.1; i=\$((i+1)); done
              s6-svc -u {$scan}/\$n
            done
            SH;
    }

    /**
     * s6-svscan lets go of a retired supervisor asynchronously: waits up to 5s, then removes
     * the dirs no longer supervised and leaves the rest to the next sync.
     */
    private static function removeRetiredServicesScript(): string
    {
        $scan = self::SCAN_DIR;

        return <<<SH
            i=0
            while [ \$i -lt 50 ]; do
              up=0
              for d in {$scan}/.retired-*/; do
                if [ -d "\$d" ] && s6-svok "\$d"; then up=1; fi
              done
              [ \$up = 1 ] || break
              sleep 0.1; i=\$((i+1))
            done
            for d in {$scan}/.retired-*/; do
              [ -d "\$d" ] && ! s6-svok "\$d" && rm -rf "\$d"
            done
            SH;
    }

    /**
     * Inside the account: restart $service with its current run file, or start it; killed if not stopped
     * after 10s. Exits EXIT_NOT_MANAGED when services/ has no such service.
     */
    public static function restartScriptFor(string $service): string
    {
        $name = self::name($service);
        $src = self::SOURCE_DIR.'/'.$name;
        $dst = self::SCAN_DIR.'/'.$name;
        $scan = self::SCAN_DIR;
        $notManaged = self::EXIT_NOT_MANAGED;

        return <<<SH
            [ -f {$src}/run ] || exit {$notManaged}
            set -e
            mkdir -p {$dst}
            cp -a {$src}/. {$dst}/
            s6-svscanctl -a {$scan}
            i=0; until s6-svok {$dst} || [ \$i -ge 50 ]; do sleep 0.1; i=\$((i+1)); done
            s6-svc -wd -T 10000 -d {$dst} || { s6-svc -k {$dst}; s6-svc -wd -T 5000 -d {$dst}; }
            s6-svc -wu -T 10000 -u {$dst}
            SH;
    }

    /** Service names go into paths and shell text unquoted. */
    private static function name(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException("Not a service name: {$name}");
        }

        return $name;
    }
}
