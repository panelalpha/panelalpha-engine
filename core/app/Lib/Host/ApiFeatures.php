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

    /** @var list<string> */
    public const ALL = [self::PROJECT_SOURCE, self::PROJECT_SOURCE_ATTACH_COPY, self::WP_AUTO_UPDATE_ITEMS];
}
