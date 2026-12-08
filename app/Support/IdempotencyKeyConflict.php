<?php

namespace App\Support;

use RuntimeException;

/**
 * An idempotency key was already used for a different record (stale form or crafted request).
 */
final class IdempotencyKeyConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This form was already used for another lease. Reload the page and try again.');
    }
}
