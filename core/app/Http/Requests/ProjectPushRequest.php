<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Models\User;
use App\System;
use App\System\Projects;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProjectPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target' => 'required|string',
            'files' => 'sometimes|nullable|boolean',
            'databases' => 'sometimes|nullable|boolean',
            'tables' => 'sometimes|nullable|array|min:1|max:500',
            'tables.*.database' => 'required|string',
            'tables.*.name' => ['required', 'string', 'regex:/^[A-Za-z0-9_$]+$/D'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (! $this->flag('files') && ! $this->flag('databases')) {
                throw ProblemException::one(
                    'files',
                    'nothing_to_push',
                    'Nothing to push: both files and databases are disabled.',
                );
            }

            $username = $this->route('username');
            $target = $this->input('target');
            if (! is_string($username) || $username === '' || ! is_string($target) || $target === '') {
                return;
            }

            $from = User::findByUsername($username);
            $to = User::findByUsername($target);
            if ($from === null || $to === null) {
                return;
            }

            $problems = [
                ...self::pushProblems($from, $to),
                ...Projects::emptyPushProblems($from, $to, $this->flag('files'), $this->flag('databases')),
            ];
            if ($problems !== []) {
                throw ProblemException::of($problems);
            }

            $this->assertTablesApplicable($from);
            $this->assertImportAccounts($from, $to);
            $this->assertSameTablePrefix($from, $to);
        });
    }

    /** A flag left out or sent as null is on. */
    private function flag(string $key): bool
    {
        return $this->input($key) === null || $this->boolean($key);
    }

    private function assertTablesApplicable(User $from): void
    {
        $tables = $this->input('tables');
        if (! is_array($tables) || $tables === []) {
            return;
        }

        if (! $this->flag('databases')) {
            throw ProblemException::one(
                'tables',
                'tables_not_applicable',
                'Selecting tables requires the databases flag.',
            );
        }

        if (Projects::isDind($from)) {
            throw ProblemException::one(
                'tables',
                'tables_not_applicable',
                'Selecting tables is only available for classic projects.',
            );
        }

        $problems = Projects::tableProblems($from, $tables, app(System::class)->mysql()->tables());
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    private function assertImportAccounts(User $from, User $to): void
    {
        $tables = $this->input('tables');
        $problems = Projects::importAccountProblems(
            $from,
            $to,
            $this->flag('databases'),
            is_array($tables) ? array_values($tables) : null,
            app(System::class)->mysql(),
        );
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    private function assertSameTablePrefix(User $from, User $to): void
    {
        $tables = $this->input('tables');
        try {
            $problems = app(System::class)->projects()->tablePrefixProblems(
                $from,
                $to,
                $this->flag('databases'),
                is_array($tables) ? array_values($tables) : null,
            );
        } catch (\Throwable) {
            // The push checks again before it copies anything.
            return;
        }
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    public static function assertCanPush(User $from, User $to): void
    {
        Projects::assertCanPush($from, $to);
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function pushProblems(User $from, User $to): array
    {
        return Projects::pushProblems($from, $to);
    }
}
