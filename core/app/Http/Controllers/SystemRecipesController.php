<?php

namespace App\Http\Controllers;

use App\Http\Requests\System\RecipesUpdateRequest;
use App\Lib\Deploy\Platform\RecipeSource\RecipeSourceSettings;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * Where this engine downloads its app recipes from: what `pae configure recipes` changes. A token scoped to some
 * projects is refused, as on every global route.
 */
class SystemRecipesController extends Controller
{
    public function __construct(private readonly RecipeSourceSettings $settings) {}

    #[OA\Get(
        path: '/system/recipes',
        summary: 'Read where this engine downloads its app recipes from',
        description: 'Whether recipes are downloaded (`download`), from which Git repository (`source`) and branch '
            .'(`branch`), each with where its value comes from: `setting` (the engine database), `env` (.env-core) or '
            .'`default`. `status` is what system/info reports as `recipes`: the set in use and the last check. '
            .'Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Reads whether this engine downloads app recipes, from which repository and branch, and what the last download found. Refused 403 for a project-scoped token.'],
        responses: [
            new OA\Response(response: 200, description: 'The recipe source', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/RecipeSourceSettings')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(): JsonResponse
    {
        return $this->answer();
    }

    #[OA\Put(
        path: '/system/recipes',
        summary: 'Change where this engine downloads its app recipes from',
        description: 'A field left out stays as it is; null puts .env-core (RECIPES_DOWNLOAD, RECIPES_SOURCE, '
            .'RECIPES_BRANCH) back in charge, then the default: on, https://github.com/panelalpha/panelalpha-engine-recipes, '
            .'master. Turning `download` off stops using the downloaded recipes at once; the engine\'s shipped ones and '
            .'the operator\'s own remain. A change makes the next hourly tick download (`pae recipes:update` does it '
            .'now). The source is read anonymously over http(s). `pae configure recipes` saves the same. Refused with '
            .'403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Changes whether this engine downloads app recipes (download), from which http(s) Git repository (source) and branch (branch). Null restores the default. Refused 403 for a project-scoped token.'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'download', type: 'boolean', nullable: true, example: true, description: 'Whether recipes are downloaded at all.'),
                new OA\Property(property: 'source', type: 'string', nullable: true, example: 'https://github.com/panelalpha/panelalpha-engine-recipes', description: 'The recipes repository, an http(s) Git URL without credentials.'),
                new OA\Property(property: 'branch', type: 'string', nullable: true, example: 'master', description: 'The branch to follow.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The recipe source now', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/RecipeSourceSettings')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(RecipesUpdateRequest $request): JsonResponse
    {
        $this->settings->set($request->changes());

        return $this->answer();
    }

    private function answer(): JsonResponse
    {
        return new JsonResponse(['data' => [...$this->settings->toArray(), 'status' => SystemController::recipes()]]);
    }
}
