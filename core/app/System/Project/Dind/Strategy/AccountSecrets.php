<?php

namespace App\System\Project\Dind\Strategy;

use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\System\Project\Dind as DindProject;

/**
 * Secrets a generated deploy needs that nobody supplied, derived from the engine app key rather than random: stable,
 * so a rebuild neither logs sessions out nor locks the app out of its database, and not guessable from the username.
 */
class AccountSecrets
{
    public const SECRET_KEY_BASE = 'rails-secret-key-base';

    public const INSTANCE_SECRET = 'instance-secret';

    private DindProject $dind;

    /** @var array<string, true> generated names this deploy's log has already given */
    private array $announced = [];

    public function __construct(DindProject $dind)
    {
        $this->dind = $dind;
    }

    /**
     * Environment the customer set for this deploy. A key they supplied
     * themselves outranks anything hosting would generate.
     *
     * @return array<string, string>
     */
    public function userEnvVars(): array
    {
        $vars = $this->dind->userModel()->getDetails()['env_vars'] ?? [];

        return is_array($vars) ? $vars : [];
    }

    /**
     * Stable per-account secret: derived from the engine app key so it is not guessable from the username alone,
     * and deterministic so a rebuild does not log every session out.
     */
    public function generatedSecretKeyBase(): string
    {
        return $this->for(self::SECRET_KEY_BASE);
    }

    /**
     * The app's own per-account secret ({@see ComposeEnvironment::INSTANCE_SECRET}),
     * for a recipe to salt what the app would otherwise take from `/app`.
     */
    public function instanceSecret(): string
    {
        return $this->for(self::INSTANCE_SECRET);
    }

    /**
     * @param  string  $purpose  keeps secrets for different uses independent of
     *                           each other, so one leaking does not expose the rest
     */
    public function for(string $purpose): string
    {
        return self::ofAccount($this->dind->userModel()->username, $purpose);
    }

    public static function ofAccount(string $username, string $purpose): string
    {
        return hash_hmac('sha256', $purpose.':'.$username, (string) config('app.key'));
    }

    /**
     * Of these generated names, the ones this deploy's log has not named yet, which then count as named: the run
     * file and .env fill a compose file's `${VAR:?}` with the same value, and one value deserves one log line.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function notYetAnnounced(array $names): array
    {
        $new = array_values(array_filter($names, fn (string $name): bool => ! isset($this->announced[$name])));
        $this->announced += array_fill_keys($new, true);

        return $new;
    }
}
