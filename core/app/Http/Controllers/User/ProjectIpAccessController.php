<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectIpAccessRuleRequest;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class ProjectIpAccessController extends Controller
{
    private const string TUNNELS = 'A Cloudflare Tunnel hostname reaches the site through the host proxy while the project has rules, '
        .'but the proxy then sees the tunnel connector, not the visitor: deny rules do not stop a tunnel visitor, and an '
        .'allow list refuses every one. Use Cloudflare Access to limit a tunnel hostname.';

    #[OA\Get(
        path: '/projects/{username}/ip-access',
        summary: 'List a project\'s IP access rules',
        description: 'The allow and deny rules the host proxy applies to every domain and alias of the project. The rule '
            .'with the narrowest range that matches a visitor decides, whatever order the rules were added in: `deny 0.0.0.0/0` '
            .'with `allow 203.0.113.7` lets 203.0.113.7 in. For an allow and a deny of the same range the deny wins. Once '
            .'any allow rule exists every address no rule matches is refused. A refused '
            .'visitor gets 403. `enforced` is false where the webserver does not apply them (only nginx-proxy does, and '
            .'behind an edge server only for container projects). '.self::TUNNELS,
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The project\'s rules', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'rules', type: 'array', items: new OA\Items(ref: '#/components/schemas/IpAccessRule')),
                    new OA\Property(property: 'enforced', type: 'boolean'),
                ]),
            ])),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function index(string $username): JsonResponse
    {
        $user = $this->projectOr404($username);

        return new JsonResponse(['data' => [
            'rules' => SiteIpAccess::rules($user),
            'enforced' => SitePasswordProtection::enforcedFor($user),
        ]]);
    }

    #[OA\Post(
        path: '/projects/{username}/ip-access/rules',
        summary: 'Add an IP access rule to a project',
        description: 'Allows or denies one address or CIDR range on every domain of the project; the vhosts are rewritten '
            .'and the proxy reloaded before the call answers. The first allow rule turns the project into an allow list: '
            .'only allowed addresses reach it from then on. The narrowest matching range decides, not the order rules '
            .'were added in; a deny wins over an allow of the same range. A project holds at most 200 rules. '.self::TUNNELS,
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['action', 'address'],
            properties: [
                new OA\Property(property: 'action', type: 'string', enum: ['allow', 'deny']),
                new OA\Property(property: 'address', type: 'string', maxLength: 64, description: 'An IPv4 or IPv6 address or CIDR range. Stored in canonical form, the host bits of a range cleared.', example: '203.0.113.0/24'),
                new OA\Property(property: 'note', type: 'string', maxLength: 255, nullable: true, description: 'What the rule is for.'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Rule added', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', ref: '#/components/schemas/IpAccessRule'),
            ])),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of the project\'s site protection (rules or password) is still being applied: problems code `ip_access_busy`; or the webserver in front of the project does not apply IP rules (a PHP hosting project behind an edge server): `ip_access_not_enforced`', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'An invalid action or address, a duplicate rule, or 200 rules already', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(string $username, ProjectIpAccessRuleRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $note = $request->validated('note');

        $rule = SiteIpAccess::add(
            $user,
            (string) $request->validated('action'),
            (string) $request->validated('address'),
            is_string($note) ? $note : null,
        );

        return new JsonResponse(['data' => $rule], 201);
    }

    #[OA\Delete(
        path: '/projects/{username}/ip-access/rules/{id}',
        summary: 'Remove an IP access rule from a project',
        description: 'Removing the last allow rule opens the project to every address the deny rules do not name. The rule '
            .'is not kept; this cannot be undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Rule removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, description: 'Project or rule not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of the project\'s site protection (rules or password) is still being applied: problems code `ip_access_busy`', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
        ],
    )]
    public function destroy(string $username, string $id): JsonResponse
    {
        $user = $this->projectOr404($username);
        if (! SiteIpAccess::remove($user, $id)) {
            return new JsonResponse(['message' => 'IP access rule not found'], 404);
        }

        return new JsonResponse(['success' => true]);
    }
}
