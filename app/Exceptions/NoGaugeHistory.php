<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The Hydrology archive doesn't hold this gauge's history. Some live gauges
 * are never archived, so this is expected, not a fault.
 */
class NoGaugeHistory extends RuntimeException
{
}
