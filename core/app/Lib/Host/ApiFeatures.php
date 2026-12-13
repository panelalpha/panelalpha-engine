<?php

namespace App\Lib\Host;

/**
 * What this engine's API can do that an older one cannot, for a client that
 * talks to engines of several versions (GET /system/info `features`).
 */
final class ApiFeatures
{
    /**
     * POST /projects takes the typed body with `source` and GET returns it; PUT /projects/{username}/source,
     * POST /uploads and POST /vault/deploy-keys exist.
     */
    public const PROJECT_SOURCE = 'project_source';

    /** PUT /projects/{username}/source takes a `project` source and fills an empty project with a copy of it. */
    public const PROJECT_SOURCE_ATTACH_COPY = 'project_source_attach_copy';

    /** PUT /projects/{username}/wp/auto-update takes `plugin_items` and `theme_items` for single plugins and themes. */
    public const WP_AUTO_UPDATE_ITEMS = 'wp_auto_update_items';

    /**
     * WordPress migrations run on PanelAlpha Migrator 1.2.1 or later, which the engine installs itself on the source
     * (through its wp-admin) and on the new site; there is no manual_plugin and no plugin package endpoint.
     */
    public const WORDPRESS_MIGRATION_DIRECTORY_PLUGIN = 'wordpress_migration_directory_plugin';

    /** POST /projects/{username}/backups/{id}/restore-into takes the new project's `limits` and `settings`. */
    public const BACKUP_RESTORE_INTO = 'backup_restore_into';

    /**
     * POST /projects/{username}/backups/{id}/restore-into takes a PHP hosting backup, WordPress included, and a
     * container backup holding databases beside its application database.
     */
    public const BACKUP_RESTORE_INTO_CLASSIC = 'backup_restore_into_classic';

    /**
     * DELETE /projects/{username} takes `keep_backups`, and GET /backups/kept, GET and DELETE /backups/kept/{id} and
     * `deleted_project_backup_days` in /system/backup-settings exist.
     */
    public const BACKUP_KEEP_ON_DELETE = 'backup_keep_on_delete';

    /** POST /backups/kept/{id}/restore-into restores a backup kept from a deleted project into a new project. */
    public const BACKUP_KEPT_RESTORE_INTO = 'backup_kept_restore_into';

    /**
     * POST /projects/{username}/templates, GET /backup-containers/{container}/templates[/{name}] and DELETE
     * /backup-containers/{container}/templates/{name} exist, and POST /projects and PUT /projects/{username}/source take
     * a `template` source.
     */
    public const BACKUP_TEMPLATES = 'backup_templates';

    /**
     * GET /backup-containers/{container}/stored-backups[/{project}/{backup}] exist, and POST /projects and PUT
     * /projects/{username}/source take a `backup` source: a project's backup read from the store by its manifest,
     * whichever engine wrote it.
     */
    public const BACKUP_SOURCE_STORED = 'backup_source_stored';

    /** POST and PUT /backup-containers take `read_only`; a write into, or a delete from, such a store answers 409. */
    public const BACKUP_CONTAINER_READ_ONLY = 'backup_container_read_only';

    /** /system/backup-key exists: with a key set the secret values of manifest.json are sealed, and a restore without it is 409 `backup_key_mismatch`. */
    public const BACKUP_MANIFEST_KEY = 'backup_manifest_key';

    /** PUT /system/backup-key takes `current`: false adds the key for reading only; an engine without this ignores it and makes the key current. */
    public const BACKUP_KEY_READING_ONLY = 'backup_key_reading_only';

    /** /projects/{username}/pgsql/ manages PostgreSQL databases; while the server is off every call there is 409 `pgsql_not_enabled`. */
    public const PGSQL_DATABASES = 'pgsql_databases';

    /** GET /projects/{username}/metrics/history carries the project's disk use per hour beside its CPU and memory. */
    public const PROJECT_DISK_HISTORY = 'project_disk_history';

    /** GET /projects/{username}/ip-access, POST /projects/{username}/ip-access/rules and DELETE /projects/{username}/ip-access/rules/{id} exist. */
    public const SITE_IP_ACCESS = 'site_ip_access';

    /** PUT /projects/{username}/password takes `site_username`, which visitors must then give with the password. */
    public const SITE_PASSWORD_USERNAME = 'site_password_username';

    /**
     * PUT /projects/{username}/file-logins/disable and enable exist, and a suspend also turns the project's FTP and SFTP
     * logins off.
     */
    public const PROJECT_FILE_LOGINS = 'project_file_logins';

    /** @var list<string> */
    public const ALL = [
        self::PROJECT_SOURCE,
        self::PROJECT_SOURCE_ATTACH_COPY,
        self::WP_AUTO_UPDATE_ITEMS,
        self::WORDPRESS_MIGRATION_DIRECTORY_PLUGIN,
        self::BACKUP_RESTORE_INTO,
        self::BACKUP_RESTORE_INTO_CLASSIC,
        self::BACKUP_KEEP_ON_DELETE,
        self::BACKUP_KEPT_RESTORE_INTO,
        self::BACKUP_TEMPLATES,
        self::BACKUP_SOURCE_STORED,
        self::BACKUP_CONTAINER_READ_ONLY,
        self::BACKUP_MANIFEST_KEY,
        self::BACKUP_KEY_READING_ONLY,
        self::PGSQL_DATABASES,
        self::PROJECT_DISK_HISTORY,
        self::SITE_IP_ACCESS,
        self::SITE_PASSWORD_USERNAME,
        self::PROJECT_FILE_LOGINS,
    ];
}
