<?php

namespace Tests\Support;

use App\System\Services\Mysql\Users;
use ArrayObject;
use PDO;
use Throwable;

/**
 * A {@see RecordingMysql} whose users also say how each signs in, as mysql.global_priv would answer: what a deleted
 * project's snapshot asks the server for. The users it knows exist; dropping one is recorded with the other calls.
 */
class SignInRecordingMysql extends RecordingMysql
{
    /** @var array<string, array{plugin: string, hash: ?string}> user => how it signs in; a user left out does not exist */
    public array $logins = [];

    /** Thrown instead of an answer, as a server that refuses the lookup. */
    public ?Throwable $refusal = null;

    /** @var ArrayObject<int, string> the users asked about, in order */
    public ArrayObject $asked;

    public function __construct()
    {
        parent::__construct();
        $this->asked = new ArrayObject;
    }

    public function users(): Users
    {
        return new class(new PDO('sqlite::memory:'), $this->logins, $this->refusal, $this->asked, $this->calls) extends Users
        {
            /**
             * @param  array<string, array{plugin: string, hash: ?string}>  $logins
             * @param  ArrayObject<int, string>  $asked
             * @param  ArrayObject<int, list<string>>  $calls
             */
            public function __construct(
                PDO $pdo,
                private readonly array $logins,
                private readonly ?Throwable $refusal,
                private readonly ArrayObject $asked,
                private readonly ArrayObject $calls,
            ) {
                parent::__construct($pdo, '%');
            }

            public function userExists(string $name): bool
            {
                return isset($this->logins[$name]);
            }

            public function deleteUser(string $name): void
            {
                $this->calls[] = ['deleteUser', $name];
            }

            public function authentication(string $name): ?array
            {
                $this->asked[] = $name;
                if ($this->refusal !== null) {
                    throw $this->refusal;
                }

                return $this->logins[$name] ?? null;
            }
        };
    }
}
