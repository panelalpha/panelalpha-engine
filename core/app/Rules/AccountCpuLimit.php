<?php

namespace App\Rules;

use App\Lib\Host\HostCpus;
use Closure;

/** A project's `cpu_limit` as Docker takes it for the account's container ({@see HostCpus}). */
final class AccountCpuLimit implements ProblemRule
{
    use RaisesProblem;

    public function __construct(private readonly ?int $hostCpus = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $message = HostCpus::problem((float) $value, $this->hostCpus ?? HostCpus::count());
        if ($message !== null) {
            $this->reject(['field' => $attribute, 'code' => $attribute.'_max', 'message' => $message], $fail);
        }
    }
}
