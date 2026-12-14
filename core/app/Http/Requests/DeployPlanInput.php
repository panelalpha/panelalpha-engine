<?php

namespace App\Http\Requests;

use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\PlatformCommand;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The `stages` field, turned into the plan the deploy will follow. Every endpoint that starts a deploy accepts
 * and rejects it the same way. It is not a validation rule, so the manifest grammar ({@see
 * PlatformCommand::fromArray}) stays the one definition of a legal command.
 *
 * The plan is not stored: it lives in the request-scoped {@see DeployPlanContext}, so a deploy without it gets
 * the platform's defaults back.
 */
final class DeployPlanInput
{
    public const FIELD = 'stages';

    /**
     * @throws ValidationException when the payload is not a plan
     */
    public static function parse(mixed $raw): ?DeployPlan
    {
        try {
            return DeployPlan::fromArray($raw);
        } catch (ManifestException $e) {
            throw ValidationException::withMessages([self::FIELD => $e->getMessage()]);
        }
    }

    /**
     * Read the field off a request and arm the deploy with it, returning the
     * plan for a caller that wants to log or echo it.
     *
     * @throws ValidationException
     */
    public static function arm(Request $request): ?DeployPlan
    {
        $plan = self::parse($request->input(self::FIELD));
        app(DeployPlanContext::class)->set($plan);

        return $plan;
    }
}
