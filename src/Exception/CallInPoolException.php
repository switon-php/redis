<?php

declare(strict_types=1);

namespace Switon\Redis\Exception;

use Switon\Redis\Exception;

/**
 * A Redis operation would change or depend on pooled connection state.
 *
 * Use a transient client for batches and scans. Configure a separate URI for another database.
 *
 * @see \Switon\Redis\Exception
 * @see \Switon\Redis\Client
 */
class CallInPoolException extends Exception
{
}
