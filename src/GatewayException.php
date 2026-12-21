<?php
declare(strict_types=1);

namespace Ismers\Gateway;

use RuntimeException;
use Throwable;

final class GatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly string $errorCode = 'bad_request', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
