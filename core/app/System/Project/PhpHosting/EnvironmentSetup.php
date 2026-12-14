<?php

namespace App\System\Project\PhpHosting;

use App\System\Privileged;
use App\System\Privileged\Exchange;
use App\System\Project\ContainerLimits;
use App\System\Project\PhpHosting;
use Illuminate\Support\Facades\Log;

final class EnvironmentSetup
{
    public function createFromTemplate(PhpHosting $project, PhpStack $stack): void
    {
        $system = $project->system();
        $projectDir = $system->projectDirPath($project->username());

        $templateVars = $this->templateVars($project);
        $templatesDir = $system->projectFilesTemplateDirPath($project->userModel()->getTemplate());
        $system->filesystem()->makeDirFromTemplate($projectDir, $templatesDir, $templateVars, null, null, self::keptFiles($projectDir));
        $this->selectStackFiles($project, $stack, $projectDir);

        $stack->applySettings($project);
        $this->writeServices($project, $stack);

        $system->exec(Privileged::files()->changeOwnerRecursively('www-data:www-data', $projectDir));

        (new PhpErrorLogConfig)->apply($project);

        $this->setupCrontabFile($project);
    }

    /**
     * What a rebuild leaves as it is, relative to the project directory: the crontab, and each version's custom PHP
     * INI the project's settings wrote. The template's custom.ini is empty, so copying it again would wipe them; a
     * version with no file yet gets the template's.
     *
     * @return list<string>
     */
    public static function keptFiles(string $projectDir): array
    {
        $kept = ['crontabs/www-data'];
        foreach (glob($projectDir.'/php/*/custom.ini') ?: [] as $path) {
            if (is_file($path)) {
                $kept[] = substr($path, strlen($projectDir) + 1);
            }
        }

        return $kept;
    }

    /**
     * The account's Redis reads the file as its own user, from the conf.d its compose file mounts, and only when it
     * starts: a running Redis is restarted when the settings change.
     */
    public function applyRedisSettings(PhpHosting $project): void
    {
        $system = $project->system();
        $projectDir = $system->projectDirPath($project->username());
        $confFile = "{$projectDir}/redis/conf.d/custom.conf";
        $conf = $this->redisConf($project->userModel()->getRedisConfig());
        $previous = is_file($confFile) ? @file_get_contents($confFile) : null;

        $system->runProcess(Privileged::files()->makeDirectories("{$projectDir}/redis/conf.d"));

        $tmpFile = Exchange::fileHolding('tmp_', $conf);
        $process = $system->runProcess(Privileged::files()->copy($tmpFile, $confFile));
        unlink($tmpFile);
        if ($process->getExitCode() !== 0) {
            throw new \Exception("Could not update '{$confFile}': ".($process->getErrorOutput() ?: $process->getOutput()));
        }
        $system->runProcess(Privileged::files()->changeMode('644', $confFile));

        if ($previous !== null && $previous !== $conf) {
            $this->restartRedis($project);
        }
    }

    private function restartRedis(PhpHosting $project): void
    {
        try {
            if ($project->isRunning()) {
                $project->services()->reload('redis');
            }
        } catch (\Throwable $e) {
            Log::warning("Redis of project {$project->username()} keeps its previous settings until it restarts: {$e->getMessage()}");
        }
    }

    /**
     * @return array<string, string>
     */
    public function baseEntrypointInitScripts(PhpHosting $project): array
    {
        $userModel = $project->userModel();
        $username = $userModel->username;
        [$uid] = $userModel->linuxIds();
        $passwdEntryScript = <<<BASH
if getent passwd {$uid} >/dev/null 2>&1 || getent passwd {$username} >/dev/null 2>&1; then
  echo "[init] passwd entry already exists for UID={$uid} or user={$username}, skipping"
else
  echo "[init] adding /etc/passwd entry for UID={$uid}"
  useradd --uid {$uid} --home-dir /home/{$username} --shell /usr/sbin/nologin {$username}
fi
BASH;

        $scripts = ['useradd.sh' => $passwdEntryScript];
        $phpCli = (new PhpCli($project))->bootScript();
        if ($phpCli !== null) {
            $scripts[PhpCli::SCRIPT] = $phpCli;
        }

        return $scripts;
    }

    /**
     * @return array<string, mixed>
     */
    private function templateVars(PhpHosting $project): array
    {
        $system = $project->system();
        $user = $project->userModel();
        [$uid, $gid] = $user->linuxIds();

        return [
            'user' => $user->username,
            'uid' => $uid,
            'gid' => $gid,
            ...ContainerLimits::templateVars($user, $system),
            'php_versions' => $system->php()->listAvailablePhpVersions(),
        ];
    }

    /** Copies the stack's Dockerfile and compose template over the names Docker reads. */
    private function selectStackFiles(PhpHosting $project, PhpStack $stack, string $projectDir): void
    {
        $system = $project->system();
        $system->exec(Privileged::files()->copy("{$projectDir}/{$stack->dockerfileTemplateName()}", "{$projectDir}/Dockerfile"));
        $system->exec(Privileged::files()->copy("{$projectDir}/{$stack->composeTemplateName()}", "{$projectDir}/docker-compose.yml"));
    }

    private function writeServices(PhpHosting $project, PhpStack $stack): void
    {
        $manager = $project->services();
        $services = $stack->services($project);
        $this->setupEntrypointInitScripts($project, $stack, $manager->bootScripts($services));
        $manager->write($services);
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function redisConf(array $settings): string
    {
        $lines = [];
        foreach ($settings as $key => $value) {
            $lines[] = "{$key} {$value}";
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, string>  $bootScripts
     */
    private function setupEntrypointInitScripts(PhpHosting $project, PhpStack $stack, array $bootScripts): void
    {
        $scriptFiles = array_merge(
            $this->baseEntrypointInitScripts($project),
            $stack->entrypointInitScripts($project),
            $bootScripts,
        );
        $system = $project->system();
        $dir = $system->projectDirPath($project->username()).'/entrypoint-init.d';
        $system->runProcess(Privileged::fileLines()->removeScripts($dir));
        foreach ($scriptFiles as $name => $script) {
            $file = "{$dir}/{$name}";
            $system->filesystem()->filePutContents($file, $script);
        }
    }

    private function setupCrontabFile(PhpHosting $project): void
    {
        $system = $project->system();
        $file = $system->projectDirPath($project->username()).'/crontabs/www-data';
        if (! is_file($file)) {
            $system->exec(Privileged::files()->touch($file));
        }
        $chown = $project->userModel()->getChownString() ?? '33:33';
        $system->exec(Privileged::files()->changeOwner($chown, $file));
        $system->exec(Privileged::files()->changeMode('600', $file));
        $project->project()->cron()->rewrite();
    }
}
