<?php

namespace App\Http\Controllers;

use App\Http\Requests\DomainReplacePhpDirectivesRequest;
use App\Http\Requests\DomainSetPhpVersionRequest;
use App\Http\Resources\DomainResource;
use App\Lib\Domains\DomainPhpVersion;
use App\Models\Domain;
use App\System;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

class DomainController extends Controller
{
    #[OA\Get(
        path: '/domains/{domain}',
        summary: 'Get a domain by name (system-wide)',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Domain details', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $domain): DomainResource|JsonResponse
    {
        $domainModel = $this->domainOr404($domain);

        return new DomainResource($domainModel);
    }

    #[OA\Get(
        path: '/domains/{domain}/php-version',
        summary: 'Get PHP version for a domain',
        description: 'null for a dind project, whose app runs PHP from its own image: there is no version here to set.',
        security: [['bearerAuth' => []]],
        tags: ['Domain PHP'],
        parameters: [new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'PHP version', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'string', example: '8.2', nullable: true)],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function getPhpVersion(string $domain): JsonResponse
    {
        $domainModel = $this->domainOr404($domain);

        // What PUT would accept: a dind project's stored version is one nothing reads.
        $version = DomainPhpVersion::applies(new System, $domainModel) ? $domainModel->getPhpVersion() : null;

        return new JsonResponse(['data' => $version]);
    }

    #[OA\Put(
        path: '/domains/{domain}/php-version',
        summary: 'Set PHP version for a domain (PHP hosting projects only)',
        description: 'PHP hosting projects only: a dind app runs PHP from its own image, and a dind project answers 422. Set the version in the image instead.',
        security: [['bearerAuth' => []]],
        tags: ['Domain PHP'],
        parameters: [new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['version'],
            properties: [new OA\Property(property: 'version', type: 'string', example: '8.2')],
        )),
        responses: [
            new OA\Response(response: 204, description: 'PHP version set'),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another PHP version change of the same project is still running, the PHP webserver is being switched (problems[].code webserver_switching), or the domain\'s project is suspended (code project_suspended)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function setPhpVersion(string $domain, DomainSetPhpVersionRequest $request): JsonResponse
    {
        $domainModel = $this->domainOr404($domain);

        /** @var array{version: string} */
        $params = $request->validated();
        (new DomainPhpVersion)->set($domainModel, $params['version']);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[OA\Get(
        path: '/domains/{domain}/php-directives',
        summary: 'Get domain PHP directives',
        security: [['bearerAuth' => []]],
        tags: ['Domain PHP'],
        parameters: [new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Domain PHP directives', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', example: ['memory_limit' => '256M'])],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Directive file is not valid INI', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function getPhpDirectives(string $domain, System $system): JsonResponse
    {
        $domainModel = $this->domainOr404($domain);

        $data = $domainModel->user->project($system)->php()->getDomainDirectives($domainModel);

        return new JsonResponse([
            'data' => $data === [] ? new \stdClass : $data,
        ]);
    }

    #[OA\Put(
        path: '/domains/{domain}/php-directives',
        summary: 'Replace domain PHP directives (PHP hosting projects only)',
        description: 'PHP hosting projects only: a dind app runs PHP from its own image and reads neither the domain file nor php.ini, so a dind project answers 422. Set the directive in the image instead. '
            .'A directive whose type is known (a size such as memory_limit, a whole number such as max_execution_time, On/Off, display_errors, session.cookie_samesite, date.timezone) is refused with a 422 naming it when PHP could not read the value; a value already stored for that directive is kept as it is. '
            .'A directive name PHP does not know (a typo such as memroy_limit) is refused with a 422 `unknown_field` naming it, as is a body key other than `settings`; '
            .'a name already stored, and one of a PHP extension the engine\'s own PHP does not load (xdebug.mode), is written as given. '
            .'The settings are the whole set: a directive with an empty or null value is left out (that clears it), and an empty object removes the file. '
            .'Each setting is written to the document root\'s .user.ini, which PHP reads without an error but does not apply for a directive '
            .'it takes only from php.ini (disable_functions, allow_url_fopen): such a directive is refused with a 422 `system_only` naming it, '
            .'unless the file already holds that value.',
        security: [['bearerAuth' => []]],
        tags: ['Domain PHP'],
        parameters: [new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['settings'],
            properties: [
                new OA\Property(property: 'settings', type: 'object', example: ['memory_limit' => '256M']),
            ],
        )),
        responses: [
            new OA\Response(response: 204, description: 'Domain PHP directives replaced'),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The domain\'s project is suspended (code project_suspended)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error: a value PHP cannot read, an unknown directive name or body key (`unknown_field`), or a directive PHP takes only from php.ini (`system_only`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function setPhpDirectives(string $domain, DomainReplacePhpDirectivesRequest $request, System $system): JsonResponse
    {
        $domainModel = $this->domainOr404($domain);

        /** @var array{settings: array<string, ?string>} */
        $params = $request->validated();
        $domainModel->user->project($system)->php()->replaceDomainDirectives($domainModel, $params['settings']);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    private function domainOr404(string $domain): Domain
    {
        return Domain::findByName($domain) ?? abort(new JsonResponse(['message' => 'Not found'], 404));
    }
}
