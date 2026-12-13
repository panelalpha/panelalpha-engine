<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\EnsureTokenMayUseApi;
use App\Mcp\Tools\Api\ApiTool;
use App\Mcp\Tools\Api\Projects\ProjectCloneTool;
use App\Mcp\Tools\Api\Projects\ProjectStagingTool;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The REST API's half of the token boundary.
 *
 * `auth:api` checks no abilities, so until this middleware existed an
 * assistant's token reached every route on the engine and any per-command
 * limit was one curl away from meaningless.
 */
class EnsureTokenMayUseApiTest extends TestCase
{
    public function test_a_software_token_may_call_the_api(): void
    {
        $this->assertSame(200, $this->through(TokenAbilities::build(api: true, mcp: false)));
    }

    public function test_a_legacy_token_may_call_the_api(): void
    {
        $this->assertSame(200, $this->through(['*']));
        $this->assertSame(200, $this->through([]));
    }

    /**
     * `pae git:*` and the other CLI commands dispatch a route in-process as
     * the root admin, a plain authenticatable that is not the token-bearing
     * Admin model. There is no token to limit, so the command passes.
     */
    public function test_a_caller_without_a_token_api_passes(): void
    {
        $request = Request::create('/api/projects');
        $request->setUserResolver(fn () => new class extends \Illuminate\Foundation\Auth\User {
        });

        $this->assertSame(200, $this->statusOf($request));
    }

    public function test_a_request_with_no_user_passes(): void
    {
        $request = Request::create('/api/projects');
        $request->setUserResolver(fn () => null);

        $this->assertSame(200, $this->statusOf($request));
    }

    public function test_an_assistants_token_may_not(): void
    {
        $this->assertSame(403, $this->through(TokenAbilities::build(api: false, mcp: true)));
    }

    /**
     * Because that is how a tool call arrives: `ApiTool` dispatches through
     * the router in-process with the caller's bearer, and without this the
     * boundary above would break every MCP tool on the engine.
     *
     * An assistant's token needs no API surface for it: the call arrived at
     * `/mcp`, where its token was let in.
     */
    public function test_but_it_may_arrive_as_a_tool_call(): void
    {
        $this->assertSame(200, $this->through(
            TokenAbilities::build(api: false, mcp: true),
            internal: true,
        ));
    }

    /** A tool call is a REST operation, so a token limited to some of them may call only those over MCP too. */
    public function test_a_route_limited_token_is_held_to_its_routes_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: true, routes: ['GET /projects']);

        $this->assertSame(200, $this->through($abilities, internal: true, route: ['GET', 'api/projects']));
        $this->assertSame(403, $this->through($abilities, internal: true, route: ['DELETE', 'api/projects/{username}'], params: ['username' => 'shop']));
        $this->assertSame(403, $this->through($abilities, internal: true, route: ['GET', 'api/metrics/current']));
    }

    /**
     * The one that decides whether any of this is worth anything.
     *
     * `ApiTool` also sets `X-PanelAlpha-Via: mcp`, for attribution, and a
     * caller can set that header on a request of their own. The authorisation
     * marker is on the `attributes` bag instead — server-side, never populated
     * from an inbound request — so presenting the header proves nothing.
     */
    public function test_the_via_header_does_not_open_the_door(): void
    {
        $request = $this->request(TokenAbilities::build(api: false, mcp: true));
        $request->headers->set(ApiTool::VIA_HEADER, ApiTool::VIA_MCP);

        $this->assertSame(403, $this->statusOf($request));
    }

    /** An ability outside this vocabulary grants nothing on its own. */
    public function test_a_token_for_nothing_is_refused(): void
    {
        $this->assertSame(403, $this->through(['billing']));
    }

    /**
     * The per-route limit. Measured against the route Laravel matched, not
     * the URL the caller typed, so no amount of encoding turns one operation
     * into another.
     */
    public function test_a_limited_token_may_call_only_what_it_names(): void
    {
        $abilities = TokenAbilities::build(
            api: true,
            mcp: false,
            routes: ['GET /projects', 'POST /projects'],
        );

        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/projects']));
        $this->assertSame(403, $this->through($abilities, route: ['DELETE', 'api/projects/{username}']));
        $this->assertSame(403, $this->through($abilities, route: ['GET', 'api/domains']));
    }

    /** HEAD is the GET without its body: Laravel answers it with the GET route, so it is the same operation. */
    public function test_a_head_is_the_get_it_mirrors(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, routes: ['GET /projects']);

        $this->assertSame(200, $this->through($abilities, route: ['HEAD', 'api/projects']));
        $this->assertSame(403, $this->through($abilities, route: ['HEAD', 'api/domains']));
    }

    /**
     * `/users` is the same operation as `/projects` under its old name, so a
     * limit cannot be stepped around by asking for it that way.
     */
    public function test_the_users_alias_is_the_same_operation(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, routes: ['GET /projects']);

        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/users']));
    }

    /** Naming no operation is "all of them", which is not the same as none. */
    public function test_an_unlimited_api_token_may_call_anything(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false);

        $this->assertSame(200, $this->through($abilities, route: ['DELETE', 'api/projects/{username}']));
    }

    /** A route this engine does not have cannot be on an allow-list. */
    public function test_a_limited_token_is_refused_where_no_route_matched(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, routes: ['GET /projects']);

        $this->assertSame(403, $this->through($abilities));
    }

    /**
     * Sanctum decides who the caller is. Anything it admits that is not a
     * personal access token is not this middleware's business to second-guess.
     */
    public function test_it_does_not_judge_what_it_was_not_asked_about(): void
    {
        $request = Request::create('/api/projects');

        $this->assertSame(200, $this->statusOf($request));
    }

    public function test_a_project_scoped_token_may_call_only_its_projects(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(200, $this->through(
            $abilities,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'alice'],
        ));

        $response = $this->dispatched(
            $abilities,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'bob'],
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is limited to projects alice; GET /projects/{username} is outside it.',
            $response->getData(true)['message'],
        );
    }

    public function test_a_token_scoped_to_no_project_says_so(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: []);

        $response = $this->dispatched(
            $abilities,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'alice'],
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is scoped to no project; GET /projects/{username} is outside it.',
            $response->getData(true)['message'],
        );
    }

    public function test_a_project_scoped_token_is_refused_a_global_route(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $response = $this->dispatched($abilities, route: ['GET', 'api/firewall/status']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('outside it', $response->getData(true)['message']);
    }

    /** The lists are filtered in their controller, and the two reads are not about a project. */
    public function test_a_project_scoped_token_may_reach_the_routes_that_filter_or_ignore_it(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/projects']));
        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/projects/all']));
        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/tasks']));
        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/system/info']));
        $this->assertSame(200, $this->through($abilities, route: ['POST', 'api/source/inspect']));
    }

    public function test_a_project_scoped_token_is_refused_the_api_access_routes(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        foreach ([['GET', 'api/system/api-access'], ['PUT', 'api/system/api-access/{project}'], ['POST', 'api/system/api-access/{project}/rotate'], ['DELETE', 'api/system/api-access/{project}']] as $route) {
            $response = $this->dispatched($abilities, route: $route, params: ['project' => 'alice']);

            $this->assertSame(403, $response->getStatusCode(), $route[0] . ' ' . $route[1]);
        }
    }

    /** What `pae configure` changes is the operator's, and so are the operator's own tokens. */
    public function test_a_project_scoped_token_is_refused_the_configure_and_token_routes(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);

        foreach ([
            ['GET', 'api/system/engine-address'], ['PUT', 'api/system/engine-address'],
            ['GET', 'api/system/telemetry'], ['PUT', 'api/system/telemetry'],
            ['GET', 'api/system/prewarm'], ['GET', 'api/system/sites-db'], ['GET', 'api/system/mcp-scope'],
            ['PUT', 'api/system/prewarm'], ['PUT', 'api/system/mcp-scope'], ['PUT', 'api/system/sites-db'],
            ['GET', 'api/system/mail/failures'],
            ['PUT', 'api/mcp-tokens/{id}/commands'],
            ['GET', 'api/api-tokens'], ['GET', 'api/api-tokens/operations'], ['GET', 'api/api-tokens/openapi'], ['POST', 'api/api-tokens'], ['PUT', 'api/api-tokens/{id}/routes'],
            ['PUT', 'api/api-tokens/{id}/revoke'], ['DELETE', 'api/api-tokens/{id}'],
        ] as $route) {
            $response = $this->dispatched($abilities, route: $route, params: ['id' => '1']);

            $this->assertSame(403, $response->getStatusCode(), $route[0] . ' ' . $route[1]);
        }

        foreach ([['GET', 'api/system/telemetry'], ['PUT', 'api/system/engine-address'], ['GET', 'api/system/mail/failures']] as $route) {
            $this->assertSame(403, $this->through($abilities, internal: true, route: $route), 'tool call: ' . $route[1]);
        }
    }

    /** A project limit travels with the token, so an MCP tool call is bound by it too. */
    public function test_the_project_scope_is_enforced_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);

        $this->assertSame(200, $this->through(
            $abilities,
            internal: true,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'alice'],
        ));

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'bob'],
        ));
    }

    public function test_the_named_project_field_is_enforced_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);
        $route = ['POST', 'api/projects/{username}/push'];

        $this->assertSame(200, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice'],
            body: ['target' => 'alice'],
        ));

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice'],
            body: ['target' => 'bob'],
        ));
    }

    /** `type: project` reads another account's files, so its `source` is a project the scope must cover. */
    public function test_a_scoped_token_may_inspect_only_its_own_project_as_a_source(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);
        $route = ['POST', 'api/source/inspect'];

        $this->assertSame(200, $this->through($abilities, route: $route, body: ['source' => 'alice', 'type' => 'project']));

        $response = $this->dispatched($abilities, route: $route, body: ['source' => 'bob', 'type' => 'project']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is limited to projects alice; POST /source/inspect is outside it.',
            $response->getData(true)['message'],
        );
    }

    /** With no `type`, a bare username is classified as a project, exactly as the controller does. */
    public function test_a_source_that_classifies_as_a_project_is_held_to_the_scope(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(403, $this->through($abilities, route: ['POST', 'api/source/inspect'], body: ['source' => 'bob']));
    }

    /** A repository is not a project, whatever its path spells. */
    public function test_a_scoped_token_may_still_inspect_a_repository(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);
        $route = ['POST', 'api/source/inspect'];

        $this->assertSame(200, $this->through($abilities, route: $route, body: ['source' => 'https://github.com/bob/app']));
        $this->assertSame(200, $this->through($abilities, route: $route, body: ['source' => 'github.com/bob/app']));
        $this->assertSame(200, $this->through($abilities, route: $route, body: ['source' => 'bob', 'type' => 'git']));
    }

    public function test_the_inspected_project_is_held_to_the_scope_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: ['POST', 'api/source/inspect'],
            body: ['source' => 'bob', 'type' => 'project'],
        ));
    }

    public function test_the_push_diff_target_is_held_to_the_scope(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);
        $route = ['GET', 'api/projects/{username}/push/diff'];

        $this->assertSame(200, $this->through($abilities, route: $route, params: ['username' => 'alice'], body: ['target' => 'alice']));
        $this->assertSame(403, $this->through($abilities, route: $route, params: ['username' => 'alice'], body: ['target' => 'bob']));
    }

    /** A clone or a staging copy creates a project, so its name is a project the scope must cover. */
    public function test_a_scoped_token_may_only_create_a_project_it_lists(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice', 'alice2']);

        foreach (['clone', 'staging'] as $action) {
            $route = ['POST', 'api/projects/{username}/' . $action];

            $this->assertSame(200, $this->through(
                $abilities,
                route: $route,
                params: ['username' => 'alice'],
                body: ['new_username' => 'alice2'],
            ));

            $response = $this->dispatched(
                $abilities,
                route: $route,
                params: ['username' => 'alice'],
                body: ['new_username' => 'bob'],
            );

            $this->assertSame(403, $response->getStatusCode(), $action);
            $this->assertSame(
                'This token is limited to projects alice, alice2; POST /projects/{username}/' . $action . ' is outside it.',
                $response->getData(true)['message'],
            );
        }
    }

    /** The engine picks the name, and a scope lists names rather than a rule for choosing them. */
    public function test_a_scoped_token_may_not_create_a_project_the_engine_names(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        foreach (['clone', 'staging'] as $action) {
            foreach ([[], ['new_username' => null], ['new_username' => '']] as $body) {
                $response = $this->dispatched(
                    $abilities,
                    route: ['POST', 'api/projects/{username}/' . $action],
                    params: ['username' => 'alice'],
                    body: $body,
                );

                $this->assertSame(403, $response->getStatusCode(), $action);
                $this->assertSame(
                    'This token is limited to projects alice; POST /projects/{username}/' . $action
                        . ' must name the project it creates.',
                    $response->getData(true)['message'],
                );
                $this->assertSame(
                    [[
                        'field' => 'new_username',
                        'code' => 'new_username_required',
                        'message' => 'A project-scoped token must name the project this creates.',
                    ]],
                    $response->getData(true)['problems'],
                );
            }
        }
    }

    /** Over MCP the field is the tool's argument, and the sentence names no field to misread. */
    public function test_a_tool_call_reads_the_missing_name_under_its_own_argument(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);

        foreach (['clone' => new ProjectCloneTool(), 'staging' => new ProjectStagingTool()] as $action => $tool) {
            $response = $this->dispatched(
                $abilities,
                internal: true,
                route: ['POST', 'api/projects/{username}/' . $action],
                params: ['username' => 'alice'],
            );

            $rename = new ReflectionMethod($tool, 'withArgumentNames');
            $body = $rename->invoke($tool, $response->getData(true));

            $this->assertStringNotContainsString('new_username', json_encode($body), $action);
            $this->assertSame(['new_name'], array_keys($body['errors']), $action);
            $this->assertSame('new_name', $body['problems'][0]['field'], $action);
            $this->assertSame('new_name_required', $body['problems'][0]['code'], $action);
        }
    }

    public function test_the_created_project_is_held_to_the_scope_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);
        $route = ['POST', 'api/projects/{username}/clone'];

        $this->assertSame(200, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice'],
            body: ['new_username' => 'alice'],
        ));

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice'],
            body: ['new_username' => 'bob'],
        ));

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice'],
        ));
    }

    public function test_an_unscoped_token_may_create_a_project_the_engine_names(): void
    {
        foreach ([TokenAbilities::build(api: true, mcp: false), ['*']] as $abilities) {
            foreach (['clone', 'staging'] as $action) {
                $this->assertSame(200, $this->through(
                    $abilities,
                    route: ['POST', 'api/projects/{username}/' . $action],
                    params: ['username' => 'bob'],
                ));

                $this->assertSame(200, $this->through(
                    $abilities,
                    route: ['POST', 'api/projects/{username}/' . $action],
                    params: ['username' => 'bob'],
                    body: ['new_username' => 'bob2'],
                ));
            }
        }
    }


    /** The project a backup is restored into is created by the call, so it must be one the token covers. */
    public function test_a_backup_restored_into_a_new_project_is_held_to_the_scope(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice', 'alicecopy']);
        $route = ['POST', 'api/projects/{username}/backups/{id}/restore-into'];
        $own = ['username' => 'alice', 'id' => '7'];

        $this->assertSame(200, $this->through($abilities, route: $route, params: $own, body: ['new_username' => 'alicecopy']));

        $response = $this->dispatched($abilities, route: $route, params: $own, body: ['new_username' => 'bob']);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is limited to projects alice, alicecopy; POST /projects/{username}/backups/{id}/restore-into is outside it.',
            $response->getData(true)['message'],
        );

        $this->assertSame(403, $this->through($abilities, route: $route, params: ['username' => 'bob', 'id' => '7'], body: ['new_username' => 'alicecopy']));
    }

    public function test_a_backup_restored_into_a_new_project_is_held_to_the_scope_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);
        $route = ['POST', 'api/projects/{username}/backups/{id}/restore-into'];

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: $route,
            params: ['username' => 'alice', 'id' => '7'],
            body: ['new_username' => 'bob'],
        ));
    }

    public function test_an_unscoped_token_may_inspect_any_project(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false);

        $this->assertSame(200, $this->through($abilities, route: ['POST', 'api/source/inspect'], body: ['source' => 'bob', 'type' => 'project']));
    }

    /** Suspension is the operator's lever on a project, so its own app may not pull it. */
    public function test_a_scoped_token_may_not_suspend_or_unsuspend_its_own_project(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        foreach (['suspend', 'unsuspend'] as $action) {
            $response = $this->dispatched(
                $abilities,
                route: ['PUT', 'api/projects/{username}/' . $action],
                params: ['username' => 'alice'],
            );

            $this->assertSame(403, $response->getStatusCode(), $action);
            $this->assertSame(
                'This token is limited to projects alice; only an unscoped token may call PUT /projects/{username}/' . $action . '.',
                $response->getData(true)['message'],
            );
        }
    }

    public function test_a_scoped_token_may_still_update_what_its_project_owns(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(200, $this->through(
            $abilities,
            route: ['PUT', 'api/projects/{username}'],
            params: ['username' => 'alice'],
            body: ['email' => 'alice@example.test', 'domain' => 'alice.example.test'],
        ));
    }

    /** A limit cleared with null is as much a change as a raised one. */
    public function test_a_scoped_token_may_not_change_its_projects_limits(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $response = $this->dispatched(
            $abilities,
            route: ['PUT', 'api/projects/{username}'],
            params: ['username' => 'alice'],
            body: ['email' => 'alice@example.test', 'disk_space_limit' => -1, 'cpu_limit' => null, 'redis_config' => 'maxmemory 4gb'],
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is limited to projects alice; only an unscoped token may change '
                . 'disk_space_limit, cpu_limit, redis_config on PUT /projects/{username}.',
            $response->getData(true)['message'],
        );
    }

    public function test_the_operators_fields_are_refused_on_a_tool_call(): void
    {
        $abilities = TokenAbilities::build(api: false, mcp: true, projects: ['alice']);

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: ['PUT', 'api/projects/{username}'],
            params: ['username' => 'alice'],
            body: ['memory_limit' => 8192],
        ));

        $this->assertSame(403, $this->through(
            $abilities,
            internal: true,
            route: ['PUT', 'api/projects/{username}/unsuspend'],
            params: ['username' => 'alice'],
        ));
    }

    public function test_an_unscoped_token_may_change_limits_and_suspend(): void
    {
        foreach ([TokenAbilities::build(api: true, mcp: false), ['*']] as $abilities) {
            $this->assertSame(200, $this->through(
                $abilities,
                route: ['PUT', 'api/projects/{username}'],
                params: ['username' => 'bob'],
                body: ['disk_space_limit' => -1, 'php_fpm_pool_settings' => 'pm = static'],
            ));
            $this->assertSame(200, $this->through(
                $abilities,
                route: ['PUT', 'api/projects/{username}/unsuspend'],
                params: ['username' => 'bob'],
            ));
        }
    }

    /** A kept backup's project is gone and its name may be another project's: only an unscoped token reaches them. */
    public function test_a_scoped_token_never_reaches_the_kept_backups(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);

        $routes = [
            ['GET', 'api/backups/kept'],
            ['GET', 'api/backups/kept/{id}'],
            ['DELETE', 'api/backups/kept/{id}'],
            ['POST', 'api/backups/kept/{id}/restore-into'],
        ];
        foreach ($routes as $route) {
            foreach ([false, true] as $internal) {
                $this->assertSame(403, $this->through($scoped, internal: $internal, route: $route, params: ['id' => '7']), implode(' ', $route));
            }
            $this->assertSame(200, $this->through(TokenAbilities::build(api: true, mcp: false), route: $route, params: ['id' => '7']));
        }

        $this->assertSame(403, $this->through($scoped, route: ['GET', 'api/backups/kept'], body: ['project_username' => 'alice']));
    }

    /** Keeping the backups of a project outlives it, so it is the operator's; a scoped token still deletes its own project. */
    public function test_a_scoped_token_may_delete_its_project_but_not_keep_its_backups(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);
        $route = ['DELETE', 'api/projects/{username}'];

        $this->assertSame(200, $this->through($scoped, route: $route, params: ['username' => 'alice']));

        foreach ([true, false] as $keep) {
            $response = $this->dispatched($scoped, route: $route, params: ['username' => 'alice'], body: ['keep_backups' => $keep]);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame(
                'This token is limited to projects alice; only an unscoped token may change keep_backups on DELETE /projects/{username}.',
                $response->getData(true)['message'],
            );
        }

        $this->assertSame(403, $this->through($scoped, internal: true, route: $route, params: ['username' => 'alice'], body: ['keep_backups' => true]));
        $this->assertSame(200, $this->through(TokenAbilities::build(api: true, mcp: false), route: $route, params: ['username' => 'alice'], body: ['keep_backups' => true]));
    }

    /** A template outlives every project and token, so only the operator writes, reads, deletes or restores one. */
    public function test_a_scoped_token_is_refused_every_template_route(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);
        $unscoped = TokenAbilities::build(api: true, mcp: false);
        $global = [
            ['GET', 'api/backup-containers/{container}/templates'],
            ['GET', 'api/backup-containers/{container}/templates/{name}'],
            ['DELETE', 'api/backup-containers/{container}/templates/{name}'],
        ];
        foreach ($global as $route) {
            $params = ['container' => '1', 'name' => 'shop'];
            $this->assertSame(403, $this->through($scoped, route: $route, params: $params), implode(' ', $route));
            $this->assertSame(403, $this->through($scoped, internal: true, route: $route, params: $params), implode(' ', $route));
            $this->assertSame(200, $this->through($unscoped, route: $route, params: $params), implode(' ', $route));
        }

        $create = ['POST', 'api/projects/{username}/templates'];
        $response = $this->dispatched($scoped, route: $create, params: ['username' => 'alice'], body: ['container' => '1', 'name' => 'shop']);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'This token is limited to projects alice; only an unscoped token may call POST /projects/{username}/templates.',
            $response->getData(true)['message'],
        );
        $this->assertSame(200, $this->through($unscoped, route: $create, params: ['username' => 'alice']));
    }

    public function test_a_scoped_token_may_not_make_or_fill_a_project_from_a_template(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);
        $template = ['type' => 'template', 'container' => '1', 'name' => 'shop'];
        $calls = [
            [['POST', 'api/projects'], [], ['name' => 'alice', 'source' => $template]],
            [['PUT', 'api/projects/{username}/source'], ['username' => 'alice'], $template],
        ];
        foreach ($calls as [$route, $params, $body]) {
            $sent = $route[0] === 'PUT' ? ['source' => $body] : $body;
            $response = $this->dispatched($scoped, route: $route, params: $params, body: $sent);
            $this->assertSame(403, $response->getStatusCode(), implode(' ', $route));
            $this->assertSame(
                'This token is limited to projects alice; only an unscoped token may make a project from a template in a backup store.',
                $response->getData(true)['message'],
            );
            $this->assertSame(403, $this->through($scoped, internal: true, route: $route, params: $params, body: $sent));
            $this->assertSame(200, $this->through(TokenAbilities::build(api: true, mcp: false), route: $route, params: $params, body: $sent));
        }

        $this->assertSame(200, $this->through(
            $scoped,
            route: ['PUT', 'api/projects/{username}/source'],
            params: ['username' => 'alice'],
            body: ['source' => ['type' => 'git', 'url' => 'https://example.test/a.git']],
        ));
    }

    /**
     * A copy reads `source.from` whole, files and databases, so a scoped token may copy only from a project
     * in its scope, whichever door the call came through. `POST /projects` is refused to a scoped token anyway; it is
     * here so the copy source is refused first, should that route ever open to one.
     */
    public function test_a_scoped_token_may_copy_only_from_a_project_in_its_scope(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice', 'carol']);
        $calls = [
            [['PUT', 'api/projects/{username}/source'], ['username' => 'alice'], []],
            [['POST', 'api/projects'], [], ['name' => 'alice']],
        ];
        foreach ($calls as [$route, $params, $body]) {
            $from = fn (string $project): array => $body + ['source' => ['type' => 'project', 'from' => $project, 'copy_databases' => true]];

            $response = $this->dispatched($scoped, route: $route, params: $params, body: $from('bob'));
            $this->assertSame(403, $response->getStatusCode(), implode(' ', $route));
            $this->assertSame(
                sprintf('This token is limited to projects alice, carol; %s %s is outside it.', $route[0], str_replace('api/', '/', $route[1])),
                $response->getData(true)['message'],
            );
            $this->assertSame(403, $this->through($scoped, internal: true, route: $route, params: $params, body: $from('bob')), implode(' ', $route));

            if ($route[0] === 'PUT') {
                $this->assertSame(200, $this->through($scoped, route: $route, params: $params, body: $from('carol')), implode(' ', $route));
            }
            $this->assertSame(200, $this->through(TokenAbilities::build(api: true, mcp: false), route: $route, params: $params, body: $from('bob')), implode(' ', $route));
        }
    }

    /** The backup key belongs to the host: a token scoped to some projects neither sees its fingerprints nor changes it. */
    public function test_a_scoped_token_is_refused_the_backup_key(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);
        $unscoped = TokenAbilities::build(api: true, mcp: false);
        $routes = [['GET', 'api/system/backup-key'], ['PUT', 'api/system/backup-key'], ['DELETE', 'api/system/backup-key/{fingerprint}']];
        foreach ($routes as $route) {
            $params = str_contains($route[1], '{fingerprint}') ? ['fingerprint' => '3f9a1c0b77d2e4a6'] : [];
            $this->assertSame(403, $this->through($scoped, route: $route, params: $params), implode(' ', $route));
            $this->assertSame(403, $this->through($scoped, internal: true, route: $route, params: $params), implode(' ', $route));
            $this->assertSame(200, $this->through($unscoped, route: $route, params: $params), implode(' ', $route));
        }
    }

    /** Another engine's backups belong to no project of this one, so only the operator lists, reads or restores them. */
    public function test_a_scoped_token_is_refused_the_stored_backups_of_a_store(): void
    {
        $scoped = TokenAbilities::build(api: true, mcp: true, projects: ['alice']);
        $unscoped = TokenAbilities::build(api: true, mcp: false);
        $params = ['container' => '1', 'project' => 'alice', 'backup' => '12'];
        foreach (['api/backup-containers/{container}/stored-backups', 'api/backup-containers/{container}/stored-backups/{project}/{backup}'] as $uri) {
            $this->assertSame(403, $this->through($scoped, route: ['GET', $uri], params: $params), $uri);
            $this->assertSame(403, $this->through($scoped, internal: true, route: ['GET', $uri], params: $params), $uri);
            $this->assertSame(200, $this->through($unscoped, route: ['GET', $uri], params: $params), $uri);
        }

        $backup = ['type' => 'backup', 'container' => '1', 'project' => 'alice', 'backup' => '12'];
        $calls = [
            [['POST', 'api/projects'], [], ['name' => 'alice', 'source' => $backup]],
            [['PUT', 'api/projects/{username}/source'], ['username' => 'alice'], ['source' => $backup]],
        ];
        foreach ($calls as [$route, $routeParams, $body]) {
            $response = $this->dispatched($scoped, route: $route, params: $routeParams, body: $body);
            $this->assertSame(403, $response->getStatusCode(), implode(' ', $route));
            $this->assertSame(
                'This token is limited to projects alice; only an unscoped token may make a project from a backup in a backup store.',
                $response->getData(true)['message'],
            );
            $this->assertSame(200, $this->through($unscoped, route: $route, params: $routeParams, body: $body));
        }
    }

    public function test_an_unscoped_token_is_not_project_refused(): void
    {
        $abilities = TokenAbilities::build(api: true, mcp: false);

        $this->assertSame(200, $this->through($abilities, route: ['GET', 'api/firewall/status']));
        $this->assertSame(200, $this->through(
            $abilities,
            route: ['GET', 'api/projects/{username}'],
            params: ['username' => 'bob'],
        ));
    }

    /**
     * @param array<int, string>               $abilities
     * @param array{0: string, 1: string}|null $route the verb and URI Laravel matched
     * @param array<string, string>            $params
     * @param array<string, mixed>             $body
     */
    private function through(
        array $abilities,
        bool $internal = false,
        ?array $route = null,
        array $params = [],
        array $body = []
    ): int {
        return $this->dispatched($abilities, $internal, $route, $params, $body)->getStatusCode();
    }

    /**
     * @param array<int, string>               $abilities
     * @param array{0: string, 1: string}|null $route the verb and URI Laravel matched
     * @param array<string, string>            $params
     * @param array<string, mixed>             $body
     */
    private function dispatched(
        array $abilities,
        bool $internal = false,
        ?array $route = null,
        array $params = [],
        array $body = []
    ): mixed {
        $request = $this->request(
            $abilities,
            $route === null ? '/api/projects' : '/' . self::pathOf($route[1], $params)
        );

        $request->merge($body);

        if ($internal) {
            $request->attributes->set(ApiTool::VIA_ATTRIBUTE, true);
        }

        if ($route !== null) {
            $request->setMethod($route[0]);
            $request->setRouteResolver(function () use ($route, $request): Route {
                $matched = new Route([$route[0]], $route[1], []);
                $matched->bind($request);

                return $matched;
            });
        }

        return (new EnsureTokenMayUseApi())->handle(
            $request,
            fn (): Response => new Response('ok', 200)
        );
    }

    /** @param array<int, string> $abilities */
    private function request(array $abilities, string $path = '/api/projects'): Request
    {
        $admin = (new Admin(['name' => 'root']))
            ->withAccessToken(new PersonalAccessToken(['name' => 'test', 'abilities' => $abilities]));

        $request = Request::create($path);
        $request->setUserResolver(fn () => $admin);

        return $request;
    }

    /** @param array<string, string> $params */
    private static function pathOf(string $uri, array $params): string
    {
        foreach ($params as $name => $value) {
            $uri = str_replace('{' . $name . '}', $value, $uri);
        }

        return $uri;
    }

    private function statusOf(Request $request): int
    {
        $response = (new EnsureTokenMayUseApi())->handle(
            $request,
            fn (): Response => new Response('ok', 200)
        );

        return $response->getStatusCode();
    }
}
