<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Platform\Strategies;
use Illuminate\Container\Container;

/**
 * npm/yarn/pnpm/bun mechanics shared by every JS recipe: which manager a repo uses, its commands,
 * and the install-time quirks (frozen lockfiles, corepack pinning, git-hook scripts).
 */
class JsPackageManager
{
    /** Dependencies that only a project written for Bun's own APIs declares. */
    private const BUN_TYPE_PACKAGES = ['bun-types', '@types/bun'];

    /**
     * The manager a fallback chose for the deploy under way ({@see RecipeChoiceContext}) when this project has its
     * lockfile, else {@see detectedPackageManager()}.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    public static function detectPackageManager(array $files, array $package = []): string
    {
        $chosen = self::chosenForThisDeploy();

        return $chosen !== null && in_array($chosen, self::lockfileManagers($files), true)
            ? $chosen
            : self::detectedPackageManager($files, $package);
    }

    /**
     * Every manager the project has a lockfile for, in the order detection reads them.
     *
     * @param  array<string, true>  $files
     * @return list<string>
     */
    public static function lockfileManagers(array $files): array
    {
        $managers = [];
        if (isset($files['bun.lock']) || isset($files['bun.lockb'])) {
            $managers[] = 'bun';
        }
        if (isset($files['pnpm-lock.yaml'])) {
            $managers[] = 'pnpm';
        }
        if (isset($files['yarn.lock'])) {
            $managers[] = 'yarn';
        }
        if (self::hasNpmLockfile($files)) {
            $managers[] = 'npm';
        }

        return $managers;
    }

    /** Unbound outside the application, as in a plain unit test: detection alone decides there. */
    private static function chosenForThisDeploy(): ?string
    {
        $container = Container::getInstance();

        return $container->bound(RecipeChoiceContext::class)
            ? $container->make(RecipeChoiceContext::class)->packageManager()
            : null;
    }

    /**
     * The lockfile's manager (bun, pnpm, yarn, npm, in that order), then package.json's `packageManager`,
     * then a pnpm-workspace.yaml, then a project that asks for Bun, then npm. A Bun lockfile beside
     * package-lock.json is npm's unless the project asks for Bun.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    public static function detectedPackageManager(array $files, array $package = []): string
    {
        if (isset($files['bun.lock']) || isset($files['bun.lockb'])) {
            return self::hasNpmLockfile($files) && ! self::asksForBun($package) ? 'npm' : 'bun';
        }
        if (isset($files['pnpm-lock.yaml'])) {
            return 'pnpm';
        }
        if (isset($files['yarn.lock'])) {
            return 'yarn';
        }
        if (isset($files['package-lock.json']) || isset($files['npm-shrinkwrap.json'])) {
            return 'npm';
        }

        $field = $package['packageManager'] ?? '';
        if (is_string($field) && $field !== '') {
            if (str_starts_with($field, 'pnpm')) {
                return 'pnpm';
            }
            if (str_starts_with($field, 'yarn')) {
                return 'yarn';
            }
            if (str_starts_with($field, 'bun')) {
                return 'bun';
            }
        }

        // Only pnpm reads a pnpm-workspace.yaml; a repository that gitignores its lockfiles still commits one,
        // and npm's strict peer resolution fails on its workspaces.
        if (isset($files['pnpm-workspace.yaml'])) {
            return 'pnpm';
        }

        // A Bun project that gitignores bun.lock: npm refuses the peer ranges bun accepts (ERESOLVE).
        if (self::asksForBun($package)) {
            return 'bun';
        }

        return 'npm';
    }

    /**
     * Both a Bun lockfile and package-lock.json, and nothing that asks for Bun: a template's leftover
     * Bun lockfile.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    public static function prefersNpmOverBunLockfile(array $files, array $package = []): bool
    {
        return (isset($files['bun.lock']) || isset($files['bun.lockb']))
            && self::detectedPackageManager($files, $package) === 'npm';
    }

    /** @param  array<string, true>  $files */
    private static function hasNpmLockfile(array $files): bool
    {
        return isset($files['package-lock.json']) || isset($files['npm-shrinkwrap.json']);
    }

    /**
     * `packageManager: bun@…`, `engines.bun`, Bun's type packages, or a script that runs `bun`/`bunx`.
     *
     * @param  array<string, mixed>  $package
     */
    private static function asksForBun(array $package): bool
    {
        $field = $package['packageManager'] ?? '';
        if (is_string($field) && str_starts_with($field, 'bun')) {
            return true;
        }
        if (is_array($package['engines'] ?? null) && isset($package['engines']['bun'])) {
            return true;
        }

        return self::declaresBunTypes($package) || self::scriptRunsBun($package);
    }

    /** @param  array<string, mixed>  $package */
    private static function declaresBunTypes(array $package): bool
    {
        foreach (['dependencies', 'devDependencies'] as $section) {
            $deps = $package[$section] ?? null;
            if (is_array($deps) && array_intersect(self::BUN_TYPE_PACKAGES, array_keys($deps)) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $package */
    private static function scriptRunsBun(array $package): bool
    {
        $scripts = $package['scripts'] ?? null;
        foreach (is_array($scripts) ? $scripts : [] as $script) {
            if (is_string($script) && preg_match('/(^|[\s;&|(])bunx?(\s|$)/', $script) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Each manager's spelling of a script: `yarn <script>`, `pnpm run <script>`, `bun run <script>`. */
    public static function scriptCommand(string $packageManager, string $script): string
    {
        if ($packageManager === 'yarn') {
            return 'yarn '.$script;
        }
        if ($packageManager === 'pnpm') {
            return $script === 'start' ? 'pnpm start' : 'pnpm run '.$script;
        }
        if ($packageManager === 'bun') {
            return 'bun run '.$script;
        }

        return $script === 'start' ? 'npm start' : 'npm run '.$script;
    }

    /**
     * $script in every workspace that defines it, from the workspace root.
     * npm and Yarn 1 share the `workspaces` field npm reads.
     */
    public static function workspacesScriptCommand(string $packageManager, string $script): string
    {
        return match ($packageManager) {
            'pnpm' => 'pnpm -r --if-present run '.$script,
            'bun' => "bun run --filter '*' ".$script,
            default => 'npm run '.$script.' --workspaces --if-present',
        };
    }

    /**
     * {@see workspacesScriptCommand()} without the $skipped members: pnpm filters them out by name, npm (Yarn 1 too) and
     * Bun run it in each of the $kept member directories instead, or in none.
     *
     * @param  list<string>  $kept  member directories
     * @param  list<string>  $skipped  member package names
     */
    public static function workspacesScriptCommandWithout(string $packageManager, string $script, array $kept, array $skipped): string
    {
        if ($skipped === []) {
            return self::workspacesScriptCommand($packageManager, $script);
        }
        if ($packageManager === 'pnpm') {
            return 'pnpm -r --if-present '.self::flags('--filter ', array_map(static fn (string $name): string => '!'.$name, $skipped)).' run '.$script;
        }
        if ($kept === []) {
            return 'true';
        }

        return $packageManager === 'bun'
            ? 'bun run '.self::flags('--filter ', array_map(static fn (string $dir): string => './'.$dir, $kept)).' '.$script
            : 'npm run '.$script.' --if-present '.self::flags('--workspace=', $kept);
    }

    /** @param  list<string>  $values */
    private static function flags(string $flag, array $values): string
    {
        return implode(' ', array_map(static fn (string $value): string => $flag.escapeshellarg($value), $values));
    }

    /**
     * The lockfile this manager reads, or null when the project ships none.
     * `bun.lock` outranks `bun.lockb`; `package-lock.json` outranks `npm-shrinkwrap.json`.
     *
     * @param  array<string, true>  $files
     */
    public static function lockfileName(string $packageManager, array $files): ?string
    {
        if ($packageManager === 'bun') {
            if (isset($files['bun.lock'])) {
                return 'bun.lock';
            }
            if (isset($files['bun.lockb'])) {
                return 'bun.lockb';
            }

            return null;
        }
        if ($packageManager === 'pnpm') {
            return isset($files['pnpm-lock.yaml']) ? 'pnpm-lock.yaml' : null;
        }
        if ($packageManager === 'yarn') {
            return isset($files['yarn.lock']) ? 'yarn.lock' : null;
        }
        if (isset($files['package-lock.json'])) {
            return 'package-lock.json';
        }
        if (isset($files['npm-shrinkwrap.json'])) {
            return 'npm-shrinkwrap.json';
        }

        return null;
    }

    /** `yarn`, told to skip a release path the checkout's Yarn config names but no build can reach ({@see YarnPath}). */
    private static function yarnFor(?string $projectDir): string
    {
        return $projectDir !== null && YarnPath::unusableIn($projectDir) !== null
            ? YarnPath::IGNORE_ENV.'=1 yarn'
            : 'yarn';
    }

    /** Leads an install: git hooks off, which fail without .git, and CI on, which skips interactive postinstall prompts. */
    public const CI_INSTALL_ENV = 'HUSKY=0 LEFTHOOK=0 CI=1 ';

    /**
     * Installs corepack on Node 25+, which does not bundle it.
     * Its own `sh -c`, so the `||` cannot swallow a failure earlier in an `&&` chain.
     */
    public const ENSURE_COREPACK = "sh -c 'command -v corepack >/dev/null 2>&1 || npm install -g corepack'";

    /**
     * `bun install`, never frozen: older Bun lockfiles disagree with oven/bun:1. pnpm and yarn through corepack,
     * frozen with a lockfile; `npm ci` with a lockfile, `npm install` without.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    public static function installCommand(
        string $pm,
        array $files,
        array $package = [],
        ?string $projectDir = null
    ): string {
        $lock = self::lockfileName($pm, $files);
        if ($pm === 'bun') {
            return self::withCiInstallEnv('bun install');
        }
        if ($pm === 'pnpm') {
            return self::withCiInstallEnv(self::pnpmInstallCommand($lock !== null, $package, $projectDir));
        }
        if ($pm === 'yarn') {
            $flags = $lock !== null
                ? self::yarnLockfileFlag($files, $package, $projectDir)
                : '';
            $flags = trim($flags.' '.self::yarnEnginesFlag($files, $package, $projectDir));

            return self::withCiInstallEnv(
                self::ENSURE_COREPACK.' && corepack enable && '.self::yarnFor($projectDir).' install'.($flags === '' ? '' : ' '.$flags)
            );
        }

        return self::withCiInstallEnv(
            $lock !== null
                ? 'npm ci --no-audit --no-fund'
                : 'npm install --no-audit --no-fund'
        );
    }

    /**
     * Quiets husky / lefthook hooks, which fail without .git; CI=1 skips interactive postinstall prompts.
     * Idempotent: a command already carrying HUSKY=0 is returned unchanged.
     */
    public static function withCiInstallEnv(string $command): string
    {
        $command = trim($command);
        if ($command === '' || preg_match('/\bHUSKY=0\b/', $command) === 1) {
            return $command;
        }

        return self::CI_INSTALL_ENV.$command;
    }

    /**
     * A root lifecycle script that cannot run at all: nothing is left once its git-hook installers are cut
     * out (no .git in a build), or the remainder runs a repository file while the source is absent
     * (`$sourcePresent`).
     */
    public static function isGitHookInstallerScript(string $script, bool $sourcePresent = false): bool
    {
        return trim($script) !== '' && self::stripGitHookInstallerScript($script, $sourcePresent) === null;
    }

    /** The `&&`, `;` and newline boundaries of a script body; a `||` segment stays whole. */
    private const SCRIPT_SEPARATORS = '/\s*(?:&&|;|\n)\s*/';

    /**
     * The script with its git-hook installers cut out, or null when nothing runnable is left. Only the hook
     * commands go: `prisma generate && npx simple-git-hooks` keeps `prisma generate`.
     */
    public static function stripGitHookInstallerScript(string $script, bool $sourcePresent = false): ?string
    {
        $script = trim($script);
        if ($script === '') {
            return null;
        }

        $kept = [];
        foreach (preg_split(self::SCRIPT_SEPARATORS, $script) ?: [] as $part) {
            $part = trim($part);
            if ($part === '' || self::referencesGitHookTool($part)) {
                continue;
            }
            $kept[] = $part;
        }
        if ($kept === []) {
            return null;
        }

        $remaining = implode(' && ', $kept);

        return ! $sourcePresent && self::referencesLocalScript($remaining) ? null : $remaining;
    }

    /**
     * A hook tool by name, or the same wiring written out: `core.hooksPath`, a `.githooks` directory, or a
     * repository script named for git hooks. Shared by PHP and the strip command so both cut the same segments.
     */
    private const GIT_HOOK_SCRIPT = '\b(?:husky|lefthook|simple-git-hooks|yorkie|pre-commit|core\.hooksPath)\b'
        .'|(?:^|[^a-z0-9])git[-_.]?hooks?\b';

    private static function referencesGitHookTool(string $script): bool
    {
        $script = trim($script);
        if ($script === '') {
            return false;
        }

        return preg_match('/'.self::GIT_HOOK_SCRIPT.'/i', $script) === 1;
    }

    /**
     * A lifecycle script running a repository file, which the manifests-first layer has not copied yet.
     * Paths under `node_modules/` and inline `node -e '…'` do not count.
     */
    public static function referencesLocalScript(string $script): bool
    {
        $script = trim($script);
        if ($script === '') {
            return false;
        }

        $pattern = '#(?:^|[\s;&|(])(?:node|bash|sh|zsh|dash|bun|deno|ts-node|tsx)\s+'
            .'(?:\./)?((?:[\w.-]+/)*[\w.-]+\.(?:cjs|mjs|js|ts|sh))\b#i';

        if (preg_match_all($pattern, $script, $matches) === 0) {
            return false;
        }

        foreach ($matches[1] as $path) {
            if (! str_starts_with(strtolower($path), 'node_modules/')) {
                return true;
            }
        }

        return false;
    }

    /** Root scripts npm, pnpm, Yarn and bun run during a plain install. */
    public const INSTALL_LIFECYCLE_SCRIPTS = ['preinstall', 'install', 'postinstall', 'prepare'];

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    public static function stripGitHookInstallerScripts(array $package, bool $sourcePresent = false): array
    {
        if (! isset($package['scripts']) || ! is_array($package['scripts'])) {
            return $package;
        }
        foreach (self::INSTALL_LIFECYCLE_SCRIPTS as $name) {
            $script = $package['scripts'][$name] ?? null;
            if (! is_string($script)) {
                continue;
            }
            $remaining = self::stripGitHookInstallerScript($script, $sourcePresent);
            if ($remaining === null) {
                unset($package['scripts'][$name]);
            } elseif ($remaining !== trim($script)) {
                $package['scripts'][$name] = $remaining;
            }
        }

        return $package;
    }

    /** Seconds before the strip script is killed; `bun -e` can hang on it. */
    private const STRIP_TIMEOUT_SECONDS = 30;

    /**
     * Writes package.json only when a script changes, leaving a bind-mounted checkout untouched otherwise.
     * Bounded and allowed to fail: a hanging RUN pins a core, while a failed `husky install` is visible.
     * This is {@see stripGitHookInstallerScript()} in the image, so both must cut the same segments.
     */
    public static function dockerfileStripGitHookScriptsCommand(string $pm, bool $sourcePresent = false): string
    {
        $localRule = self::localScriptRule($sourcePresent);
        $localTest = $sourcePresent ? '' : '||localHit(rest)';

        $js = 'const fs=require("fs");'
            .'const p=JSON.parse(fs.readFileSync("package.json","utf8"));'
            .'if(!p.scripts)process.exit(0);'
            .'const re=/'.self::GIT_HOOK_SCRIPT.'/i;'
            .$localRule
            .'const cut=s=>s.split(/\\s*(?:&&|;|\\n)\\s*/).map(v=>v.trim()).filter(v=>v!==""&&!re.test(v)).join(" && ");'
            .'let removed=false;'
            .'for(const k of["preinstall","install","postinstall","prepare"]){'
            .'const s=p.scripts[k];'
            .'if(typeof s!=="string")continue;'
            .'const rest=cut(s);'
            .'if(rest===""'.$localTest.'){delete p.scripts[k];removed=true;continue;}'
            .'if(rest!==s.trim()){p.scripts[k]=rest;removed=true;}'
            .'}'
            .'if(removed)fs.writeFileSync("package.json",JSON.stringify(p));';

        $runner = $pm === 'bun' ? 'bun' : 'node';

        return 'timeout '.self::STRIP_TIMEOUT_SECONDS.' '
            .$runner.' -e '."'".$js."'"
            .' || true';
    }

    /**
     * The repository-file matcher, only where the file is absent. It checks every match, so
     * `node node_modules/foo/build.js && node scripts/y.js` is still caught.
     */
    private static function localScriptRule(bool $sourcePresent): string
    {
        return $sourcePresent
            ? ''
            : 'const local=/(?:^|[\\s;&|(])(?:node|bash|sh|zsh|dash|bun|deno|ts-node|tsx)\\s+(?:\\.\\/)?((?:[\\w.-]+\\/)*[\\w.-]+\\.(?:cjs|mjs|js|ts|sh))\\b/gi;'
                .'const localHit=s=>{local.lastIndex=0;let m;'
                .'while((m=local.exec(s))!==null){'
                .'if(m[1].toLowerCase().indexOf("node_modules/")!==0)return true;}'
                .'return false;};';
    }

    /**
     * npm/bun/pnpm workspace root: install needs every package.json, not only the root manifest.
     *
     * @param  array<string, mixed>  $package
     * @param  array<string, true>  $files
     */
    public static function isJsWorkspace(array $package, array $files = []): bool
    {
        $workspaces = $package['workspaces'] ?? null;
        if (is_array($workspaces) && $workspaces !== []) {
            return true;
        }
        if (is_string($workspaces) && trim($workspaces) !== '') {
            return true;
        }

        return isset($files['pnpm-workspace.yaml']);
    }

    /**
     * A package manager reading `.patch` files from the repository during the install itself: bun's and
     * pnpm's `patchedDependencies`, and Yarn's `patch:` protocol. Each names a file in the tree, so an
     * install from the manifests alone fails with "patch file not found".
     *
     * @param  array<string, mixed>  $package
     */
    public static function declaresPatchedDependencies(array $package): bool
    {
        foreach ([$package['patchedDependencies'] ?? null, $package['pnpm']['patchedDependencies'] ?? null] as $declared) {
            if (is_array($declared) && $declared !== []) {
                return true;
            }
        }

        foreach (self::DEPENDENCY_FIELDS as $field) {
            $specs = $package[$field] ?? null;
            if (! is_array($specs)) {
                continue;
            }
            foreach ($specs as $spec) {
                if (is_string($spec) && str_starts_with($spec, 'patch:')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Dependency fields a manager resolves while installing.
     */
    private const DEPENDENCY_FIELDS = [
        'dependencies',
        'devDependencies',
        'optionalDependencies',
        'resolutions',
        'overrides',
    ];

    /**
     * Specifier prefixes that name a path in the repository instead of a registry entry: npm and bun's
     * `file:`, pnpm's `link:`, Yarn Berry's `portal:`.
     */
    private const LOCAL_DEPENDENCY_PREFIXES = ['file:', 'link:', 'portal:'];

    /**
     * A dependency that is a path in the repository rather than a registry entry (a vendored tarball or a
     * sibling directory). The install reads it, so an install from the manifests alone fails with ENOENT.
     *
     * @param  array<string, mixed>  $package
     */
    public static function declaresLocalDependencies(array $package): bool
    {
        $sections = [$package];
        if (isset($package['pnpm']) && is_array($package['pnpm'])) {
            $sections[] = $package['pnpm'];
        }

        foreach ($sections as $section) {
            foreach (self::DEPENDENCY_FIELDS as $field) {
                $specs = $section[$field] ?? null;
                if (! is_array($specs)) {
                    continue;
                }
                foreach ($specs as $spec) {
                    if (is_string($spec) && self::isLocalDependencySpec($spec)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * `file:`/`link:`/`portal:`, or a bare relative path npm still accepts (`"./vendor/foo.tgz"`).
     * `workspace:` is left out: a manifest that declares it has workspaces, which already ask for the tree.
     */
    private static function isLocalDependencySpec(string $spec): bool
    {
        $spec = strtolower(trim($spec));
        foreach (self::LOCAL_DEPENDENCY_PREFIXES as $prefix) {
            if (str_starts_with($spec, $prefix)) {
                return true;
            }
        }

        return str_starts_with($spec, './') || str_starts_with($spec, '../') || str_starts_with($spec, '/');
    }

    /**
     * pnpm pinned via corepack, since latest needs Node 22.13; `--dangerously-allow-all-builds` (10.9+) only
     * without a build policy. Never writes pnpm-workspace.yaml: that breaks a single-package repo.
     *
     * @param  array<string, mixed>  $package
     */
    private static function pnpmInstallCommand(
        bool $frozenLockfile,
        array $package,
        ?string $projectDir = null
    ): string {
        $spec = self::corepackPnpmSpec($package, $projectDir);
        $install = $frozenLockfile ? 'pnpm install --frozen-lockfile' : 'pnpm install';
        if (
            self::pnpmSupportsDangerouslyAllowAllBuilds($spec)
            && ! self::pnpmDeclaresBuildPolicy($package, $projectDir, self::pnpmReadsPackageJsonSettings($spec))
        ) {
            $install .= ' --dangerously-allow-all-builds';
        }

        return self::ENSURE_COREPACK.' && corepack enable && corepack prepare '.$spec.' --activate && '.$install;
    }

    /**
     * Every spelling of "this project decided which dependencies may run build scripts", pnpm 10's and 11's.
     *
     * @var list<string>
     */
    private const PNPM_BUILD_POLICY_KEYS = [
        'onlyBuiltDependencies',
        'neverBuiltDependencies',
        'allowBuilds',
        'ignoredBuiltDependencies',
    ];

    /**
     * Whether package.json `pnpm` or pnpm-workspace.yaml sets a build policy, which the flag must not override:
     * pnpm 10 aborts on the conflict. pnpm 11 no longer reads package.json `pnpm` ($readsPackageJson false), so a policy
     * only there is none to it, and without the flag it fails with ERR_PNPM_IGNORED_BUILDS.
     *
     * @param  array<string, mixed>  $package
     */
    private static function pnpmDeclaresBuildPolicy(array $package, ?string $projectDir, bool $readsPackageJson = true): bool
    {
        $pnpm = $readsPackageJson ? ($package['pnpm'] ?? null) : null;
        if (is_array($pnpm)) {
            foreach (self::PNPM_BUILD_POLICY_KEYS as $key) {
                if (isset($pnpm[$key])) {
                    return true;
                }
            }
        }
        if ($projectDir === null) {
            return false;
        }
        $path = rtrim($projectDir, '/').'/pnpm-workspace.yaml';
        if (! is_file($path)) {
            return false;
        }
        $raw = AccountHomeRead::contents($path);
        if (! is_string($raw) || $raw === '') {
            return false;
        }

        $keys = implode('|', self::PNPM_BUILD_POLICY_KEYS);

        return preg_match('/^[ \t]*('.$keys.')[ \t]*:/mi', $raw) === 1;
    }

    /**
     * `--frozen-lockfile` for Yarn 1, `--immutable` for Yarn 2+: each rejects the other's (`YN0050`).
     * With no Berry signal (`packageManager`, `.yarnrc.yml`, the lockfile header) it is Classic.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    private static function yarnLockfileFlag(array $files, array $package, ?string $projectDir): string
    {
        $major = self::yarnMajor($files, $package, $projectDir);

        return $major !== null && $major >= 2 ? '--immutable' : '--frozen-lockfile';
    }

    /**
     * `--ignore-engines` for Classic Yarn, which refuses any package's unmet `engines.node`; nothing for Berry.
     * A null major, no Berry signal, is Classic as in yarnLockfileFlag().
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    private static function yarnEnginesFlag(array $files, array $package, ?string $projectDir): string
    {
        $major = self::yarnMajor($files, $package, $projectDir);

        return $major === null || $major < 2 ? '--ignore-engines' : '';
    }

    /**
     * The Yarn major, or null when nothing in the project says which it is.
     *
     * @param  array<string, true>  $files
     * @param  array<string, mixed>  $package
     */
    private static function yarnMajor(array $files, array $package, ?string $projectDir): ?int
    {
        $field = $package['packageManager'] ?? '';
        if (is_string($field) && preg_match('/^yarn@(\d+)/', $field, $matches) === 1) {
            return (int) $matches[1];
        }

        if (isset($files['.yarnrc.yml'])) {
            return 2;
        }

        if ($projectDir === null) {
            return null;
        }

        $path = rtrim($projectDir, '/').'/yarn.lock';
        if (! is_file($path)) {
            return null;
        }
        $raw = (string) AccountHomeRead::contents($path);
        if (preg_match('/^__metadata:/m', $raw) === 1) {
            return 2;
        }
        if (stripos($raw, '# yarn lockfile v1') !== false) {
            return 1;
        }

        return null;
    }

    /**
     * Whether the install's lifecycle scripts or $build call `php` or `composer`, through
     * the scripts they run and, with $read, the gulpfile or Gruntfile they use and literal workspace members.
     *
     * @param  array<string, mixed>  $package
     * @param  (callable(string): ?string)|null  $read
     */
    public static function scriptsCallPhp(array $package, string $build, ?callable $read = null): bool
    {
        $scripts = is_array($package['scripts'] ?? null) ? $package['scripts'] : [];
        $pending = [$build];
        foreach (['preinstall', 'install', 'postinstall', 'prepare'] as $hook) {
            $pending[] = is_string($scripts[$hook] ?? null) ? $scripts[$hook] : '';
        }
        $visited = '';
        if (self::scriptBodiesMatch($scripts, $pending, $visited, '/(?:^|[\s;&|(])(?:php|composer)(?:\s|$)/')) {
            return true;
        }
        if ($read === null) {
            return false;
        }

        return self::taskRunnerCallsPhp($visited, $read) || self::workspaceMemberCallsPhp($package, $read);
    }

    /**
     * Whether $build calls `bun` or `bunx` itself, or through the scripts it runs: then a Node image, which has
     * no bun, can only fail with `bun: not found`.
     *
     * @param  array<string, mixed>  $package
     */
    public static function scriptsCallBun(array $package, string $build): bool
    {
        $scripts = is_array($package['scripts'] ?? null) ? $package['scripts'] : [];
        $visited = '';

        return self::scriptBodiesMatch($scripts, [$build], $visited, '/(?:^|[\s;&|(])bunx?(?:\s|$)/');
    }

    /**
     * Whether $pattern matches one of the bodies or a script they name with `npm run x` / `yarn x`, with its
     * pre and post scripts.
     *
     * @param  array<string, mixed>  $scripts
     * @param  list<string>  $pending
     */
    private static function scriptBodiesMatch(array $scripts, array $pending, string &$visited, string $pattern): bool
    {
        $seen = [];
        while ($pending !== []) {
            $body = (string) array_shift($pending);
            $visited .= $body."\n";
            if (preg_match($pattern, $body) === 1) {
                return true;
            }
            preg_match_all('/\b(?:(?:npm|pnpm)\s+run(?:-script)?|yarn(?:\s+run)?)\s+([\w:.-]+)/', $body, $m);
            foreach ($m[1] as $name) {
                foreach (["pre{$name}", $name, "post{$name}"] as $script) {
                    if (! isset($seen[$script]) && is_string($scripts[$script] ?? null)) {
                        $seen[$script] = true;
                        $pending[] = $scripts[$script];
                    }
                }
            }
        }

        return false;
    }

    /**
     * A shell command in a string of a visited runner's config, such as a gulp task running `composer`.
     *
     * @param  callable(string): ?string  $read
     */
    private static function taskRunnerCallsPhp(string $visited, callable $read): bool
    {
        foreach (self::TASK_RUNNER_FILES as $runner => $files) {
            if (preg_match('/\b'.$runner.'\b/i', $visited) !== 1) {
                continue;
            }
            foreach ($files as $file) {
                $contents = $read($file);
                if ($contents !== null && preg_match('/[\'"`]\s*(?:php|composer)\s/', $contents) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  callable(string): ?string  $read
     */
    private static function workspaceMemberCallsPhp(array $package, callable $read): bool
    {
        foreach (self::workspaces($package) as $workspace) {
            if (str_contains($workspace, '*')) {
                continue;
            }
            $member = json_decode((string) $read($workspace.'/package.json'), true);
            if (is_array($member) && self::scriptsCallPhp($member, '')) {
                return true;
            }
        }

        return false;
    }

    /** Task runner => the config files it reads from the working directory. */
    private const TASK_RUNNER_FILES = [
        'gulp' => ['gulpfile.js', 'gulpfile.mjs', 'gulpfile.cjs', 'gulpfile.ts', 'gulpfile.babel.js'],
        'grunt' => ['Gruntfile.js', 'Gruntfile.cjs', 'Gruntfile.coffee', 'gruntfile.js'],
    ];

    /**
     * Yarn 2+ on Plug'n'Play, whose install writes no node_modules and deletes any it finds.
     * From file contents, so a caller reading through the account's filesystem can ask.
     *
     * @param  array<string, mixed>  $package
     */
    public static function isYarnPnp(array $package, ?string $yarnrc, ?string $yarnLock): bool
    {
        $field = $package['packageManager'] ?? null;
        if (is_string($field) && $field !== '') {
            if (preg_match('/^yarn@(\d+)/', $field, $m) !== 1 || (int) $m[1] < 2) {
                return false;
            }
        } elseif ($yarnLock === null || ($yarnrc === null && preg_match('/^__metadata:/m', $yarnLock) !== 1)) {
            return false;
        }

        return $yarnrc === null
            || preg_match('/^\s*nodeLinker\s*:\s*[\'"]?(?:node-modules|pnpm)\b/m', $yarnrc) !== 1;
    }

    /**
     * `packageManager`'s pnpm as pinned, else the major {@see PnpmMajor} reads from `engines.pnpm` and the lockfile.
     *
     * @param  array<string, mixed>  $package
     */
    private static function corepackPnpmSpec(array $package, ?string $projectDir): string
    {
        $field = $package['packageManager'] ?? '';
        if (is_string($field) && preg_match('/^pnpm@(\d+(?:\.\d+){0,2})/', $field, $matches) === 1) {
            return 'pnpm@'.$matches[1];
        }

        return 'pnpm@'.PnpmMajor::forProject($package, $projectDir);
    }

    /** pnpm 11 dropped the settings in package.json `pnpm`; they live in pnpm-workspace.yaml. */
    private static function pnpmReadsPackageJsonSettings(string $spec): bool
    {
        return preg_match('/^pnpm@(\d+)/', $spec, $matches) !== 1 || (int) $matches[1] <= 10;
    }

    /** pnpm@10 with no minor resolves to the latest 10.x, which includes 10.9+. */
    private static function pnpmSupportsDangerouslyAllowAllBuilds(string $spec): bool
    {
        if (preg_match('/^pnpm@(\d+)(?:\.(\d+))?/', $spec, $matches) !== 1) {
            return false;
        }
        $major = (int) $matches[1];
        if ($major > 10) {
            return true;
        }
        if ($major < 10) {
            return false;
        }
        if (! isset($matches[2]) || $matches[2] === '') {
            return true;
        }

        return (int) $matches[2] >= 9;
    }

    /**
     * Build/start for a workspace: `<kind>:<slug>`, then the root script (a bare `turbo build` gets `--filter`),
     * else the framework default, run in the workspace, where its binary is installed.
     *
     * @param  array<string, mixed>  $scripts
     * @param  array<string, mixed>  $partial
     */
    public static function resolveLifecycleCommand(
        string $pm,
        array $scripts,
        string $kind,
        array $partial,
        ?string $workspaceBuild = null
    ): string {
        $slug = trim((string) ($partial['workspace_slug'] ?? ''));
        $pkg = trim((string) ($partial['workspace_package'] ?? ''));
        $defaultKey = 'default_'.$kind;

        if ($slug !== '' && self::hasScript($scripts, $kind.':'.$slug)) {
            return self::scriptCommand($pm, $kind.':'.$slug);
        }

        if (self::hasScript($scripts, $kind) && ! self::startsNextDevServer($kind, $scripts, $partial)) {
            $body = trim((string) $scripts[$kind]);
            if (self::turboNeedsPackageFilter($body) && $pkg !== '') {
                return self::turboFilteredCommand($pm, $kind, $pkg, $body);
            }

            return self::scriptCommand($pm, $kind);
        }

        // The repository's task graph, when it is the only thing that builds the workspace packages
        // the app imports (a package-level turbo.json carrying `^build`): the framework default would
        // run without them and die on their first missing `dist/` file.
        if ($kind === 'build' && $workspaceBuild !== null && $workspaceBuild !== '') {
            return $workspaceBuild;
        }

        if (empty($partial[$defaultKey])) {
            return '';
        }

        $relative = trim((string) ($partial['workspace_relative'] ?? ''), '/');

        return $relative === ''
            ? (string) $partial[$defaultKey]
            : self::inWorkspace((string) $partial[$defaultKey], $relative);
    }

    /**
     * A Next.js app whose `start` runs `next dev`, which compiles each page on its first request; the recipe's own
     * `next start` serves the build instead.
     *
     * @param  array<string, mixed>  $scripts
     * @param  array<string, mixed>  $partial
     */
    private static function startsNextDevServer(string $kind, array $scripts, array $partial): bool
    {
        if ($kind !== 'start' || ($partial['strategy'] ?? null) !== Strategies::NEXTJS || empty($partial['default_start'])) {
            return false;
        }
        $script = static fn (string $name): string => is_string($scripts[$name] ?? null) ? trim($scripts[$name]) : '';
        $start = $script('start');

        return ScriptChain::mentions($start, '/\bnext\s+dev\b/', $script)
            && ! ScriptChain::mentions($start, '/\bnext\s+start\b/', $script);
    }

    /** True for `turbo` with no `--filter`/`--scope` of its own. */
    public static function turboNeedsPackageFilter(string $scriptBody): bool
    {
        if (preg_match('/\bturbo\b/', $scriptBody) !== 1) {
            return false;
        }
        if (preg_match('/--filter(=|\s)/', $scriptBody) === 1) {
            return false;
        }
        if (preg_match('/--scope(=|\s)/', $scriptBody) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Run turbo for one workspace package, keeping a leading `dotenv`/`dotenv -c`
     * wrapper when the original script had one. The command runs in a plain shell, not as a package script, so
     * node_modules/.bin is not on PATH: the wrapper is called by its path there (bounty.new's `dotenv -- turbo build`
     * failed with `sh: 1: dotenv: not found` although dotenv-cli was installed). Not through the runner: `bunx`
     * drops the `--` that ends dotenv's own options, and dotenv then takes turbo's `--filter=` for one of its own.
     */
    public static function turboFilteredCommand(
        string $pm,
        string $kind,
        string $packageName,
        string $originalBody = ''
    ): string {
        $filter = $packageName;
        $turbo = preg_match('/\bturbo\s+run\b/', $originalBody) === 1
            || $kind !== 'build'
            ? 'turbo run '.$kind.' --filter='.$filter.'...'
            : 'turbo build --filter='.$filter.'...';

        $prefix = '';
        if (preg_match('/^(dotenv(?:\s+-c)?(?:\s+--)?)\s+/', trim($originalBody), $m) === 1) {
            $prefix = self::LOCAL_BIN.$m[1].' ';
        }

        return $prefix.self::execRunner($pm).$turbo;
    }

    /**
     * One workspace package built through the repository's turbo task graph: its own `build` task, plus
     * whatever that task declares it depends on (`^build`, generators); turbo orders them, a bare
     * `next build` cannot.
     */
    public static function turboWorkspaceBuild(string $pm, string $filter): string
    {
        return self::execRunner($pm).'turbo run build --filter='.escapeshellarg($filter);
    }

    /** Where an install links the project's own binaries, relative to the package it ran in. */
    private const LOCAL_BIN = 'node_modules/.bin/';

    /** The way each manager runs a binary from the project's own node_modules/.bin. */
    private static function execRunner(string $pm): string
    {
        return match ($pm) {
            'bun' => 'bunx ',
            'pnpm' => 'pnpm exec ',
            'yarn' => 'yarn exec ',
            default => 'npx ',
        };
    }

    /**
     * The files a package.json says its build writes: `main`, `module`, `browser` and every target in
     * `exports`. Only paths inside the package, without the leading `./`, and never a glob.
     *
     * A workspace dependency whose declared files are all absent has not been built in this checkout.
     *
     * @param  array<string, mixed>  $package
     * @return list<string>
     */
    public static function builtEntryFiles(array $package): array
    {
        $declared = [];
        foreach (['main', 'module', 'browser'] as $key) {
            if (isset($package[$key]) && is_string($package[$key])) {
                $declared[] = $package[$key];
            }
        }
        if (is_array($package['exports'] ?? null)) {
            self::collectExportTargets($package['exports'], $declared);
        }

        $paths = [];
        foreach ($declared as $entry) {
            $path = trim($entry);
            if (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }
            if ($path === '' || str_contains($path, '*')
                || str_starts_with($path, '/')
                || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1
                || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
                continue;
            }
            $paths[$path] = true;
        }

        return array_keys($paths);
    }

    /** @param  list<string>  $out */
    private static function collectExportTargets(mixed $node, array &$out): void
    {
        if (is_string($node)) {
            $out[] = $node;

            return;
        }
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $child) {
            self::collectExportTargets($child, $out);
        }
    }

    /**
     * A script counts only when it is a non-empty string.
     *
     * @param  array<string, mixed>  $scripts
     */
    public static function hasScript(array $scripts, string $name): bool
    {
        return isset($scripts[$name]) && is_string($scripts[$name]) && trim($scripts[$name]) !== '';
    }

    /**
     * The workspace paths a root package.json declares, as a list or under `packages`, globs as written.
     * Only paths inside the repository (absolute checked before trimming): a shell command runs in them.
     *
     * @param  array<string, mixed>  $package
     * @return list<string>
     */
    public static function workspaces(array $package): array
    {
        $workspaces = $package['workspaces'] ?? null;
        if (is_array($workspaces) && array_key_exists('packages', $workspaces)) {
            $workspaces = $workspaces['packages'];
        }
        if (! is_array($workspaces)) {
            return [];
        }

        $paths = [];
        foreach ($workspaces as $workspace) {
            if (! is_string($workspace)) {
                continue;
            }
            if (str_starts_with(trim($workspace), '/')) {
                continue;
            }
            $path = trim($workspace, " 	

\0\x0B/");
            if ($path === '' || $path === '.' || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
                continue;
            }
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * Where the frontend build runs: the root `build` script, else the first declared workspace with one
     * else null; `workspace` is '' for the root.
     *
     * @param  array<string, mixed>  $package  the root package.json, decoded
     * @param  callable(string): ?array<string, mixed>  $packageAt  workspace path => its package.json, or null
     * @return array{workspace: string, script: string}|null
     */
    public static function buildTarget(array $package, callable $packageAt): ?array
    {
        $scripts = $package['scripts'] ?? null;
        if (is_array($scripts) && self::hasScript($scripts, 'build')) {
            return ['workspace' => '', 'script' => 'build'];
        }

        foreach (self::workspaces($package) as $workspace) {
            $workspacePackage = $packageAt($workspace);
            $workspaceScripts = is_array($workspacePackage) ? ($workspacePackage['scripts'] ?? null) : null;
            if (! is_array($workspaceScripts) || ! self::hasScript($workspaceScripts, 'build')) {
                continue;
            }

            return ['workspace' => $workspace, 'script' => 'build'];
        }

        return null;
    }

    /**
     * A command run in a workspace by `cd`, since every manager spells the filter differently.
     * Escaped, because the path comes out of a customer repository.
     */
    public static function inWorkspace(string $command, string $workspace): string
    {
        return 'cd '.escapeshellarg($workspace).' && '.$command;
    }
}
