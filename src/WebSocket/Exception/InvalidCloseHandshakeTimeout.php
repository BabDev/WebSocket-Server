<?php declare(strict_types=1);

namespace BabDev\WebSocket\Server\WebSocket\Exception;

use BabDev\WebSocket\Server\WebSocketException;

class InvalidCloseHandshakeTimeout extends \InvalidArgumentException implements WebSocketException
{
    public function __construct(
        public readonly float $timeout,
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
