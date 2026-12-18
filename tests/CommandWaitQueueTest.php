<?php

namespace PHPinnacle\Ridge\Tests;

use Amp\DeferredFuture;
use PHPinnacle\Ridge\CommandWaitQueue;
use PHPinnacle\Ridge\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use function Amp\delay;

class CommandWaitQueueTest extends TestCase
{
    /**
     * @var list<\Throwable>
     */
    private array $loopErrors = [];

    private ?\Closure $previousErrorHandler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousErrorHandler = EventLoop::getErrorHandler();
        EventLoop::setErrorHandler(function (\Throwable $error) {
            $this->loopErrors[] = $error;
        });
    }

    protected function tearDown(): void
    {
        EventLoop::setErrorHandler($this->previousErrorHandler);

        parent::tearDown();
    }

    public function testCancelDoesNotLeaveUnhandledFutures(): void
    {
        $queue = new CommandWaitQueue();
        $deferred = new DeferredFuture();
        $queue->add($deferred);

        // The waiting command handles its own future
        $deferred->getFuture()->ignore();

        $queue->cancel(ConnectionException::lostConnection());

        unset($deferred);
        gc_collect_cycles();
        delay(0.01);

        self::assertSame([], $this->loopErrors);
    }

    public function testFailedCommandLeavesTheQueue(): void
    {
        $queue = new CommandWaitQueue();
        $deferred = new DeferredFuture();
        $queue->add($deferred);

        $deferred->getFuture()->ignore();
        $deferred->error(new \RuntimeException('failed'));
        delay(0.01);

        // Would error the already failed deferred a second time if it was still queued
        $queue->cancel(ConnectionException::lostConnection());

        self::assertSame([], $this->loopErrors);
    }
}
