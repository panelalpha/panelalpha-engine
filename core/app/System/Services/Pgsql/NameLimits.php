<?php

namespace App\System\Services\Pgsql;

use App\System\Services\Pgsql;

/** How long a prefixed PostgreSQL name may be. */
final class NameLimits
{
    /** A database's owner role is its name plus {@see Pgsql::OWNER_SUFFIX}, and has to fit the same limit. */
    public const DATABASE = Pgsql::MAX_IDENTIFIER_LENGTH - 6;

    public const USER = Pgsql::MAX_IDENTIFIER_LENGTH;
}
