<?php

namespace App\Http;

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CoverageMiddleware;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnsureProjectNotProtected;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Http\Middleware\EnsureSwaggerEnabled;
use App\Http\Middleware\EnsureSystemProjectHidden;
use App\Http\Middleware\EnsureTokenMayUseApi;
use App\Http\Middleware\JsonMiddleware;
use App\Http\Middleware\LogHubCalls;
use App\Http\Middleware\McpAuthMiddleware;
use App\Http\Middleware\PreventRequestsDuringMaintenance;
use App\Http\Middleware\PrivateFileResponses;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RefuseMalformedJson;
use App\Http\Middleware\RefusePathEscapes;
use App\Http\Middleware\ThrottleRequests;
use App\Http\Middleware\TrimStrings;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\ValidateSignature;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        RefusePathEscapes::class,
        // \App\Http\Middleware\TrustHosts::class,
        TrustProxies::class,
        HandleCors::class,
        PreventRequestsDuringMaintenance::class,
        ValidatePostSize::class,
        TrimStrings::class,
        ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
        ],

        'api' => [
            JsonMiddleware::class,
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            SubstituteBindings::class,
            'auth:api',
            // Before the ability check, so refused calls are logged too.
            LogHubCalls::class,
            // Before anything decides on the body: an unreadable one reads as empty.
            RefuseMalformedJson::class,
            // Straight after authentication: who the token is, then what it
            // was issued to do, then whether the project it acts on lets a
            // token touch it at all.
            EnsureTokenMayUseApi::class,
            EnsureSystemProjectHidden::class,
            EnsureProjectNotProtected::class,
            EnsureProjectNotSuspended::class,
            CoverageMiddleware::class,
            PrivateFileResponses::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'auth' => Authenticate::class,
        'auth.basic' => AuthenticateWithBasicAuth::class,
        'auth.session' => AuthenticateSession::class,
        'cache.headers' => SetCacheHeaders::class,
        'can' => Authorize::class,
        'guest' => RedirectIfAuthenticated::class,
        'password.confirm' => RequirePassword::class,
        'signed' => ValidateSignature::class,
        'throttle' => ThrottleRequests::class,
        'verified' => EnsureEmailIsVerified::class,
        'swagger.enabled' => EnsureSwaggerEnabled::class,        'mcp.auth' => McpAuthMiddleware::class,    ];
}
