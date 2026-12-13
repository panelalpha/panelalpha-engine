<?php

namespace App\Exceptions;

use Exception;

/**
 * A create found its name already held on the host (an account, a home, a project directory or a container) when it
 * came to make the account: nothing of what holds it was made by this create.
 */
class NameHeldOnHostException extends Exception {}
