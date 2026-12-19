<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\BackupContainerController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\FirewallController;
use App\Http\Controllers\HttpAcmeChallengeController;
use App\Http\Controllers\HubSsoController;
use App\Http\Controllers\IpController;
use App\Http\Controllers\KeptBackupController;
use App\Http\Controllers\LighthouseController;
use App\Http\Controllers\McpActivityLogController;
use App\Http\Controllers\McpTokenController;
use App\Http\Controllers\ModsecController;
use App\Http\Controllers\PhpController;
use App\Http\Controllers\SecretVaultController;
use App\Http\Controllers\ServerMetricsController;
use App\Http\Controllers\SitePasswordGateController;
use App\Http\Controllers\SourceInspectionController;
use App\Http\Controllers\SourceRefsController;
use App\Http\Controllers\StoredBackupController;
use App\Http\Controllers\SystemApiAccessController;
use App\Http\Controllers\SystemBackupKeyController;
use App\Http\Controllers\SystemBackupSettingsController;
use App\Http\Controllers\SystemBuildCacheController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\SystemEgressController;
use App\Http\Controllers\SystemEngineAddressController;
use App\Http\Controllers\SystemImageController;
use App\Http\Controllers\SystemMailController;
use App\Http\Controllers\SystemMcpScopeController;
use App\Http\Controllers\SystemOverlayController;
use App\Http\Controllers\SystemPanelEditionController;
use App\Http\Controllers\SystemPrewarmController;
use App\Http\Controllers\SystemRecipesController;
use App\Http\Controllers\SystemSitesDbController;
use App\Http\Controllers\SystemTelemetryController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\User\AppCredentialsController;
use App\Http\Controllers\User\AppHealthController;
use App\Http\Controllers\User\AppUserController;
use App\Http\Controllers\User\BackupController;
use App\Http\Controllers\User\BackupScheduleController;
use App\Http\Controllers\User\CdnController;
use App\Http\Controllers\User\ContainerController;
use App\Http\Controllers\User\CronJobController;
use App\Http\Controllers\User\DeployHistoryController;
use App\Http\Controllers\User\DeployHookController;
use App\Http\Controllers\User\DeployLogController;
use App\Http\Controllers\User\Domain\LogFileController;
use App\Http\Controllers\User\DomainController as UserDomainController;
use App\Http\Controllers\User\EnvVarsController;
use App\Http\Controllers\User\FileController;
use App\Http\Controllers\User\FtpAccountController;
use App\Http\Controllers\User\GitController;
use App\Http\Controllers\User\Mysql\DatabaseController;
use App\Http\Controllers\User\Mysql\PrivilegesController;
use App\Http\Controllers\User\Mysql\UserController as MysqlUserController;
use App\Http\Controllers\User\MysqlController;
use App\Http\Controllers\User\Pgsql\DatabaseController as PgsqlDatabaseController;
use App\Http\Controllers\User\Pgsql\PrivilegesController as PgsqlPrivilegesController;
use App\Http\Controllers\User\Pgsql\UserController as PgsqlUserController;
use App\Http\Controllers\User\PgsqlController;
use App\Http\Controllers\User\PhpController as UserPhpController;
use App\Http\Controllers\User\ProjectIpAccessController;
use App\Http\Controllers\User\ProjectMaintenanceController;
use App\Http\Controllers\User\ProjectMetricsController;
use App\Http\Controllers\User\ProjectOverlayController;
use App\Http\Controllers\User\ProjectPasswordController;
use App\Http\Controllers\User\ProjectSettingController;
use App\Http\Controllers\User\ProjectSourceController;
use App\Http\Controllers\User\ProxyRuleController;
use App\Http\Controllers\User\SftpAccountController;
use App\Http\Controllers\User\SshController;
use App\Http\Controllers\User\StagingController;
use App\Http\Controllers\User\TunnelController;
use App\Http\Controllers\User\UsageController;
use App\Http\Controllers\User\Wp\WpApplicationPasswordController;
use App\Http\Controllers\User\Wp\WpAutoUpdateController;
use App\Http\Controllers\User\Wp\WpCacheController;
use App\Http\Controllers\User\Wp\WpCliController;
use App\Http\Controllers\User\Wp\WpConfigController;
use App\Http\Controllers\User\Wp\WpCoreController;
use App\Http\Controllers\User\Wp\WpDatabaseController;
use App\Http\Controllers\User\Wp\WpLanguageController;
use App\Http\Controllers\User\Wp\WpMaintenanceController;
use App\Http\Controllers\User\Wp\WpOptionController;
use App\Http\Controllers\User\Wp\WpPluginController;
use App\Http\Controllers\User\Wp\WpSearchReplaceController;
use App\Http\Controllers\User\Wp\WpThemeController;
use App\Http\Controllers\User\Wp\WpUserController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WordpressMigrationController;
use App\Http\Middleware\EnsurePgsqlEnabled;
use App\Http\Middleware\HoldProjectFileWrite;
use App\Http\Middleware\LimitConcurrentRequests;
use App\Http\Middleware\PmaSso;
use App\Http\Middleware\RefuseWhileProjectBusy;
use App\Http\RouteId;
use App\Lib\Ssl\SslCheck;
use App\Lib\Ssl\TlsHandshake;
use App\Rules\WpCliArgument;
use App\System\Project\PhpHosting\PhpRuntime;
use App\System\Project\PhpHosting\WordPress\Migration\SourceProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return new Response(null, 204);
});

Route::fallback(function () {
    return new JsonResponse(['message' => 'Not Found'], 404);
});

Route::get('/test-connection', function (Request $request) {
    return new JsonResponse(['success' => true]);
});

// nginx-proxy auth_request + custom password form (no API bearer).
// check and gate are out of the api throttle: sites-http calls them for every
// request to a protected site without X-Forwarded-For, so they all arrive from
// one gateway address and would share one per-address bucket.
Route::get('/internal/site-password/{username}/check', [SitePasswordGateController::class, 'check'])
    ->withoutMiddleware(['auth:api', 'throttle:api']);
Route::get('/internal/site-password/{username}/gate', [SitePasswordGateController::class, 'gate'])
    ->withoutMiddleware(['auth:api', 'throttle:api']);
Route::post('/internal/site-password/{username}/login', [SitePasswordGateController::class, 'login'])
    ->withoutMiddleware('auth:api');

// A PanelAlpha Connect admin login ticket, posted by the browser to an app's own
// domain and routed here by its vhost; the ticket is the only credential.
Route::post('/internal/hub-sso/{username}', [HubSsoController::class, 'login'])
    ->withoutMiddleware(['auth:api', 'throttle:api'])
    ->middleware('throttle:hub-sso');

// What any token may do to itself. PanelAlpha Connect rotates and ends its
// token through these; nothing here reaches another token.
Route::get('/tokens/current', [TokenController::class, 'show']);
Route::post('/tokens/current/rotate', [TokenController::class, 'rotate']);
Route::delete('/tokens/current', [TokenController::class, 'destroy']);

Route::get('/mcp-tokens', [McpTokenController::class, 'index']);
Route::post('/mcp-tokens', [McpTokenController::class, 'store']);
Route::get('/mcp-tokens/commands', [McpTokenController::class, 'commands']);
Route::put('/mcp-tokens/{id}/revoke', [McpTokenController::class, 'revoke'])->where('id', RouteId::PATTERN);
Route::put('/mcp-tokens/{id}/projects', [McpTokenController::class, 'updateProjects'])->where('id', RouteId::PATTERN);
Route::put('/mcp-tokens/{id}/commands', [McpTokenController::class, 'updateCommands'])->where('id', RouteId::PATTERN);
Route::delete('/mcp-tokens/{id}', [McpTokenController::class, 'destroy'])->where('id', RouteId::PATTERN);

Route::get('/api-tokens', [ApiTokenController::class, 'index']);
Route::post('/api-tokens', [ApiTokenController::class, 'store']);
Route::get('/api-tokens/operations', [ApiTokenController::class, 'operations']);
Route::get('/api-tokens/openapi', [ApiTokenController::class, 'openapi']);
Route::put('/api-tokens/{id}/routes', [ApiTokenController::class, 'updateRoutes'])->where('id', RouteId::PATTERN);
Route::put('/api-tokens/{id}/revoke', [ApiTokenController::class, 'revoke'])->where('id', RouteId::PATTERN);
Route::delete('/api-tokens/{id}', [ApiTokenController::class, 'destroy'])->where('id', RouteId::PATTERN);

Route::get('/mcp-activity-logs', [McpActivityLogController::class, 'index']);
Route::post('/mcp-activity-logs', [McpActivityLogController::class, 'store']);

/*
 * Secret vault: a secret is pasted into a browser form and then referenced
 * from API calls as `vault:<key>` in the field that would otherwise carry it
 * (git_token, env_vars values). The secret never passes through the API
 * caller -- see SecretVaultController.
 *
 * `/vault/config` reports which `global` entries exist.
 */
Route::get('/vault/config', [SecretVaultController::class, 'config']);
Route::get('/vault/secrets', [SecretVaultController::class, 'index']);
Route::post('/vault/secrets', [SecretVaultController::class, 'store']);
Route::post('/vault/deploy-keys', [SecretVaultController::class, 'storeDeployKey']);

Route::post('/uploads', [UploadController::class, 'store']);
Route::get('/uploads/{id}', [UploadController::class, 'show']);
Route::delete('/uploads/{id}', [UploadController::class, 'destroy']);
// `{ref}` is `vault:<key>`.
Route::get('/vault/secrets/{ref}', [SecretVaultController::class, 'show']);
Route::delete('/vault/secrets/{ref}', [SecretVaultController::class, 'destroy']);

Route::get('/tasks', [TaskController::class, 'index']);
Route::get('/tasks/{id}', [TaskController::class, 'show'])->where('id', RouteId::PATTERN);
Route::get('/tasks/{id}/logs', [TaskController::class, 'logs'])->where('id', RouteId::PATTERN);
Route::get('/tasks/{id}/logs/stream', [TaskController::class, 'streamLogs'])->where('id', RouteId::PATTERN);
Route::post('/tasks/{id}/cancel', [TaskController::class, 'cancel'])->where('id', RouteId::PATTERN);

Route::post('/wordpress/migrations', [WordpressMigrationController::class, 'store']);
// Each test holds a PHP-FPM worker until the source answers or its deadline
// passes; two at once leaves the rest of the pool to the REST API and MCP.
Route::post('/wordpress/migrations/test', [WordpressMigrationController::class, 'test'])
    ->middleware(LimitConcurrentRequests::using('wordpress-migration-test', 2, 2 * SourceProbe::DEADLINE_SECONDS));
Route::get('/wordpress/migrations/{id}', [WordpressMigrationController::class, 'show'])->where('id', RouteId::PATTERN);
Route::post('/wordpress/migrations/{id}/resume', [WordpressMigrationController::class, 'resume'])->where('id', RouteId::PATTERN);
Route::post('/wordpress/migrations/{id}/cancel', [WordpressMigrationController::class, 'cancel'])->where('id', RouteId::PATTERN);
Route::delete('/wordpress/migrations/{id}', [WordpressMigrationController::class, 'destroy'])->where('id', RouteId::PATTERN);

/*
 * Project routes.
 *
 * A "project" (legacy name "user") is one hosting account with its own
 * container, domains, databases and files, served under /projects and the
 * legacy /users. Both prefixes are registered from the
 * one closure below, so the canonical name and the legacy alias cannot drift
 * apart -- adding a route here adds it to both.
 *
 * The one deliberate exception is create: POST /projects is async (202 + task),
 * POST /users is the legacy synchronous deploy-in-request. Those two are
 * registered outside the shared closure.
 *
 * The inner "users" segments are a different thing and are NOT renamed:
 * mysql/users and pgsql/users are database accounts and app/users are
 * accounts inside the deployed application. They keep their spelling under
 * both prefixes.
 */
$projectRoutes = function (): void {
    Route::get('/', [UserController::class, 'index']);
    Route::get('/all', [UserController::class, 'listAll']);
    Route::post('/verify-new-username', [UserController::class, 'verifyNewUsername']);
    Route::post('/{username}/rebuild', [UserController::class, 'rebuild']);
    Route::post('/{username}/source', [UserController::class, 'attachSource']);
    Route::put('/{username}/source', [ProjectSourceController::class, 'update']);
    Route::post('/{username}/deploy-archive', [UserController::class, 'deployArchive']);
    Route::post('/{username}/clone', [UserController::class, 'clone']);
    Route::post('/{username}/staging', [StagingController::class, 'staging']);
    Route::post('/{username}/push', [StagingController::class, 'push']);
    Route::get('/{username}/push/diff', [StagingController::class, 'pushDiff']);
    Route::get('/{username}', [UserController::class, 'show']);
    Route::put('/{username}', [UserController::class, 'update']);
    Route::put('/{username}/suspend', [UserController::class, 'suspend']);
    Route::put('/{username}/unsuspend', [UserController::class, 'unsuspend']);
    Route::put('/{username}/file-logins/disable', [UserController::class, 'disableFileLogins']);
    Route::put('/{username}/file-logins/enable', [UserController::class, 'enableFileLogins']);
    Route::put('/{username}/password', [ProjectPasswordController::class, 'update']);
    Route::delete('/{username}/password', [ProjectPasswordController::class, 'destroy']);
    Route::get('/{username}/ip-access', [ProjectIpAccessController::class, 'index']);
    Route::post('/{username}/ip-access/rules', [ProjectIpAccessController::class, 'store']);
    Route::delete('/{username}/ip-access/rules/{id}', [ProjectIpAccessController::class, 'destroy']);
    Route::get('/{username}/overlay', [ProjectOverlayController::class, 'show']);
    Route::put('/{username}/overlay', [ProjectOverlayController::class, 'update']);
    Route::delete('/{username}/overlay', [ProjectOverlayController::class, 'destroy']);
    Route::get('/{username}/maintenance', [ProjectMaintenanceController::class, 'show']);
    Route::put('/{username}/maintenance', [ProjectMaintenanceController::class, 'update']);
    Route::delete('/{username}/maintenance', [ProjectMaintenanceController::class, 'destroy']);
    Route::delete('/{username}', [UserController::class, 'destroy']);

    Route::get('/{username}/env-vars', [EnvVarsController::class, 'index']);
    Route::put('/{username}/env-vars', [EnvVarsController::class, 'update']);

    Route::get('/{username}/usage', [UsageController::class, 'getUsage']);
    Route::get('/{username}/metrics/history', [ProjectMetricsController::class, 'history']);
    Route::get('/{username}/bandwidth', [UsageController::class, 'getBandwidth']);
    Route::get('/{username}/domains/{domain}/bandwidth', [UsageController::class, 'getDomainBandwidth']);
    Route::get('/{username}/domains/{domain}/visitors', [UsageController::class, 'getDomainVisitors']);
    Route::get('/{username}/domains/{domain}/visitors/{dimension}', [UsageController::class, 'getDomainVisitorBreakdown']);

    Route::get('/{username}/domains', [UserDomainController::class, 'index']);
    Route::get('/{username}/domains/installed-ssl-certs', [UserDomainController::class, 'indexInstalledSslCerts']);
    Route::get('/{username}/domains/{domain}', [UserDomainController::class, 'show']);
    Route::get('/{username}/domains/{domain}/installed-ssl-cert', [UserDomainController::class, 'installedSslCert']);
    // Each check holds a PHP-FPM worker for up to two TLS handshakes to an address the caller chose; unlimited, one
    // client's burst of them queued every other API and MCP call behind it.
    Route::get('/{username}/domains/{domain}/ssl-check', [UserDomainController::class, 'sslCheck'])
        ->middleware(LimitConcurrentRequests::using('ssl-check', SslCheck::CONCURRENT_CHECKS, 4 * TlsHandshake::TIMEOUT_SECONDS));
    Route::get('/{username}/domains/{domain}/mail-dns', [UserDomainController::class, 'mailDns']);
    Route::post('/{username}/domains', [UserDomainController::class, 'store']);
    Route::put('/{username}/domains/{domain}', [UserDomainController::class, 'update']);
    Route::delete('/{username}/domains/{domain}', [UserDomainController::class, 'destroy']);

    Route::put('/{username}/domains/{domain}/install-ssl-cert', [UserDomainController::class, 'installSslCert']);
    Route::delete('/{username}/domains/{domain}/installed-ssl-cert', [UserDomainController::class, 'destroyInstalledSslCert']);
    Route::post('/{username}/domains/{domain}/request-ssl-cert', [UserDomainController::class, 'requestSslCert']);

    // Per-project settings the engine needs and the project cannot carry in
    // its own files -- the Cloudflare API token a cloudflare tunnel requires.
    Route::get('/{username}/settings', [ProjectSettingController::class, 'index']);
    Route::get('/{username}/settings/{key}', [ProjectSettingController::class, 'show']);
    Route::put('/{username}/settings/{key}', [ProjectSettingController::class, 'update']);
    Route::delete('/{username}/settings/{key}', [ProjectSettingController::class, 'destroy']);

    // Public hostnames for a domain, reachable without any DNS of your own.
    Route::get('/{username}/domains/{domain}/tunnels', [TunnelController::class, 'index']);
    Route::post('/{username}/domains/{domain}/tunnels', [TunnelController::class, 'store']);
    Route::delete('/{username}/domains/{domain}/tunnels/{hostname}', [TunnelController::class, 'destroy']);

    // Cloudflare cache and zone settings for a domain, over the project's own
    // API token. Pure Cloudflare API work, so classic and dind alike.
    Route::get('/{username}/domains/{domain}/cdn', [CdnController::class, 'show']);
    Route::post('/{username}/domains/{domain}/cdn/purge', [CdnController::class, 'purge']);
    Route::put('/{username}/domains/{domain}/cdn/security-level', [CdnController::class, 'setSecurityLevel']);

    Route::get('/{username}/domains/{domain}/log-files', [LogFileController::class, 'index']);
    Route::get('/{username}/domains/{domain}/log-files/{filename}', [LogFileController::class, 'download']);

    Route::get('/{username}/backups', [BackupController::class, 'index']);
    Route::post('/{username}/backups', [BackupController::class, 'store']);
    Route::get('/{username}/backups/{id}', [BackupController::class, 'show']);
    Route::get('/{username}/backups/{id}/items/{item}/download', [BackupController::class, 'download']);
    Route::post('/{username}/backups/{id}/restore', [BackupController::class, 'restore']);
    Route::post('/{username}/backups/{id}/restore-into', [BackupController::class, 'restoreInto']);
    Route::post('/{username}/templates', [TemplateController::class, 'store']);
    Route::delete('/{username}/backups/{id}', [BackupController::class, 'destroy']);

    Route::get('/{username}/backup-schedule', [BackupScheduleController::class, 'show']);
    Route::put('/{username}/backup-schedule', [BackupScheduleController::class, 'update']);
    Route::delete('/{username}/backup-schedule', [BackupScheduleController::class, 'destroy']);

    Route::get('/{username}/ftp-accounts', [FtpAccountController::class, 'index']);
    Route::post('/{username}/ftp-accounts', [FtpAccountController::class, 'store']);
    Route::put('/{username}/ftp-accounts/{ftpUser}', [FtpAccountController::class, 'update']);
    Route::delete('/{username}/ftp-accounts/{ftpUser}', [FtpAccountController::class, 'destroy']);

    Route::get('/{username}/sftp-accounts', [SftpAccountController::class, 'index']);
    Route::post('/{username}/sftp-accounts', [SftpAccountController::class, 'store']);
    Route::post('/{username}/sftp-accounts/kill-sessions', [SftpAccountController::class, 'killSessionsAll']);
    Route::post('/{username}/sftp-accounts/{sftpUser}/kill-sessions', [SftpAccountController::class, 'killSessions']);
    Route::put('/{username}/sftp-accounts/{sftpUser}', [SftpAccountController::class, 'update']);
    Route::delete('/{username}/sftp-accounts/{sftpUser}', [SftpAccountController::class, 'destroy']);

    Route::get('/{username}/mysql/databases', [DatabaseController::class, 'index']);
    Route::get('/{username}/mysql/databases/{dbname}', [DatabaseController::class, 'show']);
    Route::post('/{username}/mysql/databases', [DatabaseController::class, 'store']);
    Route::delete('/{username}/mysql/databases/{dbname}', [DatabaseController::class, 'destroy']);
    Route::put('/{username}/mysql/databases/{dbname}/rename', [DatabaseController::class, 'rename']);
    Route::post('/{username}/mysql/databases/{dbname}/import', [DatabaseController::class, 'import']);
    Route::post('/{username}/mysql/databases/{dbname}/export', [DatabaseController::class, 'export']);

    Route::get('/{username}/mysql/users', [MysqlUserController::class, 'index']);
    Route::get('/{username}/mysql/users/{dbuser}', [MysqlUserController::class, 'show']);
    Route::post('/{username}/mysql/users', [MysqlUserController::class, 'store']);
    Route::delete('/{username}/mysql/users/{dbuser}', [MysqlUserController::class, 'destroy']);
    Route::put('/{username}/mysql/users/{dbuser}/rename', [MysqlUserController::class, 'rename']);
    Route::put('/{username}/mysql/users/{dbuser}/change-password', [MysqlUserController::class, 'changePassword']);

    Route::get('/{username}/mysql/privileges/{dbuser}/{dbname}', [PrivilegesController::class, 'show']);
    Route::put('/{username}/mysql/privileges/{dbuser}/{dbname}', [PrivilegesController::class, 'update']);
    Route::delete('/{username}/mysql/privileges/{dbuser}/{dbname}', [PrivilegesController::class, 'destroy']);

    Route::get('/{username}/mysql/server-info', [MysqlController::class, 'serverInfo']);

    Route::post('/{username}/mysql/phpmyadmin-sso-token', [MysqlController::class, 'createPhpmyadminSsoToken']);

    Route::middleware(EnsurePgsqlEnabled::class)->group(function (): void {
        Route::get('/{username}/pgsql/databases', [PgsqlDatabaseController::class, 'index']);
        Route::get('/{username}/pgsql/databases/{dbname}', [PgsqlDatabaseController::class, 'show']);
        Route::post('/{username}/pgsql/databases', [PgsqlDatabaseController::class, 'store']);
        Route::delete('/{username}/pgsql/databases/{dbname}', [PgsqlDatabaseController::class, 'destroy']);
        Route::put('/{username}/pgsql/databases/{dbname}/rename', [PgsqlDatabaseController::class, 'rename']);

        Route::get('/{username}/pgsql/users', [PgsqlUserController::class, 'index']);
        Route::get('/{username}/pgsql/users/{dbuser}', [PgsqlUserController::class, 'show']);
        Route::post('/{username}/pgsql/users', [PgsqlUserController::class, 'store']);
        Route::delete('/{username}/pgsql/users/{dbuser}', [PgsqlUserController::class, 'destroy']);
        Route::put('/{username}/pgsql/users/{dbuser}/rename', [PgsqlUserController::class, 'rename']);
        Route::put('/{username}/pgsql/users/{dbuser}/change-password', [PgsqlUserController::class, 'changePassword']);

        Route::get('/{username}/pgsql/privileges/{dbuser}/{dbname}', [PgsqlPrivilegesController::class, 'show']);
        Route::put('/{username}/pgsql/privileges/{dbuser}/{dbname}', [PgsqlPrivilegesController::class, 'update']);
        Route::delete('/{username}/pgsql/privileges/{dbuser}/{dbname}', [PgsqlPrivilegesController::class, 'destroy']);

        Route::get('/{username}/pgsql/server-info', [PgsqlController::class, 'serverInfo']);
    });

    Route::get('/{username}/cron-jobs', [CronJobController::class, 'index']);
    Route::post('/{username}/cron-jobs', [CronJobController::class, 'store']);
    Route::delete('/{username}/cron-jobs/{hash}', [CronJobController::class, 'destroy']);
    Route::put('/{username}/cron-jobs/{hash}', [CronJobController::class, 'update']);

    Route::get('/{username}/files/exists', [FileController::class, 'exists']);
    Route::get('/{username}/files/stat', [FileController::class, 'stat']);
    Route::get('/{username}/files/list', [FileController::class, 'list']);
    Route::post('/{username}/files/upload', [FileController::class, 'upload'])->middleware(HoldProjectFileWrite::class);
    Route::get('/{username}/files/download', [FileController::class, 'download']);
    Route::get('/{username}/files/thumbnail', [FileController::class, 'thumbnail']);
    Route::delete('/{username}/files/remove', [FileController::class, 'remove'])->middleware(HoldProjectFileWrite::class);
    Route::post('/{username}/files/mkdir', [FileController::class, 'mkdir'])->middleware(HoldProjectFileWrite::class);
    Route::post('/{username}/files/zip', [FileController::class, 'zip'])->middleware(HoldProjectFileWrite::class);
    Route::post('/{username}/files/unzip', [FileController::class, 'unzip'])->middleware(HoldProjectFileWrite::class);
    Route::post('/{username}/files/move-contents', [FileController::class, 'moveContents'])->middleware(HoldProjectFileWrite::class);
    Route::post('/{username}/files/fetch', [FileController::class, 'fetch'])->middleware(HoldProjectFileWrite::class);
    Route::put('/{username}/files/chmod', [FileController::class, 'chmod'])->middleware(HoldProjectFileWrite::class);
    Route::put('/{username}/files/mv', [FileController::class, 'mv'])->middleware(HoldProjectFileWrite::class);
    Route::put('/{username}/files/cp', [FileController::class, 'cp'])->middleware(HoldProjectFileWrite::class);
    Route::put('/{username}/files/put-contents', [FileController::class, 'putContents'])->middleware(HoldProjectFileWrite::class);

    Route::get('/{username}/git/status', [GitController::class, 'status']);
    Route::get('/{username}/git/branches', [GitController::class, 'branches']);
    Route::get('/{username}/git/commits', [GitController::class, 'commits']);
    Route::post('/{username}/git/connect', [GitController::class, 'connect']);
    Route::post('/{username}/git/disconnect', [GitController::class, 'disconnect']);
    Route::put('/{username}/git/change-branch', [GitController::class, 'changeBranch']);
    Route::put('/{username}/git/update-credentials', [GitController::class, 'updateCredentials']);
    Route::post('/{username}/git/pull', [GitController::class, 'pull']);
    Route::post('/{username}/git/push', [GitController::class, 'push']);
    Route::post('/{username}/git/revert', [GitController::class, 'revert']);
    Route::post('/{username}/git/deploy-key', [GitController::class, 'deployKey']);
    Route::get('/{username}/git/deploy-key', [GitController::class, 'showDeployKey']);
    Route::delete('/{username}/git/deploy-key', [GitController::class, 'deleteDeployKey']);
    Route::post('/{username}/git/deploy-hook', [DeployHookController::class, 'create']);
    Route::get('/{username}/git/deploy-hook', [DeployHookController::class, 'show']);
    Route::post('/{username}/git/deploy-hook/rotate', [DeployHookController::class, 'rotate']);
    Route::delete('/{username}/git/deploy-hook', [DeployHookController::class, 'destroy']);

    // A WP-CLI run holds a PHP-FPM worker for as long as the command takes, up to its timeout: without a cap, one
    // project's commands would queue every other client's API and MCP calls behind them.
    $wpCliSlot = LimitConcurrentRequests::perProject('wp-cli', 2, PhpRuntime::WP_CLI_SECONDS + 60);

    Route::post('/{username}/wp/command', [WpCliController::class, 'run'])->middleware([RefuseWhileProjectBusy::class, $wpCliSlot]);

    // Deprecated spelling of the line above, kept while the panel still calls
    // it. Deliberately undocumented: an alias in the OpenAPI document would
    // generate a second MCP tool for the one operation, and clients would have
    // two names for one answer.
    Route::post('/{username}/wp-cli/command', [WpCliController::class, 'run'])->middleware([RefuseWhileProjectBusy::class, $wpCliSlot]);

    // {user} has no constraint here: its FormRequests refuse a login starting
    // with '-' with the same 422 as the create, where a route would answer 404.
    Route::where([
        'plugin' => WpCliArgument::SLUG,
        'theme' => WpCliArgument::SLUG,
        'uuid' => WpCliArgument::UUID,
        'constant' => WpCliArgument::CONSTANT,
        'option' => WpCliArgument::OPTION_NAME,
    ])->middleware(RefuseWhileProjectBusy::class)->group(function () use ($wpCliSlot) {
        Route::get('/{username}/wp/plugins/search', [WpPluginController::class, 'search']);
        Route::get('/{username}/wp/plugins', [WpPluginController::class, 'index']);
        Route::get('/{username}/wp/plugins/{plugin}', [WpPluginController::class, 'show']);
        Route::get('/{username}/wp/plugins/{plugin}/installed', [WpPluginController::class, 'installed']);
        Route::post('/{username}/wp/plugins/install', [WpPluginController::class, 'install'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/plugins/{plugin}/activate', [WpPluginController::class, 'activate']);
        Route::post('/{username}/wp/plugins/{plugin}/deactivate', [WpPluginController::class, 'deactivate']);
        Route::post('/{username}/wp/plugins/{plugin}/update', [WpPluginController::class, 'update'])->middleware($wpCliSlot);
        Route::delete('/{username}/wp/plugins/{plugin}', [WpPluginController::class, 'destroy']);

        Route::get('/{username}/wp/themes/search', [WpThemeController::class, 'search']);
        Route::get('/{username}/wp/themes', [WpThemeController::class, 'index']);
        Route::get('/{username}/wp/themes/{theme}', [WpThemeController::class, 'show']);
        Route::get('/{username}/wp/themes/{theme}/installed', [WpThemeController::class, 'installed']);
        Route::post('/{username}/wp/themes/install', [WpThemeController::class, 'install'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/themes/{theme}/activate', [WpThemeController::class, 'activate']);
        Route::post('/{username}/wp/themes/{theme}/update', [WpThemeController::class, 'update'])->middleware($wpCliSlot);
        Route::delete('/{username}/wp/themes/{theme}', [WpThemeController::class, 'destroy']);

        Route::get('/{username}/wp/users', [WpUserController::class, 'index']);
        Route::post('/{username}/wp/users', [WpUserController::class, 'store']);
        Route::put('/{username}/wp/users/{user}', [WpUserController::class, 'update']);
        Route::put('/{username}/wp/users/{user}/password', [WpUserController::class, 'setPassword']);
        Route::delete('/{username}/wp/users/{user}', [WpUserController::class, 'destroy']);

        Route::get('/{username}/wp/users/{user}/application-passwords', [WpApplicationPasswordController::class, 'index']);
        Route::post('/{username}/wp/users/{user}/application-passwords', [WpApplicationPasswordController::class, 'store']);
        Route::delete('/{username}/wp/users/{user}/application-passwords/{uuid}', [WpApplicationPasswordController::class, 'destroy']);

        Route::post('/{username}/wp/users/{user}/sso', [WpUserController::class, 'createSso']);

        Route::get('/{username}/wp/core', [WpCoreController::class, 'status']);
        Route::get('/{username}/wp/core/updates', [WpCoreController::class, 'updates']);
        Route::post('/{username}/wp/core/download', [WpCoreController::class, 'download'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/core/install', [WpCoreController::class, 'install'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/core/update', [WpCoreController::class, 'update'])->middleware($wpCliSlot);

        Route::get('/{username}/wp/maintenance', [WpMaintenanceController::class, 'show']);
        Route::put('/{username}/wp/maintenance', [WpMaintenanceController::class, 'update']);
        Route::post('/{username}/wp/cache/flush', [WpCacheController::class, 'flush']);

        Route::get('/{username}/wp/config', [WpConfigController::class, 'index']);
        Route::post('/{username}/wp/config', [WpConfigController::class, 'store']);
        Route::get('/{username}/wp/config/{constant}', [WpConfigController::class, 'show']);
        Route::put('/{username}/wp/config/{constant}', [WpConfigController::class, 'update']);
        Route::delete('/{username}/wp/config/{constant}', [WpConfigController::class, 'destroy']);

        Route::get('/{username}/wp/auto-update', [WpAutoUpdateController::class, 'show']);
        Route::put('/{username}/wp/auto-update', [WpAutoUpdateController::class, 'update']);

        Route::get('/{username}/wp/options', [WpOptionController::class, 'index']);
        Route::get('/{username}/wp/options/{option}', [WpOptionController::class, 'show']);
        Route::put('/{username}/wp/options/{option}', [WpOptionController::class, 'update']);

        Route::post('/{username}/wp/search-replace', [WpSearchReplaceController::class, 'run'])->middleware($wpCliSlot);
        Route::put('/{username}/wp/language', [WpLanguageController::class, 'update'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/database/export', [WpDatabaseController::class, 'export'])->middleware($wpCliSlot);
        Route::post('/{username}/wp/database/import', [WpDatabaseController::class, 'import'])->middleware($wpCliSlot);
    });

    Route::post('/{username}/ssh/command', [SshController::class, 'run']);

    Route::get('/{username}/php/custom-ini-settings', [UserPhpController::class, 'listCustomIniSettings']);
    Route::put('/{username}/php/custom-ini-settings', [UserPhpController::class, 'updateCustomIniSettings']);
    Route::get('/{username}/php/error-log', [UserPhpController::class, 'errorLog']);

    Route::get('/{username}/containers', [ContainerController::class, 'index']);
    Route::get('/{username}/containers/metrics', [ProjectMetricsController::class, 'containers']);
    Route::post('/{username}/containers/action', [ContainerController::class, 'projectAction']);
    Route::post('/{username}/containers/{service}/action', [ContainerController::class, 'serviceAction']);
    Route::get('/{username}/containers/{service}/logs', [ContainerController::class, 'logs']);
    Route::get('/{username}/containers/{service}/logs/stream', [ContainerController::class, 'streamLogs']);

    // What the account's own files are, next to what its last deploy decided.
    // The same report POST /source/inspect gives for a repository or a path,
    // so both spellings of the question are one word: inspect.
    Route::get('/{username}/inspect', [SourceInspectionController::class, 'project']);

    // Deprecated spelling of the line above, kept for one release so existing
    // integrations do not break on a rename. Deliberately undocumented: an
    // alias in the OpenAPI document would generate a second MCP tool for the
    // one operation, and clients would have two names for one answer.
    Route::get('/{username}/source-inspection', [SourceInspectionController::class, 'project']);

    Route::get('/{username}/deploy-log', [DeployLogController::class, 'show']);
    Route::post('/{username}/deploy-cancel', [DeployLogController::class, 'cancel']);
    Route::get('/{username}/deploys', [DeployHistoryController::class, 'index']);
    Route::get('/{username}/deploys/{deploy}/log', [DeployHistoryController::class, 'log']);

    Route::get('/{username}/app/users', [AppUserController::class, 'index']);
    Route::post('/{username}/app/users', [AppUserController::class, 'store']);
    Route::delete('/{username}/app/users/{userId}', [AppUserController::class, 'destroy']);
    Route::put('/{username}/app/users/{userId}/password', [AppUserController::class, 'resetPassword']);
    Route::post('/{username}/app/users/{userId}/sso', [AppUserController::class, 'createSsoToken']);
    // Unauthenticated: the token in the query string is the capability. The
    // group's `throttle:api` allows an address far more than a brute-force
    // floor should, so this route keeps its own tighter one.
    Route::get('/{username}/app/sso-token', [AppUserController::class, 'useAppSsoToken'])
        ->withoutMiddleware('auth:api')
        ->middleware('throttle:app-sso-token');
    // A check holds its PHP-FPM worker while the app keeps it waiting: a burst of them on one project must not take
    // the pool every other API and MCP call needs.
    Route::get('/{username}/app/health', [AppHealthController::class, 'show'])
        ->middleware(LimitConcurrentRequests::using('app-health', AppHealthController::CONCURRENT_CHECKS, AppHealthController::SLOT_SECONDS));
    // The login the engine generated for the app from its recipe's `credentials:`.
    Route::get('/{username}/app-credentials', [AppCredentialsController::class, 'show']);
    Route::get('/{username}/app/info', [AppUserController::class, 'info']);
    Route::get('/{username}/app/roles', [AppUserController::class, 'roles']);
    Route::post('/{username}/app/install', [AppUserController::class, 'install']);
};

// Create is the one path that deliberately diverges: /projects is async,
// /users keeps the legacy synchronous deploy-in-request behaviour.
Route::post('/projects', [UserController::class, 'storeAsync']);
Route::post('/users', [UserController::class, 'store']);

Route::prefix('projects')->group($projectRoutes);

// Legacy alias. Documented as deprecated, but not going away: existing
// integrations address the engine by this path.
Route::prefix('users')->group($projectRoutes);

Route::get('/backup-containers', [BackupContainerController::class, 'index']);
Route::post('/backup-containers', [BackupContainerController::class, 'store']);
Route::get('/backup-containers/{id}', [BackupContainerController::class, 'show']);
Route::put('/backup-containers/{id}', [BackupContainerController::class, 'update']);
Route::delete('/backup-containers/{id}', [BackupContainerController::class, 'destroy']);
Route::post('/backup-containers/{id}/test', [BackupContainerController::class, 'test']);

// Backups a project delete kept (keep_backups). No project in the path, so a
// project-scoped token never reaches them: the name may be another project's now.
Route::get('/backups/kept', [KeptBackupController::class, 'index']);
Route::get('/backups/kept/{id}', [KeptBackupController::class, 'show']);
Route::delete('/backups/kept/{id}', [KeptBackupController::class, 'destroy']);
Route::post('/backups/kept/{id}/restore-into', [KeptBackupController::class, 'restoreInto']);

// Named templates in a backup store. Only an unscoped token reaches them.
Route::get('/backup-containers/{container}/templates', [TemplateController::class, 'index']);
Route::get('/backup-containers/{container}/templates/{name}', [TemplateController::class, 'show']);
Route::delete('/backup-containers/{container}/templates/{name}', [TemplateController::class, 'destroy']);

// The backups projects filed in a backup store, read by their manifests whichever engine wrote them. Only an unscoped
// token reaches them, and nothing here writes to the store.
Route::get('/backup-containers/{container}/stored-backups', [StoredBackupController::class, 'index']);
Route::get('/backup-containers/{container}/stored-backups/{project}/{backup}', [StoredBackupController::class, 'show']);

// Same shape, and this one hands back MySQL credentials, so it gets the same
// floor. PmaSso is the second gate: only the phpMyAdmin container's own TCP
// address may redeem (services.phpmyadmin.sso_sources).
Route::put('/mysql/phpmyadmin-sso-token', [MysqlController::class, 'usePhpmyadminSsoToken'])
    ->withoutMiddleware('auth:api')
    ->middleware([PmaSso::class, 'throttle:phpmyadmin-sso-token']);

Route::get('/proxy-rules', [ProxyRuleController::class, 'index']);
Route::get('/proxy-rules/{id}', [ProxyRuleController::class, 'show'])->where('id', RouteId::PATTERN);
Route::post('/proxy-rules', [ProxyRuleController::class, 'store']);
Route::put('/proxy-rules/{id}', [ProxyRuleController::class, 'update'])->where('id', RouteId::PATTERN);
Route::delete('/proxy-rules/{id}', [ProxyRuleController::class, 'destroy'])->where('id', RouteId::PATTERN);

// Reads an application without deploying it: a repository URL, a directory on
// this server, or an existing project's files.
Route::post('/source/inspect', [SourceInspectionController::class, 'inspect']);

// The branches and tags of a remote, for a branch picker before a project exists.
Route::post('/source/refs', [SourceRefsController::class, 'refs']);

Route::get('/php/available-versions', [PhpController::class, 'listAvailableVersions']);
Route::get('/domains/{domain}/php-version', [DomainController::class, 'getPhpVersion']);
Route::put('/domains/{domain}/php-version', [DomainController::class, 'setPhpVersion']);
Route::get('/domains/{domain}/php-directives', [DomainController::class, 'getPhpDirectives']);
Route::put('/domains/{domain}/php-directives', [DomainController::class, 'setPhpDirectives']);

Route::get('/domains/{domain}/http-acme-challenges', [HttpAcmeChallengeController::class, 'index']);
Route::post('/domains/{domain}/http-acme-challenges', [HttpAcmeChallengeController::class, 'store']);
Route::delete('/domains/{domain}/http-acme-challenges', [HttpAcmeChallengeController::class, 'destroyAll']);
Route::get('/domains/{domain}/http-acme-challenges/{token}', [HttpAcmeChallengeController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]+');
Route::delete('/domains/{domain}/http-acme-challenges/{token}', [HttpAcmeChallengeController::class, 'destroy'])
    ->where('token', '[A-Za-z0-9_-]+');

Route::get('/domains/{domain}', [DomainController::class, 'show']);
// Files a bug against the engine itself, through the telemetry channel the
// install events already use. Not under /system: it is not a setting on this
// box, it is a message leaving it.
Route::post('/bug-reports', [BugReportController::class, 'store']);

Route::get('/system/info', [SystemController::class, 'info']);
Route::get('/system/api-access', [SystemApiAccessController::class, 'index']);
Route::put('/system/api-access/{project}', [SystemApiAccessController::class, 'update']);
Route::post('/system/api-access/{project}/rotate', [SystemApiAccessController::class, 'rotate']);
Route::delete('/system/api-access/{project}', [SystemApiAccessController::class, 'destroy']);
Route::get('/system/egress', [SystemEgressController::class, 'index']);
Route::delete('/system/egress/{owner}', [SystemEgressController::class, 'destroy']);
Route::get('/system/images', [SystemImageController::class, 'index']);
Route::post('/system/images', [SystemImageController::class, 'store']);
Route::get('/system/images/{id}', [SystemImageController::class, 'show'])->where('id', RouteId::PATTERN);
Route::put('/system/images/{id}', [SystemImageController::class, 'update'])->where('id', RouteId::PATTERN);
Route::post('/system/images/{id}/refresh', [SystemImageController::class, 'refresh'])->where('id', RouteId::PATTERN);
Route::delete('/system/images/{id}', [SystemImageController::class, 'destroy'])->where('id', RouteId::PATTERN);
Route::get('/system/build-caches', [SystemBuildCacheController::class, 'index']);
Route::post('/system/build-caches', [SystemBuildCacheController::class, 'store']);
Route::delete('/system/build-caches', [SystemBuildCacheController::class, 'destroy']);
Route::get('/system/ssl-config', [SystemController::class, 'getSslConfig']);
Route::put('/system/ssl-config', [SystemController::class, 'updateSslConfig']);
Route::put('/system/engine-certificate', [SystemController::class, 'requestEngineCertificate']);
Route::put('/system/network-config', [SystemController::class, 'updateNetworkConfig']);
Route::get('/system/update', [SystemController::class, 'updateCheck']);
Route::put('/system/update', [SystemController::class, 'update']);
Route::get('/system/panel-edition', [SystemPanelEditionController::class, 'show']);
Route::put('/system/panel-edition', [SystemPanelEditionController::class, 'update']);
Route::get('/system/webserver', [SystemController::class, 'webserverDetails']);
Route::put('/system/proxy-server', [SystemController::class, 'setProxyServer']);
Route::put('/system/php-webserver', [SystemController::class, 'setPhpWebserver']);
// Deprecated: the earlier spelling of PUT /system/php-webserver.
Route::put('/system/change-webserver', [SystemController::class, 'changeWebserver']);
Route::put('/system/reset-webserver-panel-password', [SystemController::class, 'resetWebserverPanelPassword']);
Route::put('/system/webserver-config', [SystemController::class, 'updateWebserverConfig']);
Route::get('/system/overlay', [SystemOverlayController::class, 'show']);
Route::put('/system/overlay', [SystemOverlayController::class, 'update']);
Route::delete('/system/overlay', [SystemOverlayController::class, 'destroy']);
Route::get('/system/backup-settings', [SystemBackupSettingsController::class, 'index']);
Route::put('/system/backup-settings', [SystemBackupSettingsController::class, 'update']);
Route::get('/system/backup-key', [SystemBackupKeyController::class, 'show']);
Route::put('/system/backup-key', [SystemBackupKeyController::class, 'update']);
Route::delete('/system/backup-key/{fingerprint}', [SystemBackupKeyController::class, 'destroy']);
Route::get('/system/exim-config', [SystemController::class, 'getEximConfig']);
Route::put('/system/exim-config', [SystemController::class, 'updateEximConfig']);
Route::post('/system/exim-send-test-email', [SystemController::class, 'sendTestEmail']);
Route::get('/system/mail/failures', [SystemMailController::class, 'failures']);
// What `pae configure` changes, one area each.
Route::get('/system/engine-address', [SystemEngineAddressController::class, 'show']);
Route::put('/system/engine-address', [SystemEngineAddressController::class, 'update']);
Route::get('/system/mcp-scope', [SystemMcpScopeController::class, 'show']);
Route::put('/system/mcp-scope', [SystemMcpScopeController::class, 'update']);
Route::get('/system/prewarm', [SystemPrewarmController::class, 'show']);
Route::put('/system/prewarm', [SystemPrewarmController::class, 'update']);
Route::get('/system/recipes', [SystemRecipesController::class, 'show']);
Route::put('/system/recipes', [SystemRecipesController::class, 'update']);
Route::get('/system/sites-db', [SystemSitesDbController::class, 'show']);
Route::put('/system/sites-db', [SystemSitesDbController::class, 'update']);
Route::get('/system/telemetry', [SystemTelemetryController::class, 'show']);
Route::put('/system/telemetry', [SystemTelemetryController::class, 'update']);

Route::get('/system/ipv4-nat-maps', [SystemController::class, 'listIpv4NatMaps']);
Route::put('/system/ipv4-nat-maps', [SystemController::class, 'upsertIpv4NatMap']);
Route::delete('/system/ipv4-nat-maps/{id}', [SystemController::class, 'deleteIpv4NatMap'])->where('id', RouteId::PATTERN);
Route::post('/system/ipv4-nat-maps/rebuild', [SystemController::class, 'rebuildIpv4NatMaps']);

Route::get('/firewall/status', [FirewallController::class, 'status']);
Route::put('/firewall/enable', [FirewallController::class, 'enable']);
Route::put('/firewall/disable', [FirewallController::class, 'disable']);
Route::put('/firewall/reload', [FirewallController::class, 'reload']);
Route::get('/firewall/logs', [FirewallController::class, 'logs']);
Route::get('/firewall/trusted', [FirewallController::class, 'trusted']);
Route::post('/firewall/trusted', [FirewallController::class, 'trust']);
Route::delete('/firewall/trusted/{id}', [FirewallController::class, 'untrust']);
Route::get('/firewall/rules', [FirewallController::class, 'rules']);
Route::post('/firewall/rules', [FirewallController::class, 'addRule']);
Route::put('/firewall/rules/{id}', [FirewallController::class, 'updateRule']);
Route::delete('/firewall/rules/{id}', [FirewallController::class, 'deleteRule']);

Route::get('/metrics/current', [ServerMetricsController::class, 'current']);
Route::get('/metrics/last-5-minutes', [ServerMetricsController::class, 'last5Minutes']);
Route::get('/metrics/last-hour', [ServerMetricsController::class, 'lastHour']);
Route::get('/metrics/last-12-hours', [ServerMetricsController::class, 'last12Hours']);
Route::get('/metrics/last-hour-averages', [ServerMetricsController::class, 'lastHourAverages']);
Route::get('/metrics/history', [ServerMetricsController::class, 'history']);

Route::get('/ip/subnets', [IpController::class, 'listSubnets']);
Route::post('/ip/subnets', [IpController::class, 'addSubnet']);
Route::delete('/ip/subnets/{id}', [IpController::class, 'deleteSubnet'])->where('id', RouteId::PATTERN);
Route::get('/ip/assigned', [IpController::class, 'listAssignedIps']);
Route::post('/ip/assign', [IpController::class, 'assignIpAddress']);
Route::post('/ip/unassign', [IpController::class, 'unassignIpAddress']);

Route::get('/modsec/mode', [ModsecController::class, 'getMode']);
Route::put('/modsec/mode', [ModsecController::class, 'setMode']);
Route::get('/modsec/rulesets', [ModsecController::class, 'getRulesets']);
Route::put('/modsec/rulesets/{name}/enable', [ModsecController::class, 'enableRuleset']);
Route::put('/modsec/rulesets/{name}/disable', [ModsecController::class, 'disableRuleset']);
Route::put('/modsec/rulesets/{name}/config-files', [ModsecController::class, 'toggleConfigFiles']);
Route::get('/modsec/custom-rules', [ModsecController::class, 'getCustomRules']);
Route::put('/modsec/custom-rules', [ModsecController::class, 'setCustomRules']);
Route::get('/modsec/audit-log/files', [ModsecController::class, 'listAuditLogFiles']);
Route::get('/modsec/audit-log/files/{filename}', [ModsecController::class, 'downloadAuditLogFile']);
Route::get('/modsec/audit-log/files/{filename}/tail', [ModsecController::class, 'tailAuditLogFile']);

Route::post('/lighthouse/generate-report', [LighthouseController::class, 'generateReport']);
