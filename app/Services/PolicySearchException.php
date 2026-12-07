<?php

namespace App\Services;

use RuntimeException;

/**
 * The policy service could not be used (not configured, unreachable or
 * erroring). This is an infrastructure failure, not a model/user error:
 * ToolLog turns it into a model-readable message and logs it as a warning.
 */
class PolicySearchException extends RuntimeException {}
