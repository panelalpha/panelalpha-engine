<?php

namespace Tests\Support;

use PDOStatement;

/** A statement that fails as sites-db does when it runs, not when it is prepared. */
class RefusingPdoStatement extends PDOStatement
{
    public ?string $refusal = null;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        if ($this->refusal !== null) {
            throw new \PDOException($this->refusal);
        }

        return parent::execute($params);
    }
}
