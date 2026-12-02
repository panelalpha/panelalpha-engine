<?php

namespace App\Lib\Project\Image;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Dind\RegistryAuth;
use App\Lib\Deploy\Registry\RegistryClient;
use App\Lib\Deploy\Registry\RegistryCredential;
use App\Lib\Project\Create\SourceSpec;
use App\Lib\Vault\RequestVault;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * An image source made ready before anything is provisioned or replaced: its registry login read from the request
 * (or the project's own), the registry asked, and the port and volumes filled in from the image. The login is then
 * stored as the project's `registry-auth`, which every pull reads.
 */
class ImageSourcePreparation
{
    /** The vault types a registry token may come from: a GitHub token pulls from ghcr.io as well. */
    public const TOKEN_VAULT_TYPES = ['registry_token', 'git_token'];

    public function __construct(private readonly RegistryClient $registry) {}

    /**
     * @param  ?RegistryAuth  $existing  the project's logins, for a source change that sends none
     * @return array{0: ImageSource, 1: ?RegistryCredential}
     *
     * @throws ProblemException|ValidationException
     */
    public function prepare(SourceSpec $spec, string $project, bool $worker, ?RegistryAuth $existing = null): array
    {
        $source = ImageSource::fromSpec($spec);
        $login = $this->login($spec, $source, $project, $existing);
        $lookup = $this->registry->lookup($source->reference(), $login);

        return [ImageSourceProbe::completed($source, $lookup, $worker, $login !== null), $login];
    }

    public function storeLogin(User $user, ImageSource $source, ?RegistryCredential $login): void
    {
        if ($login === null) {
            return;
        }
        $logins = RegistryAuth::fromStored($user->getRegistryAuth())
            ->withLogin($source->reference()->registry, $login->username, $login->token);
        $user->setDetails(['registry_auth' => $logins->stored()]);
        $user->save();
    }

    /** @throws ValidationException */
    private function login(SourceSpec $spec, ImageSource $source, string $project, ?RegistryAuth $existing): ?RegistryCredential
    {
        $token = $spec->token();
        if ($token !== null && $source->username !== null) {
            $secret = (string) RequestVault::resolve('source.auth.token', $token, $project, self::TOKEN_VAULT_TYPES);

            return new RegistryCredential($source->username, $secret);
        }
        $stored = $existing?->loginFor($source->reference()->registry);

        return $stored !== null ? new RegistryCredential($stored['username'], $stored['token']) : null;
    }
}
