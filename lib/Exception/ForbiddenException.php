<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Exception;

/**
 * Thrown when the current user lacks the role required for an operation.
 */
class ForbiddenException extends \Exception {
}
