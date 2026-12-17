<?php

namespace PHPinnacle\Ridge\Tests;

use Amp\DeferredFuture;
use Amp\Socket\ServerSocket;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use PHPinnacle\Ridge\Buffer;
use PHPinnacle\Ridge\Connection;
use PHPinnacle\Ridge\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;
use function Amp\Socket\connect;
use function Amp\Socket\listen;

class ConnectionTest extends TestCase
{
    private const HEARTBEAT_FRAME = "\x08\x00\x00\x00\x00\x00\x00\xCE";

    private ServerSocket $server;

    private ?Socket $peer = null;

    private string $received = '';

    /**
     * @var list<\Throwable>
     */
    private array $loopErrors = [];

    private ?\Closure $previousErrorHandler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = listen('127.0.0.1:0');

        // Read everything the connection writes, without ever answering or closing the socket
        async(function () {
            $this->peer = $this->server->accept();

            while ($this->peer !== null && null !== $chunk = $this->peer->read()) {
                $this->received .= $chunk;
            }
        })->ignore();

        $this->previousErrorHandler = EventLoop::getErrorHandler();
        EventLoop::setErrorHandler(function (\Throwable $error) {
            $this->loopErrors[] = $error;
        });
    }

    protected function tearDown(): void
    {
        $this->peer?->close();
        $this->server->close();
        EventLoop::setErrorHandler($this->previousErrorHandler);

        parent::tearDown();
    }

    public function testConnectedIsFalseWhenTheSocketCannotBeWritten(): void
    {
        $connection = $this->openConnection();

        self::assertTrue($connection->connected());

        // This is what amphp does after a failed write: the write side is shut down, the socket is not closed
        $this->socket($connection)->end();

        self::assertFalse($this->socket($connection)->isClosed());
        self::assertFalse($connection->connected());

        $connection->close();
    }

    public function testPendingReadReturnsNullAfterClose(): void
    {
        $socket = connect($this->server->getAddress()->toString());
        $read = async(fn () => $socket->read());

        delay(0.05);
        $socket->close();

        self::assertNull($read->await(new TimeoutCancellation(1)));
    }

    public function testConnectionIsClosedWhenNoFrameArrivesWithinTheHeartbeatTimeout(): void
    {
        $connection = $this->openConnection();
        $closeEvents = $this->recordCloseEvents($connection);

        $connection->heartbeat(100);

        $this->waitForClose($connection, 3);
        delay(0.5);

        self::assertCount(1, $closeEvents);
        self::assertInstanceOf(ConnectionException::class, $closeEvents[0]);
        self::assertSame('Socket was closed unexpectedly', $closeEvents[0]->getMessage());
        self::assertFalse($connection->connected());
        self::assertSame([], $this->loopErrors);
    }

    public function testHeartbeatsAreSentOnlyAfterNothingWasWrittenForTheInterval(): void
    {
        $connection = $this->openConnection();

        // Interval of 300ms, the watcher runs every 100ms
        $connection->heartbeat(600);
        $connection->write((new Buffer)->append('AMQP'));

        delay(1);
        $connection->close();

        $heartbeats = substr_count($this->received, self::HEARTBEAT_FRAME);

        self::assertGreaterThanOrEqual(2, $heartbeats);
        self::assertLessThanOrEqual(4, $heartbeats);
    }

    public function testNoHeartbeatsAreSentWhileWriting(): void
    {
        $connection = $this->openConnection();

        $connection->heartbeat(600);

        for ($i = 0; $i < 10; $i++) {
            $connection->write((new Buffer)->append('AMQP'));
            delay(0.1);
        }

        $connection->close();

        self::assertSame(0, substr_count($this->received, self::HEARTBEAT_FRAME));
    }

    public function testFailedHeartbeatWriteClosesTheConnectionOnce(): void
    {
        $connection = $this->openConnection();
        $closeEvents = $this->recordCloseEvents($connection);

        $connection->heartbeat(600);
        $connection->write((new Buffer)->append('AMQP'));
        $this->socket($connection)->end();

        $this->waitForClose($connection, 2);
        delay(0.5);

        self::assertCount(1, $closeEvents);
        self::assertInstanceOf(ConnectionException::class, $closeEvents[0]);
        self::assertSame('Socket was closed unexpectedly', $closeEvents[0]->getMessage());
        self::assertSame([], $this->loopErrors);
    }

    private function openConnection(): Connection
    {
        $connection = new Connection('tcp://' . $this->server->getAddress()->toString());
        $connection->open(1000, 1, false);

        return $connection;
    }

    private function socket(Connection $connection): Socket
    {
        $property = new \ReflectionProperty(Connection::class, 'socket');
        $property->setAccessible(true);

        return $property->getValue($connection);
    }

    /**
     * @return \ArrayObject<int, \Throwable|null>
     */
    private function recordCloseEvents(Connection $connection): \ArrayObject
    {
        $events = new \ArrayObject();

        $connection->on(Connection::EVENT_CLOSE, function (?\Throwable $exception = null) use ($events) {
            $events[] = $exception;
        });

        return $events;
    }

    private function waitForClose(Connection $connection, float $timeout): void
    {
        $closed = new DeferredFuture();
        $connection->once(Connection::EVENT_CLOSE, fn () => $closed->complete());

        $closed->getFuture()->await(new TimeoutCancellation($timeout));
    }
}
