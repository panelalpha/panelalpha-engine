<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\PhpErrorLogRequest;
use App\Http\Requests\UserPhpListCustomIniSettingsRequest;
use App\Http\Requests\UserPhpUpdateCustomIniSettingsRequest;
use App\Lib\Project\CustomIniSettings;
use App\Lib\Project\LogTime;
use App\Lib\Project\PhpErrorLog;
use App\Lib\Project\ProjectCreator;
use App\System as EngineSystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

class PhpController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/php/custom-ini-settings',
        summary: 'Get custom PHP INI settings of a project',
        description: 'PHP hosting projects only: a dind app reads php.ini from its own image, and a dind project answers 422.',
        security: [['bearerAuth' => []]],
        tags: ['PHP'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'php_version', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '8.2')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Custom INI settings', content: new OA\JsonContent(ref: '#/components/schemas/PhpIniSettings')),
            new OA\Response(response: 422, description: 'Not a PHP hosting project, or an unknown PHP version', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function listCustomIniSettings(string $username, UserPhpListCustomIniSettingsRequest $request, EngineSystem $system): JsonResponse
    {
        $user = $this->projectOr404($username);

        /** @var array{php_version: string} */
        $params = $request->validated();
        $data = (new CustomIniSettings($system))->get($user, $params['php_version']);

        return new JsonResponse([
            'data' => $data === [] ? new \stdClass : $data,
        ]);
    }

    #[OA\Put(
        path: '/projects/{username}/php/custom-ini-settings',
        summary: 'Update custom PHP INI settings of a project',
        description: 'PHP hosting projects only: a dind app reads php.ini from its own image, and a dind project answers 422. '
            .'A directive whose type is known (a size such as memory_limit, a whole number such as max_execution_time, On/Off, display_errors, session.cookie_samesite, date.timezone) is refused with a 422 naming it when PHP could not read the value; a value already stored for that directive is kept as it is. '
            .'auto_prepend_file and auto_append_file take a file inside the project as its PHP sees it (/var/www/...). '
            .'A directive name PHP does not know is refused with 422 unknown_field; a name already stored, and one of an extension the engine\'s own PHP does not load (xdebug.mode), are written as given. '
            .'The named directives change and the others stay; null removes one. With replace true, settings is the whole set instead, and {} clears it.',
        security: [['bearerAuth' => []]],
        tags: ['PHP'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['php_version', 'settings'],
            properties: [
                new OA\Property(property: 'php_version', type: 'string', example: '8.2'),
                new OA\Property(property: 'settings', type: 'object', example: ['memory_limit' => '256M', 'max_execution_time' => null]),
                new OA\Property(property: 'replace', type: 'boolean', default: false, description: 'Replace the whole set with settings instead of changing only the directives it names.'),
            ],
        )),
        responses: [
            new OA\Response(response: 204, description: 'INI settings updated'),
            new OA\Response(response: 422, description: 'Not a PHP hosting project, or invalid settings', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * Not while the PHP webserver is switched: the switch rebuilds the account's PHP services, so the restart this save
     * ends with failed, as a PHP version change does then.
     */
    public function updateCustomIniSettings(string $username, UserPhpUpdateCustomIniSettingsRequest $request, EngineSystem $system): JsonResponse
    {
        $user = $this->projectOr404($username);
        ProjectCreator::refuseWhileWebserverSwitches();

        /** @var array{php_version: string, settings: array<string, ?string>, replace?: bool} */
        $params = $request->validated();
        (new CustomIniSettings($system))->update($user, $params['php_version'], $params['settings'], (bool) ($params['replace'] ?? false));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[OA\Get(
        path: '/projects/{username}/php/error-log',
        summary: 'Get the PHP error log of a project',
        description: 'PHP hosting projects read their own php_error.log, written by the PHP handlers into the project log '
            .'directory. A dind project returns its application service container output instead, with file null. '
            .'"since" drops classic lines whose timestamp is older. On classic hosting the log is project-wide, so '
            .'"domain" only checks that the domain belongs to the project. Lines come from php_error.log alone: once '
            .'it is rotated (at 10 MB, three rotations kept, compressed), its older lines are in the files "rotated" '
            .'lists, newest first, which GET /projects/{username}/domains/{domain}/log-files/{file}?all_webservers=1 '
            .'downloads as it downloads php_error.log.',
        security: [['bearerAuth' => []]],
        tags: ['PHP'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 200, minimum: 1, maximum: 5000)),
            new OA\Parameter(name: 'since', description: 'Only lines written after this: '.LogTime::EXPECTED.'.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The newest lines of the PHP error log, oldest first', content: new OA\JsonContent(ref: '#/components/schemas/PhpErrorLog')),
            new OA\Response(response: 404, description: 'Domain not found for this project', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function errorLog(string $username, PhpErrorLogRequest $request, EngineSystem $system): JsonResponse
    {
        $user = $this->projectOr404($username);

        /** @var array{lines?: int, since?: string, domain?: string} $params */
        $params = $request->validated();
        $data = PhpErrorLog::for($user, $system)->read(
            (int) ($params['lines'] ?? 200),
            $params['since'] ?? null,
            $params['domain'] ?? null,
        );

        // A PHP warning often quotes latin-1 bytes: substitute them rather than fail the whole answer.
        return new JsonResponse(['data' => $data], 200, [], JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
