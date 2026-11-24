<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use App\Lib\Domains\DomainPlan;
use App\Lib\Project\NewProjectInput;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Creates a classic project on the kept domain with no tunnel, on a named or allocated panelalpha.online label with
 * tunnel=panelalpha, which DomainAllocator picks when no domain is named. Deploy runs in-process so create_project finishes only after the container is ready.
 */
final class ApiMigrationProjectCreator implements MigrationProjectCreator
{
    public function __construct(
        private ?ProjectDeployer $deployer = null,
    ) {
        $this->deployer ??= new ControllerProjectDeployer;
    }

    public function create(string $username, ?string $domain = null): string
    {
        try {
            $user = $this->deployer->deploy(NewProjectInput::fromArray(self::input($username, $domain)));
        } catch (ValidationException $e) {
            throw new RuntimeException(self::validationMessage($e), 0, $e);
        }

        $domain = is_string($user->domain) ? $user->domain : '';
        if ($domain === '') {
            throw new RuntimeException(
                "Project '{$username}' was created but no domain was assigned."
            );
        }

        return $domain;
    }

    /**
     * @return array<string, string>
     */
    private static function input(string $username, ?string $domain): array
    {
        if ($domain === null) {
            return ['username' => $username, 'tunnel' => DomainPlan::TUNNEL_PANELALPHA];
        }

        return ['username' => $username, 'domain' => $domain, 'tunnel' => self::tunnelServing($domain)];
    }

    /** A panelalpha.online name answers only through the engine's tunnel, as a create naming one gets it. */
    private static function tunnelServing(string $domain): string
    {
        return DomainPlan::onlineLabel($domain) !== null ? DomainPlan::TUNNEL_PANELALPHA : DomainPlan::TUNNEL_NONE;
    }

    private static function validationMessage(ValidationException $e): string
    {
        $messages = $e->errors();
        foreach ($messages as $fieldMessages) {
            foreach ($fieldMessages as $message) {
                if (is_string($message) && $message !== '') {
                    return $message;
                }
            }
        }

        $fallback = $e->getMessage();

        return $fallback !== '' ? $fallback : 'Project creation failed validation.';
    }
}
