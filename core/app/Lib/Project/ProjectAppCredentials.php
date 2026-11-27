<?php

namespace App\Lib\Project;

use App\Lib\Deploy\Credentials\AppCredentials;
use App\Lib\Deploy\Credentials\CredentialSpec;
use App\Lib\Deploy\Platform\AppConfig\AppConfigLocator;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Models\User;
use App\System\Project\Dind\Networking;

/**
 * A project's app credentials as GET /projects/{username}/app-credentials answers them. A login stored before its
 * recipe named the app's database volume is judged by the engine's recipe for the repository, so an account deployed
 * before that is not reported a password its app never took.
 */
final class ProjectAppCredentials
{
    /** @return array<string, mixed> */
    public static function reveal(User $user): array
    {
        $stored = $user->getAppCredentials();

        return AppCredentials::reveal(
            $stored,
            $stored === null ? null : Networking::publicUrlOf($user),
            self::shippedSpec($stored, $user->getGitRepo())
        );
    }

    /** @param  ?array<string, mixed>  $stored */
    private static function shippedSpec(?array $stored, ?string $gitRepo): ?CredentialSpec
    {
        if ($stored === null || array_key_exists('database_volume', $stored) || $gitRepo === null) {
            return null;
        }

        return AppConfigLocator::findShipped(new LocalAppConfigSource, $gitRepo)?->credentials();
    }
}
