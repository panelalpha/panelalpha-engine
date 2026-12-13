<?php

namespace App\Http\Controllers\User\Wp;

use App\Http\Requests\Wp\WpPluginGetRequest;
use App\Http\Requests\Wp\WpPluginInstallRequest;
use App\Http\Requests\Wp\WpPluginListRequest;
use App\Http\Requests\Wp\WpPluginPathRequest;
use App\Http\Requests\Wp\WpPluginSearchRequest;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use App\System\Project\PhpHosting\WordPress\WordPress;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class WpPluginController extends WordPressController
{
    protected function failureField(): string
    {
        return 'plugin';
    }

    #[OA\Get(
        path: '/projects/{username}/wp/plugins',
        summary: 'List installed WordPress plugins',
        description: 'Lists plugins on the project\'s WordPress install. Optional `path` selects the '
            .'install; omitted, the main domain document root is used.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(
                name: 'path',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
            ),
            new OA\Parameter(
                name: 'service',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
            ),
            new OA\Parameter(
                name: 'skip_plugins',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
            ),
            new OA\Parameter(
                name: 'fields',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'name,status,update,update_version,version,title,description'),
                description: 'Comma-separated plugin fields to return. Omitted: name, status, update, version, update_version and auto_update.',
            ),
            new OA\Parameter(
                name: 'status',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'active,active-network,inactive'),
                description: 'Comma-separated statuses to list: active, active-network, inactive, must-use, dropin. Omitted: all.',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Installed plugins', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function index(string $username, WpPluginListRequest $request): JsonResponse
    {
        return $this->respond($username, $request, fn (WordPress $wp, array $validated) => $wp->plugins()->list(
            $validated['fields'] ?? null,
            $validated['status'] ?? null,
        ));
    }

    #[OA\Get(
        path: '/projects/{username}/wp/plugins/search',
        summary: 'Search wordpress.org for plugins',
        description: 'Searches the public wordpress.org plugin directory via WP-CLI. Optional `path` '
            .'selects the install used to run the search.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'term', in: 'query', required: true, schema: new OA\Schema(type: 'string'), description: 'Search term.'),
            new OA\Parameter(
                name: 'path',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
            ),
            new OA\Parameter(
                name: 'service',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
            ),
            new OA\Parameter(
                name: 'skip_plugins',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
            ),
            new OA\Parameter(
                name: 'fields',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'name,slug,version,rating,short_description,icons'),
                description: 'Comma-separated wordpress.org fields to return. Omitted: name, slug and rating.',
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100),
                description: 'Results to return. Omitted: 10.',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Search results', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function search(string $username, WpPluginSearchRequest $request): JsonResponse
    {
        return $this->respond($username, $request, fn (WordPress $wp, array $validated) => $wp->plugins()->search(
            $validated['term'],
            $validated['fields'] ?? null,
            isset($validated['per_page']) ? (int) $validated['per_page'] : null,
        ));
    }

    #[OA\Get(
        path: '/projects/{username}/wp/plugins/{plugin}',
        summary: 'Read one installed WordPress plugin',
        description: 'Returns one installed plugin\'s details (WP-CLI `plugin get`). A plugin that is '
            .'not installed is a 404. Optional `path` selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
            new OA\Parameter(
                name: 'path',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
            ),
            new OA\Parameter(
                name: 'service',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
            ),
            new OA\Parameter(
                name: 'skip_plugins',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
            ),
            new OA\Parameter(
                name: 'fields',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'name,title,status,version'),
                description: 'Comma-separated plugin fields to return. Omitted: name, title, author, version, description and status.',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Plugin details', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found, or the plugin is not installed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $username, string $plugin, WpPluginGetRequest $request): JsonResponse
    {
        return $this->respond($username, $request, fn (WordPress $wp, array $validated) => $wp->plugins()->get(
            $plugin,
            $validated['fields'] ?? null,
        ));
    }

    #[OA\Get(
        path: '/projects/{username}/wp/plugins/{plugin}/installed',
        summary: 'Check whether a WordPress plugin is installed',
        description: 'Answers installed true or false (WP-CLI `plugin is-installed`). A site that fails '
            .'to load is a 422, not installed=false; pass skip_plugins to check past a broken plugin. '
            .'Optional `path` selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
            new OA\Parameter(
                name: 'path',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
            ),
            new OA\Parameter(
                name: 'service',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
            ),
            new OA\Parameter(
                name: 'skip_plugins',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Whether the plugin is installed', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'plugin', type: 'string'),
                    new OA\Property(property: 'installed', type: 'boolean'),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function installed(string $username, string $plugin, WpPluginPathRequest $request): JsonResponse
    {
        return $this->respond($username, $request, fn (WordPress $wp) => $wp->plugins()->installedOrMustUse($plugin));
    }

    #[OA\Post(
        path: '/projects/{username}/wp/plugins/install',
        summary: 'Install a WordPress plugin',
        description: 'Installs a plugin from exactly one of `slug` (wordpress.org), `url` (an HTTPS URL to a ZIP, '
            .'fetched by the engine through its outbound guard) or `file` (a ZIP in the project home, such as one put '
            .'there with files/upload, read as the file manager reads a path and removed after the install). A ZIP must '
            .'hold one folder, the plugin\'s slug, with its main file and header. '
            .'Optional `force` replaces an installed copy in place, so a plugin that was active stays active. '
            .'From a ZIP the answer says whether the plugin was `installed` or `updated`, with its version and '
            .'status before and after; a WP-CLI failure is a 422 whose `message` is WP-CLI\'s own. '
            .'Optional `path` selects the install. On a project running in its own containers the ZIP is handed '
            .'to WordPress through the checkout, which the engine\'s WordPress mounts at /var/www/html. A field the '
            .'body does not take is refused with 422 (`unknown_field`), naming it, rather than ignored.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'slug', type: 'string', example: 'hello-dolly', description: 'wordpress.org slug. Not with `url` or `file`.'),
                new OA\Property(property: 'url', type: 'string', format: 'uri', example: 'https://panel.example.com/packages/my-plugin.zip', description: 'HTTPS URL of a plugin ZIP, at most 256 MB. Not with `slug` or `file`.'),
                new OA\Property(property: 'file', type: 'string', example: 'my-plugin.zip', description: 'Plugin ZIP in the project home, absolute or relative to it, at most 256 MB; removed after the install. Not with `slug` or `url`.'),
                new OA\Property(property: 'force', type: 'boolean', description: 'Reinstall over an existing copy.'),
                new OA\Property(
                    property: 'path',
                    type: 'string',
                    nullable: true,
                    description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
                ),
                new OA\Property(
                    property: 'service',
                    type: 'string',
                    nullable: true,
                    description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                ),
                new OA\Property(
                    property: 'skip_plugins',
                    type: 'boolean',
                    description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Plugin installed', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'plugin', type: 'string', description: 'The slug; from a ZIP, its folder.'),
                    new OA\Property(property: 'action', type: 'string', enum: ['installed', 'updated'], description: 'From a ZIP only: `updated` when the plugin was installed before.'),
                    new OA\Property(property: 'version_before', type: 'string', nullable: true, description: 'From a ZIP only.'),
                    new OA\Property(property: 'version_after', type: 'string', nullable: true, description: 'From a ZIP only.'),
                    new OA\Property(property: 'status_before', type: 'string', nullable: true, description: 'From a ZIP only, such as active or inactive.'),
                    new OA\Property(property: 'status_after', type: 'string', nullable: true, description: 'From a ZIP only.'),
                    new OA\Property(property: 'message', type: 'string'),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'The body has a field this call does not take (`unknown_field`), not exactly one of slug, url and file, a URL the engine may not fetch (`host_refused`) or could not (`url_download_failed`), a file that is missing (`file_not_found`) or too large, a ZIP that is no plugin (`url_not_a_package`, `file_not_a_package`), WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function install(string $username, WpPluginInstallRequest $request): JsonResponse
    {
        return $this->change($username, $request, fn (WordPress $wp, array $validated) => $wp->installExtension(
            ExtensionPackage::PLUGIN,
            $validated,
            (bool) ($validated['force'] ?? false),
        ));
    }

    #[OA\Post(
        path: '/projects/{username}/wp/plugins/{plugin}/activate',
        summary: 'Activate a WordPress plugin',
        description: 'Activates an installed plugin by slug. Optional `path` selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'path',
                    type: 'string',
                    nullable: true,
                    description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
                ),
                new OA\Property(
                    property: 'service',
                    type: 'string',
                    nullable: true,
                    description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                ),
                new OA\Property(
                    property: 'skip_plugins',
                    type: 'boolean',
                    description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Plugin activated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function activate(string $username, string $plugin, WpPluginPathRequest $request): JsonResponse
    {
        return $this->change($username, $request, fn (WordPress $wp) => $wp->plugins()->activate($plugin));
    }

    #[OA\Post(
        path: '/projects/{username}/wp/plugins/{plugin}/deactivate',
        summary: 'Deactivate a WordPress plugin',
        description: 'Deactivates an installed plugin by slug. Optional `path` selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'path',
                    type: 'string',
                    nullable: true,
                    description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
                ),
                new OA\Property(
                    property: 'service',
                    type: 'string',
                    nullable: true,
                    description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                ),
                new OA\Property(
                    property: 'skip_plugins',
                    type: 'boolean',
                    description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Plugin deactivated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function deactivate(string $username, string $plugin, WpPluginPathRequest $request): JsonResponse
    {
        return $this->change($username, $request, fn (WordPress $wp) => $wp->plugins()->deactivate($plugin));
    }

    #[OA\Post(
        path: '/projects/{username}/wp/plugins/{plugin}/update',
        summary: 'Update a WordPress plugin',
        description: 'Updates an installed plugin by slug. Optional `path` selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'path',
                    type: 'string',
                    nullable: true,
                    description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
                ),
                new OA\Property(
                    property: 'service',
                    type: 'string',
                    nullable: true,
                    description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                ),
                new OA\Property(
                    property: 'skip_plugins',
                    type: 'boolean',
                    description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Plugin updated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function update(string $username, string $plugin, WpPluginPathRequest $request): JsonResponse
    {
        return $this->change($username, $request, fn (WordPress $wp) => $wp->plugins()->update($plugin));
    }

    #[OA\Delete(
        path: '/projects/{username}/wp/plugins/{plugin}',
        summary: 'Delete a WordPress plugin',
        description: 'Deletes an installed plugin by slug the way WordPress\'s own Delete does: the plugin is '
            .'deactivated and its uninstall runs before its files are deleted, so a page-cache plugin takes its '
            .'dropin and its `WP_CACHE` with it. The settings the plugin\'s uninstall removes are gone and whatever '
            .'it leaves stays. A plugin whose uninstall fails, such as one that breaks the site when loaded, has its '
            .'files deleted without loading any plugin, and the answer says its uninstall did not run. The engine '
            .'keeps no copy of the files; this cannot be undone. Ask the operator to confirm first. Optional `path` '
            .'selects the install.',
        security: [['bearerAuth' => []]],
        tags: ['WP-CLI'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'plugin', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'Plugin slug.'),
            new OA\Parameter(
                name: 'path',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
            ),
            new OA\Parameter(
                name: 'service',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string'),
                description: 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
            ),
            new OA\Parameter(
                name: 'skip_plugins',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Plugin deleted', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'WP-CLI failed, or no WordPress install was found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function destroy(string $username, string $plugin, WpPluginPathRequest $request): JsonResponse
    {
        return $this->change($username, $request, fn (WordPress $wp) => $wp->plugins()->delete($plugin));
    }
}
