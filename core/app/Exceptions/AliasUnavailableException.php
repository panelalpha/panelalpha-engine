<?php

namespace App\Exceptions;

use Exception;

/** The name is already a domain, an alias or a tunnel hostname on this engine, so it cannot become an alias. */
class AliasUnavailableException extends Exception {}
