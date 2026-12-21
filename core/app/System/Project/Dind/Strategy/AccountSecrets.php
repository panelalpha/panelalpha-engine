<?php

namespace App\System\Project\Dind\Strategy;

use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\System\Project\Dind as DindProject;

/**
 * Secrets a generated deploy needs that nobody supplied, derived from the engine app key rather than random: stable,
 * so a rebuild neither logs sessions out nor locks the app out of its database, and not guessable from the username.
 * A project created with a salt ({@see self::SALT_DETAIL}) derives them from it too, so a project that takes a deleted
 * project's name does not get the deleted one's; a project created without one derives them from its name alone.
 */
class AccountSecrets
{
    public const SECRET_KEY_BASE = 'rails-secret-key-base';

    public const INSTANCE_SECRET = 'instance-secret';

    /** The project's detail holding the random salt it was created with. */
    public const SALT_DETAIL = 'secrets_salt';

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
        $project = $this->dind->userModel();

        return self::ofAccount((string) $project->username, $project->getDetails(), $purpose);
    }

    /**
     * @param  array<string, mixed>  $details  the project's details, which hold its salt when it was created with one
     */
    public static function ofAccount(string $username, array $details, string $purpose): string
    {
        $salt = self::saltIn($details);
        $subject = $salt === null ? $purpose.':'.$username : $purpose.':'.$username.':'.$salt;

        return hash_hmac('sha256', $subject, (string) config('app.key'));
    }

    /** @param  array<string, mixed>  $details */
    public static function saltIn(array $details): ?string
    {
        $salt = $details[self::SALT_DETAIL] ?? null;

        return is_string($salt) && $salt !== '' ? $salt : null;
    }

    /**
     * The details a project restored from a backup takes for its secrets: the backed-up project's salt, so under that
     * project's name it derives what that project had. A backup without one, taken before projects had salts, gives
     * none under the backed-up name, which derives the old values, and leaves the new project its own under any other.
     *
     * @return array<string, ?string>
     */
    public static function restoredDetails(string $username, string $backedUpName, ?string $backedUpSalt): array
    {
        if ($backedUpSalt !== null) {
            return [self::SALT_DETAIL => $backedUpSalt];
        }

        return $username === $backedUpName ? [self::SALT_DETAIL => null] : [];
    }

    /** @return array<string, string> the details a new project, a copy too, starts with: a salt of its own */
    public static function newProjectDetails(): array
    {
        return [self::SALT_DETAIL => bin2hex(random_bytes(16))];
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
