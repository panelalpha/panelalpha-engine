<?php

namespace App\Lib\Deploy\Checkout;

use App\Lib\Deploy\Platform\AppConfig\PaemdPage;
use App\Lib\Deploy\Platform\Dockerfile\BuildContextIgnore;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Deploy\Platform\DockerfileBuilder;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\SpaApiServe;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\StageScript;

/**
 * The names the engine reserves inside a checkout for its own files (ADR-0001). Files it writes only when
 * missing (`.env`, `.dockerignore`, a placeholder page) are not reserved: the client may own them.
 */
final class EngineArtifacts
{
    /** The compose file the engine runs. */
    public const RUN_COMPOSE = 'docker-compose.panelalpha.yml';

    /**
     * The run file inlines env_vars, database passwords and PA_INSTANCE_SECRET,
     * and ~/project is traversable by every uid on the host.
     */
    public const RUN_COMPOSE_MODE = '600';

    /** An app config's compose file in `override` mode, layered over the run file. */
    public const RUN_COMPOSE_OVERRIDE = 'docker-compose.panelalpha.override.yml';

    /**
     * The repository's own `docker-compose.override.yml` with its escapes
     * removed, layered in its place.
     */
    public const RUN_CLIENT_OVERRIDE = 'docker-compose.panelalpha.client-override.yml';

    /** An app config's compose file in `replace` mode, read ahead of the repository's. */
    public const APP_CONFIG_COMPOSE = 'docker-compose.panelalpha.app-config.yml';

    /** `env_vars` when the repository tracks `.env`. */
    public const ENV_OVERRIDES = '.env.panelalpha';

    /** The base `.env` the project shipped, before `env_vars` were merged. */
    public const ENV_DEFAULT = '.env.default';

    /**
     * A tracked `.env` with the lines Compose refuses commented out, read by Compose in its place; the committed
     * file stays as it is.
     */
    public const ENV_COMPOSE = '.env.panelalpha-compose';

    /** passwd/group with the account uid, mounted over a PHP base image's own. */
    public const RUN_PASSWD = 'panelalpha.passwd';

    public const RUN_GROUP = 'panelalpha.group';

    public const RAILS_HOST_INITIALIZER = 'config/initializers/zz_panelalpha_hosts.rb';

    /** Suffix the previous engine moved a shadowing compose file to; kept only for the migration to undo. */
    public const LEGACY_STASH_SUFFIX = '.panelalpha-local';

    /**
     * Anchored gitignore patterns for every reserved name, including ones a
     * later engine starts writing, so they are excluded the moment they appear.
     *
     * @return list<string>
     */
    public static function reservedPatterns(): array
    {
        return array_map(CheckoutExclude::anchoredPath(...), self::reservedNames());
    }

    /**
     * The same names as plain paths, for a caller that compares a bind source rather than a gitignore pattern.
     *
     * @return list<string>
     */
    public static function reservedNames(): array
    {
        return [
            DockerfileBuilder::FILENAME,
            BuildContextIgnore::pathFor(DockerfileBuilder::FILENAME),
            NginxConfig::FILENAME,
            StandaloneNodeServe::FILENAME,
            SpaApiServe::FILENAME,
            StageScript::FILENAME,
            PaemdPage::SETUP_SCRIPT,
            PaemdPage::APP_SCRIPT,
            PhpHostBuild::RUNTIME_MANIFEST_FILE,
            PhpHostBuild::RUNTIME_LOCK_FILE,
            self::ENV_DEFAULT,
            self::ENV_OVERRIDES,
            self::ENV_COMPOSE,
            self::RUN_COMPOSE,
            self::RUN_COMPOSE_OVERRIDE,
            self::RUN_CLIENT_OVERRIDE,
            self::APP_CONFIG_COMPOSE,
            self::RUN_PASSWD,
            self::RUN_GROUP,
            self::RAILS_HOST_INITIALIZER,
        ];
    }
}
