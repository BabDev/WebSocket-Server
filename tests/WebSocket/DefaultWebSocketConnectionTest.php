<?php declare(strict_types=1);

namespace BabDev\WebSocket\Server\Tests\WebSocket;

use BabDev\WebSocket\Server\Connection;
use BabDev\WebSocket\Server\Connection\ArrayAttributeStore;
use BabDev\WebSocket\Server\Connection\AttributeStore;
use BabDev\WebSocket\Server\Tests\Fixtures\RecordingConnection;
use BabDev\WebSocket\Server\WebSocket\DefaultWebSocketConnection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Ratchet\RFC6455\Messaging\DataInterface;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

final class DefaultWebSocketConnectionTest extends TestCase
{
    public function testProvidesTheAttributeStoreFromTheDecoratedConnection(): void
    {
        /** @var Stub&AttributeStore $attributeStore */
        $attributeStore = $this->createStub(AttributeStore::class);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->once())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $this->assertSame(
            $attributeStore,
            new DefaultWebSocketConnection($decoratedConnection)->getAttributeStore(),
        );
    }

    public function testProvidesTheDecoratedConnection(): void
    {
        /** @var Stub&Connection $decoratedConnection */
        $decoratedConnection = $this->createStub(Connection::class);

        $this->assertSame(
            $decoratedConnection,
            new DefaultWebSocketConnection($decoratedConnection)->getConnection(),
        );
    }

    public function testSendsAMessageWhenTheWebsocketStateIsNotClosing(): void
    {
        $attributeStore = new ArrayAttributeStore();
        $attributeStore->set('websocket.closing', false);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->once())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->expects($this->once())
            ->method('send');

        new DefaultWebSocketConnection($decoratedConnection)->send('Hello World!');
    }

    public function testDoesNotSendAMessageWhenTheWebsocketStateIsClosing(): void
    {
        $attributeStore = new ArrayAttributeStore();
        $attributeStore->set('websocket.closing', true);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->once())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->expects($this->never())
            ->method('send');

        new DefaultWebSocketConnection($decoratedConnection)->send('Hello World!');
    }

    public function testClosesAConnectionWithACode(): void
    {
        $attributeStore = new ArrayAttributeStore();
        $attributeStore->set('websocket.closing', false);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->atLeastOnce())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->expects($this->once())
            ->method('send');

        $decoratedConnection->expects($this->once())
            ->method('close');

        new DefaultWebSocketConnection($decoratedConnection)->close(1000);

        $this->assertTrue($attributeStore->get('websocket.closing'));
    }

    public function testClosesAConnectionWithADataObject(): void
    {
        $attributeStore = new ArrayAttributeStore();
        $attributeStore->set('websocket.closing', false);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->atLeastOnce())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->expects($this->once())
            ->method('send');

        $decoratedConnection->expects($this->once())
            ->method('close');

        /** @var MockObject&DataInterface $data */
        $data = $this->createMock(DataInterface::class);
        $data->expects($this->once())
            ->method('getContents')
            ->willReturn('Signing off!');

        new DefaultWebSocketConnection($decoratedConnection)->close($data);

        $this->assertTrue($attributeStore->get('websocket.closing'));
    }

    public function testClosesAConnectionWithoutSendingAMessageWhenTheWebsocketStateIsClosing(): void
    {
        $attributeStore = new ArrayAttributeStore();
        $attributeStore->set('websocket.closing', true);

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->expects($this->once())
            ->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->expects($this->never())
            ->method('send');

        $decoratedConnection->expects($this->never())
            ->method('close');

        new DefaultWebSocketConnection($decoratedConnection)->close(1000);
    }

    #[TestDox('Does not send data or close again when the connection is used while it is being closed')]
    public function testDoesNotSendOrCloseAgainWhenUsedWhileClosing(): void
    {
        $attributeStore = new ArrayAttributeStore();

        $sent = [];

        /** @var MockObject&Connection $decoratedConnection */
        $decoratedConnection = $this->createMock(Connection::class);
        $decoratedConnection->method('getAttributeStore')
            ->willReturn($attributeStore);

        $decoratedConnection->method('send')
            ->willReturnCallback(static function (string $data) use (&$sent): void {
                $sent[] = $data;
            });

        $connection = new DefaultWebSocketConnection($decoratedConnection);

        // Simulates the close event being emitted synchronously, with a listener using the connection being closed
        $decoratedConnection->expects($this->once())
            ->method('close')
            ->willReturnCallback(static function () use ($connection): void {
                $connection->send('Goodbye');
                $connection->close();
            });

        $connection->close();

        $this->assertCount(1, $sent, 'Only the close frame should be sent.');
        $this->assertSame(Frame::OP_CLOSE, \ord($sent[0][0]) & 0x0F);
    }

    #[TestDox('Waits for the client to answer a close started by the server when the close handshake timeout is enabled')]
    public function testWaitsForTheClientCloseFrameWhenTheCloseHandshakeTimeoutIsEnabled(): void
    {
        [$loop, $timeout] = $this->createLoopCapturingTimer();

        $connection = new RecordingConnection();

        new DefaultWebSocketConnection($connection, $loop, 2.0)->close(1001);

        $this->assertCount(1, $connection->sent, 'The close frame should be sent.');
        $this->assertSame(0, $connection->closeCount, 'The connection should stay open until the client answers.');
        $this->assertTrue($connection->getAttributeStore()->get('websocket.closing'));
        $this->assertTrue($connection->getAttributeStore()->has('websocket.awaiting_close'));
        $this->assertEqualsWithDelta(2.0, $timeout->interval, \PHP_FLOAT_EPSILON);
    }

    #[TestDox('Closes the connection when the client does not answer before the close handshake timeout')]
    public function testClosesTheConnectionWhenTheCloseHandshakeTimesOut(): void
    {
        [$loop, $timeout] = $this->createLoopCapturingTimer();

        $connection = new RecordingConnection();

        new DefaultWebSocketConnection($connection, $loop, 2.0)->close(1001);

        $this->assertIsCallable($timeout->callback);

        ($timeout->callback)();

        $this->assertSame(1, $connection->closeCount);
        $this->assertFalse($connection->getAttributeStore()->has('websocket.awaiting_close'));
    }

    #[TestDox('Closes the connection and cancels the timeout when the client answers a close started by the server')]
    public function testCompletesTheCloseHandshakeWhenTheClientAnswers(): void
    {
        [$loop, $timeout] = $this->createLoopCapturingTimer();

        $webSocketConnection = new DefaultWebSocketConnection($connection = new RecordingConnection(), $loop, 2.0);
        $webSocketConnection->close(1001);
        $webSocketConnection->onCloseFrame(new Frame(pack('n', 1001), true, Frame::OP_CLOSE));

        $this->assertCount(1, $connection->sent, 'The close frame of the client should not be echoed.');
        $this->assertSame(1, $connection->closeCount);
        $this->assertTrue($timeout->canceled);
        $this->assertFalse($connection->getAttributeStore()->has('websocket.awaiting_close'));
    }

    #[TestDox('Echoes a close started by the client and closes the connection immediately')]
    public function testEchoesACloseStartedByTheClient(): void
    {
        [$loop, $timeout] = $this->createLoopCapturingTimer();

        $connection = new RecordingConnection();

        new DefaultWebSocketConnection($connection, $loop, 2.0)->onCloseFrame(new Frame(pack('n', 1000), true, Frame::OP_CLOSE));

        $this->assertCount(1, $connection->sent, 'The close frame should be echoed.');
        $this->assertSame(1, $connection->closeCount);
        $this->assertNull($timeout->callback, 'No close handshake timeout should be started.');
        $this->assertTrue($connection->getAttributeStore()->get('websocket.closing'));
    }

    #[TestDox('Cancels the close handshake timeout when the connection is closed by the client')]
    public function testCancelsTheCloseHandshakeTimeout(): void
    {
        [$loop, $timeout] = $this->createLoopCapturingTimer();

        $webSocketConnection = new DefaultWebSocketConnection($connection = new RecordingConnection(), $loop, 2.0);
        $webSocketConnection->close(1001);
        $webSocketConnection->cancelCloseHandshakeTimeout();

        $this->assertTrue($timeout->canceled);
        $this->assertSame(0, $connection->closeCount);
        $this->assertFalse($connection->getAttributeStore()->has('websocket.awaiting_close'));
    }

    /**
     * @return array{LoopInterface, object{interval: float|null, callback: (callable(): void)|null, canceled: bool}}
     */
    private function createLoopCapturingTimer(): array
    {
        $timeout = new class {
            public ?float $interval = null;

            /**
             * @var (callable(): void)|null
             */
            public $callback;

            public bool $canceled = false;
        };

        $timer = $this->createStub(TimerInterface::class);

        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')
            ->willReturnCallback(static function (float|int $interval, callable $callback) use ($timeout, $timer): TimerInterface {
                $timeout->interval = (float) $interval;
                $timeout->callback = $callback;

                return $timer;
            });

        $loop->method('cancelTimer')
            ->willReturnCallback(static function (TimerInterface $canceledTimer) use ($timeout, $timer): void {
                $timeout->canceled = $canceledTimer === $timer;
            });

        return [$loop, $timeout];
    }
}
