<?php

namespace App\Providers;

use App\Integrations\GeoLocation\DbIp;
use App\Integrations\GeoLocation\GeoLocation;
use App\Integrations\Statistics\Awstats;
use App\Integrations\Statistics\Statistics;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\DeployHook\CheckoutSync;
use App\Lib\DeployHook\GitCheckoutSync;
use App\Lib\Project\ProvisionEnvironment;
use App\Lib\Project\SystemProvisionEnvironment;
use App\Mcp\LegacyProtocolHeaders;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Support\BooleanWordsValidator;
use App\System;
use App\System\Services\Webserver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory as ValidationFactory;
use InvalidArgumentException;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register()
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // `revoked_at` is ours and Sanctum's validity check knows only
        // `expires_at`; without this a revoked token would keep working
        // against the REST API.
        Sanctum::authenticateAccessTokensUsing(
            static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && ! $token->isRevoked()
        );

        $this->app->bind(ProvisionEnvironment::class, SystemProvisionEnvironment::class);

        $this->app->bind(ValidateMcpHeaders::class, LegacyProtocolHeaders::class);

        $this->callAfterResolving('validator', static function (ValidationFactory $validation): void {
            $validation->resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): BooleanWordsValidator => new BooleanWordsValidator($translator, $data, $rules, $messages, $attributes));
        });

        // One per request, which is one per deploy: the plan a deploy request
        // carried has to be readable from inside the pipeline, and the
        // pipeline builds a fresh project object on every call. See
        // {@see DeployPlanContext}.
        $this->app->singleton(DeployPlanContext::class);

        // The same lifetime for the same reason, one question earlier: not
        // which commands this deploy runs, but which recipe it runs them from.
        $this->app->singleton(RecipeChoiceContext::class);

        // What a queued Hook Delivery does to the checkout. An interface so
        // the code around it can be tested without a Docker daemon.
        $this->app->bind(CheckoutSync::class, GitCheckoutSync::class);

        $this->app->singleton(GeoLocation::class, function (Application $app) {
            $driver = (string) config('geolocation.driver', 'dbip');

            return match ($driver) {
                'dbip' => new DbIp($app->make(System::class)->engineDirPath()),
                default => throw new InvalidArgumentException(
                    "Unknown geolocation driver [{$driver}].",
                ),
            };
        });

        $this->app->singleton(Statistics::class, function (Application $app) {
            $root = $app->make(System::class)->engineDirPath();

            return new Awstats(
                $root.'/awstats-data',
                $root.'/awstats-config',
                $app->make(GeoLocation::class),
            );
        });
    }

    public function boot()
    {
        // WP-CLI arguments and WordPress values are passed through verbatim.
        // An empty one is meaningful (`wp rewrite structure ''` sets plain
        // permalinks, `wp option update blogname ''` clears an option), and so
        // is surrounding whitespace. The global TrimStrings and
        // ConvertEmptyStringsToNull would change both; ConvertEmptyStringsToNull
        // turns '' into null, which the request then rejects as a non-string.
        // MCP tools dispatch in-process and never pass these middleware.
        TrimStrings::skipWhen(static fn (Request $request): bool => self::takesVerbatimWordPressInput($request));
        // A file or folder name may start or end with a space (`x ` next to `x`), and the files routes address it
        // by that name: trimmed, `files/remove?path=x%20` removed `x`. Paths stay as sent, as MCP already has them;
        // an empty one is still null, so `required` refuses it as before.
        TrimStrings::skipWhen(static fn (Request $request): bool => self::takesVerbatimFilePaths($request));
        ConvertEmptyStringsToNull::skipWhen(static fn (Request $request): bool => self::takesVerbatimWordPressInput($request));
        ConvertEmptyStringsToNull::skipWhen(static fn (Request $request): bool => self::writesFileContents($request));
        // A WordPress user's role, login and e-mail are checked as sent: trimmed first, "administrator\0" passed the role
        // grammar as administrator and made one. Empty strings still turn into null, so an empty role is unset.
        TrimStrings::skipWhen(static fn (Request $request): bool => self::writesWordPressUser($request));

        // A queue worker holds the settings table in a static for the life of the
        // process, and an allowance is written by the CLI or the API in another
        // one. Without this, the first apply after an allowance reads a snapshot
        // taken before it and delivers nothing.
        // The same for the webserver the process detected: a PHP webserver switch happens in another process, and a
        // job after it must render for the webserver that now runs.
        Event::listen(JobProcessing::class, static function (): void {
            Setting::clearRuntimeSettings();
            Webserver::forgetDetected();
        });
    }

    /**
     * Raw WP-CLI (`wp/command` and the legacy `wp-cli/command`), and the named
     * operations that write a value: config constants and variables, a new
     * wp-config.php (its database password), options, search-replace. Both
     * prefixes, because routes/api.php registers the project route group under
     * `projects` and `users` alike.
     */
    private static function takesVerbatimWordPressInput(Request $request): bool
    {
        foreach (['projects', 'users'] as $prefix) {
            if ($request->is(
                "api/{$prefix}/*/wp/command",
                "api/{$prefix}/*/wp-cli/command",
                "api/{$prefix}/*/wp/config",
                "api/{$prefix}/*/wp/config/*",
                "api/{$prefix}/*/wp/options/*",
                "api/{$prefix}/*/wp/search-replace",
            )) {
                return true;
            }
        }

        return false;
    }

    /** The files routes (`files/remove`, `files/mv`, `files/chmod`, …), under both prefixes. */
    private static function takesVerbatimFilePaths(Request $request): bool
    {
        return $request->is('api/projects/*/files/*', 'api/users/*/files/*');
    }

    /** `contents: ""` writes an empty file, so it must stay a string; an empty path is still refused. */
    private static function writesFileContents(Request $request): bool
    {
        return $request->is('api/projects/*/files/put-contents', 'api/users/*/files/put-contents');
    }

    /** Creating or updating a WordPress user (`wp/users`, `wp/users/{user}` and below), under both prefixes. */
    private static function writesWordPressUser(Request $request): bool
    {
        return ! $request->isMethodSafe()
            && $request->is('api/projects/*/wp/users', 'api/projects/*/wp/users/*', 'api/users/*/wp/users', 'api/users/*/wp/users/*');
    }
}
