<?php

namespace Tests\Integration;

use App\Http\Requests\FtpAccountUpdateRequest;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * getQuota() cannot tell "quota/unlimited_quota not sent" from "a 0-byte
 * quota asked for"; quotaProvided() lets the controller keep the existing
 * quota on a password-only update.
 */
class FtpAccountUpdateRequestTest extends TestCase
{
    public function test_neither_field_sent_is_not_provided(): void
    {
        $this->assertFalse($this->request(['password' => 'newpass123'])->quotaProvided());
    }

    public function test_quota_alone_counts_as_provided(): void
    {
        $this->assertTrue($this->request(['quota' => 500])->quotaProvided());
    }

    public function test_unlimited_quota_false_still_counts_as_provided(): void
    {
        $this->assertTrue($this->request(['unlimited_quota' => false])->quotaProvided());
    }

    private function request(array $payload): FtpAccountUpdateRequest
    {
        $base = Request::create('/ftp-accounts/x', 'PUT', $payload);

        return FtpAccountUpdateRequest::createFrom($base);
    }
}
