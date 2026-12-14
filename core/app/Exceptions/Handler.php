<?php

namespace App\Exceptions;

use App\Http\Responses\PathSafeJsonResponse;
use App\Http\Responses\Refusal;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Models\User;
use App\Rules\RuleExpectation;
use App\System\Project\Git\Exception as GitException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<Throwable>, LogLevel::*>
     */
    protected $levels = [];

    /**
     * Exception types that are not reported: each is a 409 the client is told
     * how to act on (a busy project, a deploy already queued), not a fault.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        ProjectBusyException::class,
        DeployBusyException::class,
        TunnelHostnameUnavailableException::class,
        BackupContainerReadOnlyException::class,
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        'secret',
    ];

    public const NUL_BYTE = 'nul_byte';

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        // The api group's JsonMiddleware sets `Accept: application/json` only once a
        // route matched: a wrong method (405) or a refusal before it was answered
        // with Laravel's HTML error page. Every /api answer is JSON, whatever the
        // client sent.
        $this->shouldRenderJsonWhen(static fn (Request $request): bool => $request->is('api', 'api/*', 'mcp', 'mcp/*') || $request->expectsJson());
        $this->map(ModelNotFoundException::class, fn (ModelNotFoundException $e) => self::modelNotFound($e));
        $this->renderConflictsAs409();
        $this->renderable(fn (DockerErrorException $e) => self::dockerError($e));
        $this->renderable(fn (WebserverNotRunningException $e, Request $request) => Refusal::json(
            503, 'webserver', WebserverNotRunningException::CODE, $e->getMessage(), self::project($request)
        ));
        $this->renderable(fn (MethodNotAllowedHttpException $e, Request $request) => self::unknownApiPath($request));
        $this->renderable(fn (MysqlUserRefusedException $e, Request $request) => $this->convertValidationExceptionToResponse($e->asProblem(), $request));
        $this->renderable(fn (\ValueError $e, Request $request) => self::nulByte($e, $request));
        $this->renderable(fn (Throwable $e) => HostDiskFullException::causedBy($e) ? self::hostDiskFull() : null);
    }

    private static function hostDiskFull(): JsonResponse
    {
        return new JsonResponse(['message' => HostDiskFullException::MESSAGE], HostDiskFullException::STATUS);
    }

    /**
     * A NUL byte a request's rules let through reaches PHP's C-string functions (escapeshellarg(), bcrypt, a path), which
     * throw ValueError, a 500 for the caller's own input. Each field is refused by name where it is validated;
     * this keeps any it was missed on a 422.
     */
    private static function nulByte(\ValueError $e, Request $request): ?JsonResponse
    {
        if (preg_match('/null (?:byte|character)/i', $e->getMessage()) !== 1) {
            return null;
        }

        return Refusal::json(422, 'body', self::NUL_BYTE, 'A value in this request contains a NUL byte, which it cannot hold.', self::project($request));
    }

    /**
     * A path only the GET fallback matches is not found, whatever the method: the router offers the fallback's GET as
     * the method allowed, so `PUT /api/domains//php-directives` answered 405 naming GET and HEAD. A path a
     * real route serves with another method stays 405.
     */
    private static function unknownApiPath(Request $request): ?JsonResponse
    {
        if (! $request->is('api', 'api/*')) {
            return null;
        }
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! $route->isFallback && $route->matches($request, false)) {
                return null;
            }
        }

        return new JsonResponse(['message' => 'Not Found'], 404);
    }

    /**
     * Name what was missing instead of Laravel's model class; the API calls a User a project.
     */
    private static function modelNotFound(ModelNotFoundException $e): NotFoundHttpException
    {
        $model = $e->getModel();
        $what = match (true) {
            $model === null => '',
            $model === User::class => 'Project ',
            default => ucfirst(Str::snake(class_basename($model), ' ')).' ',
        };

        return new NotFoundHttpException($what === '' ? 'Not found' : $what.'not found', $e);
    }

    /**
     * A deploy lock conflict or a busy project is a domain condition raised from
     * HTTP, queue and CLI alike; only the HTTP boundary knows it reads as 409.
     * A name the engine could not allocate carries its stable code beside the
     * message, since a client's next move differs from a busy project's.
     */
    private function renderConflictsAs409(): void
    {
        $this->renderable(fn (DeployAlreadyRunningException $e) => self::conflict($e->getMessage()));
        $this->renderable(fn (MissingLinuxUserException $e) => self::conflict($e->getMessage()));
        $this->renderable(fn (ProjectBusyException $e, $request) => self::busy($e->getMessage(), $e->problem(), $request));
        $this->renderable(fn (DeployBusyException $e, $request) => self::busy($e->getMessage(), $e->problem(), $request, ['task_id' => $e->task?->id]));
        $this->renderable(fn (TunnelHostnameUnavailableException $e) => self::conflict(
            $e->getMessage(),
            ['code' => TunnelHostnameUnavailableException::CODE]
        ));
        $this->renderable(fn (BackupContainerReadOnlyException $e, $request) => self::readOnlyContainer($e, $request));
        $this->renderable(fn (WebserverConfigRejectedException $e, $request) => Refusal::json(
            409, 'webserver', WebserverConfigRejectedException::CODE, $e->getMessage(), self::project($request)
        ));
        $this->renderable(fn (AccountGoneException $e, Request $request) => self::accountGone($request));
    }

    /**
     * A command the broker refused because a delete had already removed the project's account: answered as the delete
     * leaves the project, 409 while it runs and 404 once the project is gone, not as a 500 a client retries. Any other
     * project without its account is left to the default answer.
     */
    private static function accountGone(Request $request): ?JsonResponse
    {
        $project = self::project($request);
        if ($project === null) {
            return null;
        }
        if (DeployLock::heldBy($project) === DeployLock::HOLDER_DELETE) {
            $deleting = ProjectBusyException::deleting($project);

            return self::busy($deleting->getMessage(), $deleting->problem(), $request);
        }
        if (! User::query()->where('username', $project)->exists()) {
            return new JsonResponse(['message' => 'Project not found'], 404);
        }

        return null;
    }

    /** A write or delete a read-only backup store refused, as a 409 naming the store. */
    private static function readOnlyContainer(BackupContainerReadOnlyException $e, Request $request): JsonResponse
    {
        return Refusal::json(409, 'container', BackupContainerReadOnlyException::CODE, $e->getMessage(), self::project($request), ['container' => $e->container]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function conflict(string $message, array $extra = []): JsonResponse
    {
        return new JsonResponse(['message' => $message] + $extra, 409);
    }

    /**
     * A project something else is working on, as a 409 with the problem and its hints.
     *
     * @param  array{code: string, task_id?: int}  $problem
     * @param  array<string, mixed>  $extra
     */
    private static function busy(string $message, array $problem, Request $request, array $extra = []): JsonResponse
    {
        $response = Refusal::json(409, 'project', $problem['code'], $message, self::project($request), array_diff_key($problem, ['code' => true]));

        return $response->setData($extra + (array) $response->getData(true));
    }

    /** The project a request is about, when its route names one. */
    private static function project(Request $request): ?string
    {
        $username = $request->route('username');

        return is_string($username) && $username !== '' ? $username : null;
    }

    /**
     * Rendered rather than reported, since it decides the response: the daemon's
     * own message, 503 for a stopped or restarting container (retryable), else 422.
     */
    private static function dockerError(DockerErrorException $e): JsonResponse
    {
        if (HostDiskFullException::inDockerOutput($e->getMessage())) {
            return self::hostDiskFull();
        }
        $message = Str::betweenFirst($e->getMessage(), 'Error response from daemon: ', "\n")
            ?: $e->getMessage();

        return new JsonResponse(['message' => $message], $e->isContainerUnavailable() ? 503 : 422);
    }

    /**
     * Failures a command's user can act on print as plain lines on stderr;
     * anything else keeps artisan's own rendering.
     *
     * @param  OutputInterface  $output
     */
    public function renderForConsole($output, Throwable $e)
    {
        if (! self::renderPlainForConsole($output, $e)) {
            parent::renderForConsole($output, $e);
        }
    }

    /**
     * Print a failure the user can act on as plain lines on stderr. Returns
     * false, printing nothing, for any other exception.
     */
    public static function renderPlainForConsole(OutputInterface $output, Throwable $e): bool
    {
        $lines = match (true) {
            $e instanceof ValidationException => collect($e->errors())->flatten()->all(),
            $e instanceof NotFoundException,
            $e instanceof BackupContainerReadOnlyException,
            $e instanceof DeployAlreadyRunningException,
            $e instanceof DockerErrorException,
            $e instanceof WebserverConfigRejectedException,
            $e instanceof WebserverNotRunningException,
            $e instanceof GitException => [$e->getMessage()],
            default => null,
        };

        if ($lines === null) {
            return false;
        }

        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        foreach ($lines as $line) {
            $stderr->writeln('<error>'.OutputFormatter::escape(trim((string) $line)).'</error>');
        }

        return true;
    }

    /**
     * The validation response, with `problems` beside `errors` where the
     * thrower had more to say than a sentence.
     *
     * `errors` keeps its shape exactly -- every existing client reads it, and
     * a form has no use for a slug. What is added is the half a program
     * needs: a field, a stable code, and whatever context the failure carried.
     * A ProblemException brings its own problems; any other failure gets one per
     * message with what was expected.
     *
     * A message may name a file the request sent, and a file name need not be UTF-8: those bytes read as U+FFFD
     * instead of failing the encoding with a 500 (the body is the parent's).
     *
     * @return JsonResponse
     */
    protected function invalidJson($request, ValidationException $exception)
    {
        $response = new PathSafeJsonResponse([
            'message' => $exception->getMessage(),
            'errors' => $exception->errors(),
        ], $exception->status);

        $problems = $exception instanceof ProblemException && $exception->problems !== []
            ? $exception->problems
            : RuleExpectation::problems($exception->validator);
        if ($problems === []) {
            return $response;
        }

        /** @var array<string, mixed> $data */
        $data = (array) $response->getData(true);
        $data['problems'] = FindingPresenter::problems($problems, self::project($request));

        return $response->setData($data);
    }
}
