<?php

namespace App\Http\Requests\Concerns;

trait ReadsFtpQuota
{
    /**
     * The quota's rules. The `int` rule passes JSON `true` as 1, which became a 1 MB quota: a boolean is no number of
     * megabytes (`unlimited_quota` is the flag).
     *
     * @return list<mixed>
     */
    protected static function quotaRules(): array
    {
        return [
            // `unlimited_quota: false` with no quota made an account without one, or turned a limited account
            // unlimited on update: an account that is not unlimited needs its number of megabytes.
            'required_if_declined:unlimited_quota',
            'nullable',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_bool($value)) {
                    $fail('Quota must be a number of megabytes; send unlimited_quota for an account without one.');
                }
            },
            'int',
            'min:0',
        ];
    }

    /** The message of a limited account sent without a quota ({@see quotaRules()}). */
    public const QUOTA_REQUIRED_MESSAGE = 'Enter a quota in MB, or send unlimited_quota true for an account without one.';

    /**
     * The quota in MB the request asks for; null when the account is to have
     * no quota of its own. A missing quota and an explicit 0 are the same
     * request.
     */
    public function getQuota(): ?int
    {
        if ($this->boolean('unlimited_quota')) {
            return null;
        }
        $quota = (int) $this->get('quota');

        return $quota > 0 ? $quota : null;
    }
}
