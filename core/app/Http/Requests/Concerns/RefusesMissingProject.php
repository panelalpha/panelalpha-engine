<?php

namespace App\Http\Requests\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;

trait RefusesMissingProject
{
    /**
     * A request for a project that does not exist answers 404, as its controller does, before any field is read: the
     * validation ran first and refused a field ("Invalid domain format.", "The start field is required.") of a request
     * that could never have worked.
     */
    protected function refuseMissingProject(): void
    {
        $username = $this->route('username');
        if (is_string($username) && User::findByUsername($username) === null) {
            abort(new JsonResponse(['message' => 'Project not found'], 404));
        }
    }
}
