<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Exception;

/**
 * Thrown when an operation is not allowed in the current state
 * (e.g. starting a meeting that is not planned).
 */
class ConflictException extends \Exception {
}
