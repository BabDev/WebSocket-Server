<?php declare(strict_types=1);

namespace BabDev\WebSocket\Server\WebSocket;

use BabDev\WebSocket\Server\Connection;
use BabDev\WebSocket\Server\Connection\AttributeKey;
use BabDev\WebSocket\Server\Connection\AttributeStore;
use Ratchet\RFC6455\Messaging\DataInterface;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * The websocket connection is a connection class decorating another {@see Connection} adding support for
 * processing messages using the `ratchet/rfc6455` package.
 *
 * When an event loop and a close handshake timeout are provided, a close started by the server waits for the client
 * to answer with its own close frame before closing the underlying connection, as described by section 7.1.1 of
 * RFC 6455. Without them, the underlying connection is closed as soon as the close frame is sent.
 */
final readonly class DefaultWebSocketConnection implements WebSocketConnection
{
    public function __construct(
        private Connection $connection,
        private ?LoopInterface $loop = null,
        private ?float $closeHandshakeTimeout = null,
    ) {}

    public function getAttributeStore(): AttributeStore
    {
        return $this->connection->getAttributeStore();
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function send(string|DataInterface $data): void
    {
        if (false === $this->getAttributeStore()->get(AttributeKey::WEBSOCKET_CLOSING, false)) {
            if (!$data instanceof DataInterface) {
                $data = new Frame($data);
            }

            $this->connection->send($data->getContents());
        }
    }

    public function close(mixed $data = 1000): void
    {
        if (true === $this->getAttributeStore()->get(AttributeKey::WEBSOCKET_CLOSING, false)) {
            return;
        }

        $this->sendCloseFrame($data);

        if ($this->loop instanceof LoopInterface && null !== $this->closeHandshakeTimeout) {
            // Closing the underlying connection straight after the close frame means the client's reply reaches a closed
            // socket, which answers with a reset; an intermediary such as a load balancer can then drop the close frame
            // and report an abnormal closure to the client, so the connection is left open until the client replies
            $timer = $this->loop->addTimer($this->closeHandshakeTimeout, function (): void {
                $this->getAttributeStore()->remove(AttributeKey::WEBSOCKET_AWAITING_CLOSE);

                $this->connection->close();
            });

            $this->getAttributeStore()->set(AttributeKey::WEBSOCKET_AWAITING_CLOSE, $timer);
            $this->getAttributeStore()->set(AttributeKey::WEBSOCKET_CLOSING, true);

            return;
        }

        // Closing the connection can synchronously trigger the close event, so the connection must be marked as closing first
        $this->getAttributeStore()->set(AttributeKey::WEBSOCKET_CLOSING, true);

        $this->connection->close();
    }

    /**
     * Handles a close frame received from the client.
     *
     * If the server started the close, the frame completes the close handshake. Otherwise, the client started the
     * close, so the frame is echoed back before the underlying connection is closed.
     *
     * @internal
     */
    public function onCloseFrame(FrameInterface $frame): void
    {
        if ($this->getAttributeStore()->has(AttributeKey::WEBSOCKET_AWAITING_CLOSE)) {
            $this->cancelCloseHandshakeTimeout();

            $this->connection->close();

            return;
        }

        if (true === $this->getAttributeStore()->get(AttributeKey::WEBSOCKET_CLOSING, false)) {
            return;
        }

        $this->sendCloseFrame($frame);

        // Closing the connection can synchronously trigger the close event, so the connection must be marked as closing first
        $this->getAttributeStore()->set(AttributeKey::WEBSOCKET_CLOSING, true);

        $this->connection->close();
    }

    /**
     * Cancels the timer waiting for the client to answer a close started by the server.
     *
     * @internal
     */
    public function cancelCloseHandshakeTimeout(): void
    {
        $timer = $this->getAttributeStore()->get(AttributeKey::WEBSOCKET_AWAITING_CLOSE);

        $this->getAttributeStore()->remove(AttributeKey::WEBSOCKET_AWAITING_CLOSE);

        if ($timer instanceof TimerInterface) {
            $this->loop?->cancelTimer($timer);
        }
    }

    private function sendCloseFrame(mixed $data): void
    {
        if ($data instanceof DataInterface) {
            $this->send($data);
        } else {
            $this->send(new Frame(pack('n', $data), true, Frame::OP_CLOSE));
        }
    }
}
