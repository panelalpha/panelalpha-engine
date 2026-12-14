<?php

// The MCP tool name for every documented API operation, keyed by "VERB /path".
//
// These names are written out by hand rather than derived from the URL, because
// they are the client-facing contract: an assistant picks a tool by its name, and
// a name that changes because someone reshuffled a route breaks saved prompts and
// tool allow-lists. Deriving them also produced the shape this file exists to get
// rid of -- get_users_by_username_mysql_databases_by_dbname, which spells out the
// parameters the caller is going to pass anyway.
//
// The convention is <resource>_<action>, resource singular:
//
//   project_suspend        not  update_users_by_username_suspend
//   mysql_database_get     not  get_users_by_username_mysql_databases_by_dbname
//
// Actions settle on a small vocabulary so the same idea reads the same way
// everywhere: list, get, create, update, delete -- plus the operation's own verb
// where the endpoint does something specific (suspend, clone, rename, install).
// Parameters never appear in a name.
//
// `php artisan mcp:tool:generate` reads this file and fails loudly on an
// operation that is missing from it or on an entry that no longer matches a
// route, so adding an endpoint is a deliberate naming decision rather than an
// accident.

return [
    // Projects -- one hosting account with its container, domains, databases and
    // files. The API's legacy name for it is "user".
    'GET /projects' => 'project_list',
    'POST /projects' => 'project_create',
    // The legacy synchronous spelling of create: same body as POST /projects,
    // but the deploy runs inside the request (and can stream as ndjson) and
    // the resource comes back instead of a task. Documented on purpose, so a
    // client that cannot poll tasks has a create -- and named, because an
    // operation without a name blocks generation of everything else. A
    // project by its other name would trip the naming test, so it is
    // `project_create_sync`: one more word for the one real difference.
    'POST /users' => 'project_create_sync',
    'GET /projects/all' => 'project_list_all',
    'POST /projects/verify-new-username' => 'project_verify_name',
    'GET /projects/{username}' => 'project_get',
    'PUT /projects/{username}' => 'project_update',
    'DELETE /projects/{username}' => 'project_delete',
    'POST /projects/{username}/clone' => 'project_clone',
    'POST /projects/{username}/staging' => 'project_staging',
    'POST /projects/{username}/push' => 'project_push',
    'GET /projects/{username}/push/diff' => 'project_push_diff',
    'POST /projects/{username}/deploy-archive' => 'project_deploy_archive',
    'POST /projects/{username}/rebuild' => 'project_rebuild',
    'POST /projects/{username}/source' => 'project_source_attach',
    // The typed source of POST /projects, set on a project that exists.
    'PUT /projects/{username}/source' => 'project_source_set',
    'PUT /projects/{username}/suspend' => 'project_suspend',
    'PUT /projects/{username}/unsuspend' => 'project_unsuspend',
    'PUT /projects/{username}/file-logins/disable' => 'project_file_logins_disable',
    'PUT /projects/{username}/file-logins/enable' => 'project_file_logins_enable',
    'PUT /projects/{username}/password' => 'project_password_set',
    'GET /projects/{username}/overlay' => 'project_overlay_get',
    'PUT /projects/{username}/overlay' => 'project_overlay_set',
    'DELETE /projects/{username}/overlay' => 'project_overlay_delete',
    'DELETE /projects/{username}/password' => 'project_password_unset',
    'GET /projects/{username}/ip-access' => 'ip_access_list',
    'POST /projects/{username}/ip-access/rules' => 'ip_access_rule_add',
    'DELETE /projects/{username}/ip-access/rules/{id}' => 'ip_access_rule_delete',
    'GET /projects/{username}/maintenance' => 'project_maintenance_get',
    'PUT /projects/{username}/maintenance' => 'project_maintenance_set',
    'DELETE /projects/{username}/maintenance' => 'project_maintenance_unset',
    'GET /projects/{username}/usage' => 'project_usage',
    'GET /projects/{username}/metrics/history' => 'project_metrics_history',
    'GET /projects/{username}/bandwidth' => 'project_bandwidth',
    'GET /projects/{username}/domains/{domain}/bandwidth' => 'domain_bandwidth',
    'GET /projects/{username}/domains/{domain}/visitors' => 'domain_visitors',
    'GET /projects/{username}/domains/{domain}/visitors/{dimension}' => 'domain_visitors_breakdown',

    // Deploy
    'POST /projects/{username}/deploy-cancel' => 'deploy_cancel',
    'GET /projects/{username}/deploy-log' => 'deploy_log_get',
    'GET /projects/{username}/deploys' => 'deploy_list',
    'GET /projects/{username}/deploys/{deploy}/log' => 'deploy_log_read',
    // Not tied to a project: it reads a repository, a path or an account's
    // files and reports what would be deployed.
    'POST /source/inspect' => 'source_inspect',
    // The branches and tags of a remote, before any project exists.
    'POST /source/refs' => 'source_refs',
    // The same report for a project that already has files, plus the snapshot
    // its last deploy froze and where the two now disagree. One verb for both
    // questions: source_inspect takes a repository, project_inspect takes an
    // account, and they answer in the same fields.
    'GET /projects/{username}/inspect' => 'project_inspect',

    // Domains
    'GET /projects/{username}/domains' => 'domain_list',
    'POST /projects/{username}/domains' => 'domain_create',
    'GET /projects/{username}/domains/{domain}' => 'domain_get',
    'PUT /projects/{username}/domains/{domain}' => 'domain_update',
    'DELETE /projects/{username}/domains/{domain}' => 'domain_delete',
    'GET /projects/{username}/domains/{domain}/mail-dns' => 'domain_mail_dns_get',

    // Project settings -- values the engine holds for a project, such as the
    // Cloudflare API token a cloudflare tunnel needs. Secrets read back
    // redacted.
    'GET /projects/{username}/settings' => 'project_setting_list',
    'GET /projects/{username}/env-vars' => 'env_var_list',
    'PUT /projects/{username}/env-vars' => 'env_var_set',
    'GET /projects/{username}/settings/{key}' => 'project_setting_get',
    'PUT /projects/{username}/settings/{key}' => 'project_setting_set',
    'DELETE /projects/{username}/settings/{key}' => 'project_setting_delete',

    // Tunnels -- a public hostname that reaches a domain with no DNS record of
    // the operator's own.
    'GET /projects/{username}/domains/{domain}/tunnels' => 'tunnel_list',
    'POST /projects/{username}/domains/{domain}/tunnels' => 'tunnel_create',
    'DELETE /projects/{username}/domains/{domain}/tunnels/{hostname}' => 'tunnel_delete',
    // CDN -- Cloudflare's cache and zone settings for one domain, driven with
    // the project's own API token.
    'GET /projects/{username}/domains/{domain}/cdn' => 'cdn_get',
    'POST /projects/{username}/domains/{domain}/cdn/purge' => 'cdn_purge',
    'PUT /projects/{username}/domains/{domain}/cdn/security-level' => 'cdn_security_level_set',
    // Looks a domain up server-wide, without knowing which project owns it --
    // hence "find" rather than "get".
    'GET /domains/{domain}' => 'domain_find',
    'GET /domains/{domain}/php-version' => 'domain_php_version_get',
    'PUT /domains/{domain}/php-version' => 'domain_php_version_set',
    'GET /domains/{domain}/php-directives' => 'domain_php_directives_get',
    'PUT /domains/{domain}/php-directives' => 'domain_php_directives_set',
    'GET /projects/{username}/domains/{domain}/log-files' => 'domain_log_list',
    'GET /projects/{username}/domains/{domain}/log-files/{filename}' => 'domain_log_download',

    // ACME HTTP-01 challenges
    'GET /domains/{domain}/http-acme-challenges' => 'acme_challenge_list',
    'POST /domains/{domain}/http-acme-challenges' => 'acme_challenge_create',
    'DELETE /domains/{domain}/http-acme-challenges' => 'acme_challenge_delete_all',
    'GET /domains/{domain}/http-acme-challenges/{token}' => 'acme_challenge_get',
    'DELETE /domains/{domain}/http-acme-challenges/{token}' => 'acme_challenge_delete',

    // SSL certificates
    'GET /projects/{username}/domains/installed-ssl-certs' => 'ssl_cert_list',
    'GET /projects/{username}/domains/{domain}/installed-ssl-cert' => 'ssl_cert_get',
    'GET /projects/{username}/domains/{domain}/ssl-check' => 'ssl_check',
    'PUT /projects/{username}/domains/{domain}/install-ssl-cert' => 'ssl_cert_install',
    'DELETE /projects/{username}/domains/{domain}/installed-ssl-cert' => 'ssl_cert_remove',
    'POST /projects/{username}/domains/{domain}/request-ssl-cert' => 'ssl_cert_request',

    // FTP and SFTP accounts
    'GET /projects/{username}/ftp-accounts' => 'ftp_account_list',
    'POST /projects/{username}/ftp-accounts' => 'ftp_account_create',
    'PUT /projects/{username}/ftp-accounts/{ftpUser}' => 'ftp_account_update',
    'DELETE /projects/{username}/ftp-accounts/{ftpUser}' => 'ftp_account_delete',
    'GET /projects/{username}/sftp-accounts' => 'sftp_account_list',
    'POST /projects/{username}/sftp-accounts' => 'sftp_account_create',
    'PUT /projects/{username}/sftp-accounts/{sftpUser}' => 'sftp_account_update',
    'DELETE /projects/{username}/sftp-accounts/{sftpUser}' => 'sftp_account_delete',
    'POST /projects/{username}/sftp-accounts/{sftpUser}/kill-sessions' => 'sftp_session_kill',
    'POST /projects/{username}/sftp-accounts/kill-sessions' => 'sftp_session_kill_all',

    // MySQL. These "users" are MySQL accounts, not projects.
    'GET /projects/{username}/mysql/databases' => 'mysql_database_list',
    'POST /projects/{username}/mysql/databases' => 'mysql_database_create',
    'GET /projects/{username}/mysql/databases/{dbname}' => 'mysql_database_get',
    'DELETE /projects/{username}/mysql/databases/{dbname}' => 'mysql_database_delete',
    'PUT /projects/{username}/mysql/databases/{dbname}/rename' => 'mysql_database_rename',
    'POST /projects/{username}/mysql/databases/{dbname}/import' => 'mysql_database_import',
    'POST /projects/{username}/mysql/databases/{dbname}/export' => 'mysql_database_export',
    'GET /projects/{username}/mysql/users' => 'mysql_user_list',
    'POST /projects/{username}/mysql/users' => 'mysql_user_create',
    'GET /projects/{username}/mysql/users/{dbuser}' => 'mysql_user_get',
    'DELETE /projects/{username}/mysql/users/{dbuser}' => 'mysql_user_delete',
    'PUT /projects/{username}/mysql/users/{dbuser}/rename' => 'mysql_user_rename',
    'PUT /projects/{username}/mysql/users/{dbuser}/change-password' => 'mysql_user_change_password',
    'GET /projects/{username}/mysql/privileges/{dbuser}/{dbname}' => 'mysql_privileges_get',
    'PUT /projects/{username}/mysql/privileges/{dbuser}/{dbname}' => 'mysql_privileges_set',
    'DELETE /projects/{username}/mysql/privileges/{dbuser}/{dbname}' => 'mysql_privileges_revoke',
    'GET /projects/{username}/mysql/server-info' => 'mysql_server_info',
    'POST /projects/{username}/mysql/phpmyadmin-sso-token' => 'phpmyadmin_sso_token_create',

    // PostgreSQL. As above, these "users" are PostgreSQL accounts, not projects.
    'GET /projects/{username}/pgsql/databases' => 'pgsql_database_list',
    'POST /projects/{username}/pgsql/databases' => 'pgsql_database_create',
    'GET /projects/{username}/pgsql/databases/{dbname}' => 'pgsql_database_get',
    'DELETE /projects/{username}/pgsql/databases/{dbname}' => 'pgsql_database_delete',
    'PUT /projects/{username}/pgsql/databases/{dbname}/rename' => 'pgsql_database_rename',
    'GET /projects/{username}/pgsql/users' => 'pgsql_user_list',
    'POST /projects/{username}/pgsql/users' => 'pgsql_user_create',
    'GET /projects/{username}/pgsql/users/{dbuser}' => 'pgsql_user_get',
    'DELETE /projects/{username}/pgsql/users/{dbuser}' => 'pgsql_user_delete',
    'PUT /projects/{username}/pgsql/users/{dbuser}/rename' => 'pgsql_user_rename',
    'PUT /projects/{username}/pgsql/users/{dbuser}/change-password' => 'pgsql_user_change_password',
    'GET /projects/{username}/pgsql/privileges/{dbuser}/{dbname}' => 'pgsql_privileges_get',
    'PUT /projects/{username}/pgsql/privileges/{dbuser}/{dbname}' => 'pgsql_privileges_set',
    'DELETE /projects/{username}/pgsql/privileges/{dbuser}/{dbname}' => 'pgsql_privileges_revoke',
    'GET /projects/{username}/pgsql/server-info' => 'pgsql_server_info',

    // Cron jobs
    'GET /projects/{username}/cron-jobs' => 'cron_job_list',
    'POST /projects/{username}/cron-jobs' => 'cron_job_create',
    'PUT /projects/{username}/cron-jobs/{hash}' => 'cron_job_update',
    'DELETE /projects/{username}/cron-jobs/{hash}' => 'cron_job_delete',

    // Files. mv/cp/put-contents are named for what they do, not for the shell
    // command the route borrowed its spelling from.
    'GET /projects/{username}/files/exists' => 'file_exists',
    'GET /projects/{username}/files/stat' => 'file_stat',
    'GET /projects/{username}/files/list' => 'file_list',
    'GET /projects/{username}/files/download' => 'file_download',
    'POST /projects/{username}/files/upload' => 'file_upload',
    'DELETE /projects/{username}/files/remove' => 'file_delete',
    'POST /projects/{username}/files/mkdir' => 'file_mkdir',
    'POST /projects/{username}/files/zip' => 'file_zip',
    'POST /projects/{username}/files/unzip' => 'file_unzip',
    'POST /projects/{username}/files/move-contents' => 'file_move_contents',
    'POST /projects/{username}/files/fetch' => 'file_fetch',
    'PUT /projects/{username}/files/chmod' => 'file_chmod',
    'PUT /projects/{username}/files/mv' => 'file_move',
    'PUT /projects/{username}/files/cp' => 'file_copy',
    'PUT /projects/{username}/files/put-contents' => 'file_write',

    // Git. Site-directory porcelain on a project path. Not the clone that
    // happened at deploy time — those accounts are managed_by=deploy and
    // mutate through project_rebuild.
    'GET /projects/{username}/git/status' => 'git_status',
    'GET /projects/{username}/git/branches' => 'git_branches',
    'GET /projects/{username}/git/commits' => 'git_commits',
    'POST /projects/{username}/git/connect' => 'git_connect',
    'POST /projects/{username}/git/disconnect' => 'git_disconnect',
    'PUT /projects/{username}/git/change-branch' => 'git_change_branch',
    'PUT /projects/{username}/git/update-credentials' => 'git_update_credentials',
    'POST /projects/{username}/git/pull' => 'git_pull',
    'POST /projects/{username}/git/push' => 'git_push',
    'POST /projects/{username}/git/revert' => 'git_revert',
    'POST /projects/{username}/git/deploy-key' => 'git_deploy_key_create',
    'GET /projects/{username}/git/deploy-key' => 'git_deploy_key_show',
    'DELETE /projects/{username}/git/deploy-key' => 'git_deploy_key_delete',
    'POST /projects/{username}/git/deploy-hook' => 'git_deploy_hook_create',
    'GET /projects/{username}/git/deploy-hook' => 'git_deploy_hook_show',
    'POST /projects/{username}/git/deploy-hook/rotate' => 'git_deploy_hook_rotate',
    'DELETE /projects/{username}/git/deploy-hook' => 'git_deploy_hook_delete',

    // WP-CLI
    'POST /projects/{username}/wp/command' => 'wp_cli_run',

    // WP-CLI named plugin operations
    'GET /projects/{username}/wp/plugins' => 'wp_plugin_list',
    'GET /projects/{username}/wp/plugins/search' => 'wp_plugin_search',
    'GET /projects/{username}/wp/plugins/{plugin}' => 'wp_plugin_get',
    'GET /projects/{username}/wp/plugins/{plugin}/installed' => 'wp_plugin_is_installed',
    'POST /projects/{username}/wp/plugins/install' => 'wp_plugin_install',
    'POST /projects/{username}/wp/plugins/{plugin}/activate' => 'wp_plugin_activate',
    'POST /projects/{username}/wp/plugins/{plugin}/deactivate' => 'wp_plugin_deactivate',
    'POST /projects/{username}/wp/plugins/{plugin}/update' => 'wp_plugin_update',
    'DELETE /projects/{username}/wp/plugins/{plugin}' => 'wp_plugin_delete',

    // WP-CLI named theme operations
    'GET /projects/{username}/wp/themes' => 'wp_theme_list',
    'GET /projects/{username}/wp/themes/search' => 'wp_theme_search',
    'GET /projects/{username}/wp/themes/{theme}' => 'wp_theme_get',
    'GET /projects/{username}/wp/themes/{theme}/installed' => 'wp_theme_is_installed',
    'POST /projects/{username}/wp/themes/install' => 'wp_theme_install',
    'POST /projects/{username}/wp/themes/{theme}/activate' => 'wp_theme_activate',
    'POST /projects/{username}/wp/themes/{theme}/update' => 'wp_theme_update',
    'DELETE /projects/{username}/wp/themes/{theme}' => 'wp_theme_delete',

    // WP-CLI named user operations
    'GET /projects/{username}/wp/users' => 'wp_user_list',
    'POST /projects/{username}/wp/users' => 'wp_user_create',
    'PUT /projects/{username}/wp/users/{user}' => 'wp_user_update',
    'PUT /projects/{username}/wp/users/{user}/password' => 'wp_user_password_set',
    'DELETE /projects/{username}/wp/users/{user}' => 'wp_user_delete',
    'GET /projects/{username}/wp/users/{user}/application-passwords' => 'wp_app_password_list',
    'POST /projects/{username}/wp/users/{user}/application-passwords' => 'wp_app_password_create',
    'DELETE /projects/{username}/wp/users/{user}/application-passwords/{uuid}' => 'wp_app_password_delete',
    'POST /projects/{username}/wp/users/{user}/sso' => 'wp_user_sso_create',

    // WP-CLI named core operations
    'GET /projects/{username}/wp/core' => 'wp_core_status',
    'GET /projects/{username}/wp/core/updates' => 'wp_core_check_update',
    'POST /projects/{username}/wp/core/download' => 'wp_core_download',
    'POST /projects/{username}/wp/core/install' => 'wp_core_install',
    'POST /projects/{username}/wp/core/update' => 'wp_core_update',

    // WP-CLI named maintenance and cache operations
    'GET /projects/{username}/wp/maintenance' => 'wp_maintenance_get',
    'PUT /projects/{username}/wp/maintenance' => 'wp_maintenance_set',
    'POST /projects/{username}/wp/cache/flush' => 'wp_cache_flush',

    // WP-CLI named configuration operations
    'GET /projects/{username}/wp/config' => 'wp_config_list',
    'POST /projects/{username}/wp/config' => 'wp_config_create',
    'GET /projects/{username}/wp/config/{constant}' => 'wp_config_get',
    'PUT /projects/{username}/wp/config/{constant}' => 'wp_config_set',
    'DELETE /projects/{username}/wp/config/{constant}' => 'wp_config_delete',
    'GET /projects/{username}/wp/auto-update' => 'wp_auto_update_get',
    'PUT /projects/{username}/wp/auto-update' => 'wp_auto_update_set',
    'GET /projects/{username}/wp/options' => 'wp_option_list',
    'GET /projects/{username}/wp/options/{option}' => 'wp_option_get',
    'PUT /projects/{username}/wp/options/{option}' => 'wp_option_set',
    'POST /projects/{username}/wp/search-replace' => 'wp_search_replace',
    'PUT /projects/{username}/wp/language' => 'wp_language_set',
    'POST /projects/{username}/wp/database/export' => 'wp_database_export',
    'POST /projects/{username}/wp/database/import' => 'wp_database_import',

    // Shell access to a project's container: one command per call, run as the
    // project user. Dind projects only.
    'POST /projects/{username}/ssh/command' => 'ssh_run',

    // PHP
    'GET /php/available-versions' => 'php_version_list',
    'GET /projects/{username}/php/custom-ini-settings' => 'php_ini_get',
    'PUT /projects/{username}/php/custom-ini-settings' => 'php_ini_set',
    'GET /projects/{username}/php/error-log' => 'php_error_log_get',

    // Containers. The project action drives every service in the project's
    // compose stack; the service action drives one of them.
    'GET /projects/{username}/containers' => 'container_list',
    'GET /projects/{username}/containers/metrics' => 'container_metrics',
    'POST /projects/{username}/containers/action' => 'container_project_action',
    'POST /projects/{username}/containers/{service}/action' => 'container_service_action',
    'GET /projects/{username}/containers/{service}/logs' => 'container_service_logs',

    // The deployed application (WordPress and friends). These "users" are
    // accounts inside that application, not projects.
    'GET /projects/{username}/app/health' => 'app_health_check',
    'GET /projects/{username}/app-credentials' => 'app_credentials_get',
    'GET /projects/{username}/app/info' => 'app_info',
    'POST /projects/{username}/app/install' => 'app_install',
    'GET /projects/{username}/app/roles' => 'app_role_list',
    'GET /projects/{username}/app/users' => 'app_user_list',
    'POST /projects/{username}/app/users' => 'app_user_create',
    'DELETE /projects/{username}/app/users/{userId}' => 'app_user_delete',
    'PUT /projects/{username}/app/users/{userId}/password' => 'app_user_reset_password',
    'POST /projects/{username}/app/users/{userId}/sso' => 'app_user_sso_create',

    // Reverse proxy rules
    'GET /proxy-rules' => 'proxy_rule_list',
    'POST /proxy-rules' => 'proxy_rule_create',
    'GET /proxy-rules/{id}' => 'proxy_rule_get',
    'PUT /proxy-rules/{id}' => 'proxy_rule_update',
    'DELETE /proxy-rules/{id}' => 'proxy_rule_delete',

    // Secret Vault
    // A secret pasted into a browser form, then referenced from API calls as
    // `vault:<key>` in the field that would otherwise carry it (git_token,
    // env_vars values). The whole point is that the secret never passes
    // through the agent's conversation: `create` hands back a `vault:<key>`
    // plus a form URL, the customer pastes there. `status` is what an agent
    // polls to wait for the paste; `delete` is cleanup and revocation. The
    // secret itself is never returned by any of these.
    //
    // `scope: project` entries belong to the first project given them;
    // `scope: global` ones to any project that names them. `config` lists
    // the globals.
    'POST /vault/secrets' => 'vault_secret_create',
    'GET /vault/secrets' => 'vault_secret_list',
    'GET /vault/secrets/{ref}' => 'vault_secret_status',
    'DELETE /vault/secrets/{ref}' => 'vault_secret_delete',
    'GET /vault/config' => 'vault_config_get',
    // An SSH deploy key the vault generates, for a create with an SSH remote.
    'POST /vault/deploy-keys' => 'vault_deploy_key_create',

    // Archives uploaded before their project exists
    'POST /uploads' => 'upload_create',
    'GET /uploads/{id}' => 'upload_get',
    'DELETE /uploads/{id}' => 'upload_delete',

    // System
    // Files a bug against the engine over the telemetry channel. `create`
    // rather than `send`: it is queued here and shipped by the scheduler, and
    // a name promising delivery would be a name that lies.
    'POST /bug-reports' => 'bug_report_create',

    'GET /system/info' => 'system_info',
    'GET /system/api-access' => 'system_api_access_list',
    'PUT /system/api-access/{project}' => 'system_api_access_allow',
    'POST /system/api-access/{project}/rotate' => 'system_api_access_rotate',
    'DELETE /system/api-access/{project}' => 'system_api_access_deny',
    'GET /system/egress' => 'system_egress_list',
    'DELETE /system/egress/{owner}' => 'system_egress_unblock',
    // Cache registry base images: the operator's own, and the engine's catalogue (listed only).
    'GET /system/images' => 'system_image_list',
    'POST /system/images' => 'system_image_create',
    'GET /system/images/{id}' => 'system_image_get',
    'PUT /system/images/{id}' => 'system_image_update',
    'POST /system/images/{id}/refresh' => 'system_image_refresh',
    'DELETE /system/images/{id}' => 'system_image_delete',
    'GET /system/build-caches' => 'system_build_cache_list',
    'POST /system/build-caches' => 'system_build_cache_build',
    'DELETE /system/build-caches' => 'system_build_cache_remove',
    'GET /system/update' => 'system_update_check',
    'PUT /system/update' => 'system_update',
    'GET /system/panel-edition' => 'panel_edition_status',
    'PUT /system/panel-edition' => 'panel_edition_switch',
    'GET /system/webserver' => 'system_webserver_get',
    'PUT /system/proxy-server' => 'system_proxy_server_set',
    'PUT /system/php-webserver' => 'system_php_webserver_set',
    // Deprecated: PUT /system/php-webserver. Its name stays, as saved prompts and allow-lists use it.
    'PUT /system/change-webserver' => 'system_webserver_change',
    'PUT /system/webserver-config' => 'system_webserver_config_set',
    'PUT /system/reset-webserver-panel-password' => 'system_webserver_password_reset',
    'GET /system/overlay' => 'system_overlay_get',
    'PUT /system/overlay' => 'system_overlay_set',
    'DELETE /system/overlay' => 'system_overlay_delete',
    'GET /system/backup-settings' => 'system_backup_settings_get',
    'PUT /system/backup-settings' => 'system_backup_settings_set',
    'GET /system/backup-key' => 'system_backup_key_get',
    'PUT /system/backup-key' => 'system_backup_key_set',
    'DELETE /system/backup-key/{fingerprint}' => 'system_backup_key_delete',
    'GET /system/ssl-config' => 'system_ssl_config_get',
    'PUT /system/ssl-config' => 'system_ssl_config_set',
    'PUT /system/engine-certificate' => 'system_engine_cert_request',
    'GET /system/exim-config' => 'system_exim_config_get',
    'PUT /system/exim-config' => 'system_exim_config_set',
    'POST /system/exim-send-test-email' => 'system_test_email_send',
    'GET /system/mail/failures' => 'system_mail_failure_list',
    // What `pae configure` changes, one area each: in the engine database over .env-core, except the site database's
    // sizes, which compose reads and the root broker writes.
    'GET /system/engine-address' => 'system_engine_address_get',
    'PUT /system/engine-address' => 'system_engine_address_set',
    'GET /system/prewarm' => 'system_prewarm_get',
    'PUT /system/prewarm' => 'system_prewarm_set',
    'GET /system/recipes' => 'system_recipes_get',
    'PUT /system/recipes' => 'system_recipes_set',
    'GET /system/sites-db' => 'system_sites_db_get',
    'PUT /system/sites-db' => 'system_sites_db_set',
    'GET /system/telemetry' => 'system_telemetry_get',
    'PUT /system/telemetry' => 'system_telemetry_set',

    // Server metrics
    'GET /metrics/current' => 'metrics_current',
    'GET /metrics/last-5-minutes' => 'metrics_last_5_minutes',
    'GET /metrics/last-hour' => 'metrics_last_hour',
    'GET /metrics/last-12-hours' => 'metrics_last_12_hours',
    'GET /metrics/last-hour-averages' => 'metrics_last_hour_averages',
    'GET /metrics/history' => 'metrics_history',

    // Host firewall
    'GET /firewall/status' => 'firewall_status',
    'PUT /firewall/enable' => 'firewall_enable',
    'PUT /firewall/disable' => 'firewall_disable',
    'PUT /firewall/reload' => 'firewall_reload',
    'GET /firewall/logs' => 'firewall_log_list',
    'GET /firewall/trusted' => 'firewall_trusted_list',
    'POST /firewall/trusted' => 'firewall_trusted_add',
    'DELETE /firewall/trusted/{id}' => 'firewall_trusted_delete',
    'GET /firewall/rules' => 'firewall_rule_list',
    'POST /firewall/rules' => 'firewall_rule_create',
    'PUT /firewall/rules/{id}' => 'firewall_rule_update',
    'DELETE /firewall/rules/{id}' => 'firewall_rule_delete',

    // IP management
    'GET /ip/subnets' => 'ip_subnet_list',
    'POST /ip/subnets' => 'ip_subnet_create',
    'DELETE /ip/subnets/{id}' => 'ip_subnet_delete',
    'GET /ip/assigned' => 'ip_assigned_list',
    'POST /ip/assign' => 'ip_assign',
    'POST /ip/unassign' => 'ip_unassign',

    // ModSecurity
    'GET /modsec/mode' => 'modsec_mode_get',
    'PUT /modsec/mode' => 'modsec_mode_set',
    'GET /modsec/rulesets' => 'modsec_ruleset_list',
    'PUT /modsec/rulesets/{name}/enable' => 'modsec_ruleset_enable',
    'PUT /modsec/rulesets/{name}/disable' => 'modsec_ruleset_disable',
    'PUT /modsec/rulesets/{name}/config-files' => 'modsec_ruleset_configs_set',
    'GET /modsec/custom-rules' => 'modsec_custom_rules_get',
    'PUT /modsec/custom-rules' => 'modsec_custom_rules_set',
    'GET /modsec/audit-log/files' => 'modsec_audit_log_list',
    'GET /modsec/audit-log/files/{filename}' => 'modsec_audit_log_download',
    'GET /modsec/audit-log/files/{filename}/tail' => 'modsec_audit_log_tail',

    // Lighthouse
    'POST /lighthouse/generate-report' => 'lighthouse_report_create',

    // Tasks
    'GET /tasks' => 'task_list',
    'GET /tasks/{id}' => 'task_get',
    'GET /tasks/{id}/logs' => 'task_log_list',
    'POST /tasks/{id}/cancel' => 'task_cancel',

    // Backup containers
    'GET /backup-containers' => 'backup_container_list',
    'POST /backup-containers' => 'backup_container_create',
    'GET /backup-containers/{id}' => 'backup_container_get',
    'PUT /backup-containers/{id}' => 'backup_container_update',
    'DELETE /backup-containers/{id}' => 'backup_container_delete',
    'POST /backup-containers/{id}/test' => 'backup_container_test',

    // Project backups
    'GET /projects/{username}/backups' => 'backup_list',
    'POST /projects/{username}/backups' => 'backup_create',
    'GET /projects/{username}/backups/{id}' => 'backup_get',
    'GET /projects/{username}/backups/{id}/items/{item}/download' => 'backup_item_download',
    'POST /projects/{username}/backups/{id}/restore' => 'backup_restore',
    'POST /projects/{username}/backups/{id}/restore-into' => 'backup_restore_into',
    'DELETE /projects/{username}/backups/{id}' => 'backup_delete',
    'GET /projects/{username}/backup-schedule' => 'backup_schedule_get',
    'PUT /projects/{username}/backup-schedule' => 'backup_schedule_set',
    'DELETE /projects/{username}/backup-schedule' => 'backup_schedule_delete',
    // Backups a project delete kept (keep_backups); they have no project any more.
    'GET /backups/kept' => 'kept_backup_list',
    'GET /backups/kept/{id}' => 'kept_backup_get',
    'DELETE /backups/kept/{id}' => 'kept_backup_delete',
    'POST /backups/kept/{id}/restore-into' => 'kept_backup_restore_into',
    // Named templates in a backup store; no row of this engine records them.
    'POST /projects/{username}/templates' => 'template_create',
    'GET /backup-containers/{container}/templates' => 'template_list',
    'GET /backup-containers/{container}/templates/{name}' => 'template_get',
    'DELETE /backup-containers/{container}/templates/{name}' => 'template_delete',
    // Project backups in a backup store, read by their manifests whichever engine wrote them.
    'GET /backup-containers/{container}/stored-backups' => 'stored_backup_list',
    'GET /backup-containers/{container}/stored-backups/{project}/{backup}' => 'stored_backup_get',

    // WordPress site migrations. username here is the wp-admin account on the
    // source site, not a hosting project name.
    'POST /wordpress/migrations' => 'wordpress_migration_create',
    'POST /wordpress/migrations/test' => 'wordpress_migration_test',
    'GET /wordpress/migrations/{id}' => 'wordpress_migration_get',
    'POST /wordpress/migrations/{id}/resume' => 'wordpress_migration_resume',
    'POST /wordpress/migrations/{id}/cancel' => 'wordpress_migration_cancel',
    'DELETE /wordpress/migrations/{id}' => 'wordpress_migration_delete',
];
