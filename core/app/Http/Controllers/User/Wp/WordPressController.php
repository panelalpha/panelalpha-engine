<?php

namespace App\Http\Controllers\User\Wp;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Http\Controllers\Controller;
use App\Lib\Project\WordPressChangeLock;
use App\System;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\QuotaExceeded;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WpCliRunFailure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;

/**
 * One call on a project\'s WordPress install, answered as {"data": ...}. A
 * WordPress failure keeps its own status and a problem its own field;
 * anything else is a 422 on the controller's field.
 */
abstract class WordPressController extends Controller
{
    /** The field a failure outside the WordPress module is reported under. */
    abstract protected function failureField(): string;

    /** @param callable(WordPress, array<string, mixed>): mixed $call */
    protected function respond(string $username, FormRequest $request, callable $call): JsonResponse
    {
        $validated = $request->validated();
        $project = $this->projectOr404($username);
        $restoring = ProjectBusyException::ofRestoreInto($project);
        if ($restoring !== null) {
            throw $restoring;
        }
        $wordpress = WordPress::for(
            $project,
            self::optional($validated['path'] ?? null),
            app(System::class),
            service: self::optional($validated['service'] ?? null),
            skipPlugins: filter_var($validated['skip_plugins'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );

        try {
            return new JsonResponse(['data' => $call($wordpress, $validated)]);
        } catch (QuotaExceeded $e) {
            throw ProblemException::one($this->failureField(), FileManager::QUOTA_EXCEEDED, $e->getMessage());
        } catch (WordPressException $e) {
            abort(new JsonResponse(['message' => $e->getMessage()], $e->httpStatus));
        } catch (ProblemException $e) {
            throw $e;
        } catch (ProcessException $e) {
            throw ValidationException::withMessages([$this->failureField() => WpCliRunFailure::message($e)]);
        } catch (\Exception $e) {
            throw ValidationException::withMessages([$this->failureField() => $e->getMessage()]);
        }
    }

    /**
     * respond() for a call that changes the install's files, wp-config or database, held by WordPressChangeLock. Its
     * 409 is thrown before respond() runs, which would read it as a failure of the call.
     *
     * @param  callable(WordPress, array<string, mixed>): mixed  $call
     */
    protected function change(string $username, FormRequest $request, callable $call): JsonResponse
    {
        return app(WordPressChangeLock::class)->hold(
            $this->projectOr404($username),
            fn (): JsonResponse => $this->respond($username, $request, $call),
        );
    }

    /** A non-empty string, or null. */
    protected static function optional(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
