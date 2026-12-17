<?php


namespace PHPinnacle\Ridge\Tests;

use PHPinnacle\Ridge\Channel;
use PHPinnacle\Ridge\Client;
use PHPinnacle\Ridge\Connection;
use PHPinnacle\Ridge\Message;
use function Amp\delay;

class ClientTest extends RidgeTest
{
    public function testOpenMultipleChannel(): void
    {
        $channel1 = $this->client->channel();
        $channel2 = $this->client->channel();

        self::assertNotEquals($channel1->id(), $channel2->id());

        $channel3 = $this->client->channel();

        self::assertNotEquals($channel1->id(), $channel3->id());
        self::assertNotEquals($channel2->id(), $channel3->id());

        $this->client->disconnect();
    }

    public function testDisconnectWithBufferedMessages(): void
    {

        $channel = $this->client->channel();
        $count = 0;

        $channel->qos(0, 1000);
        $channel->queueDeclare('disconnect_test', false, true, false, true);
        $channel->consume(function (Message $message, Channel $channel) use (&$count) {
            $channel->ack($message);

            self::assertEquals(1, ++$count);

            $this->client->disconnect();
        }, 'disconnect_test');

        $channel->publish('.', '', 'disconnect_test');
        $channel->publish('.', '', 'disconnect_test');
        $channel->publish('.', '', 'disconnect_test');
    }

    public function testLostConnectionIsReportedOnce(): void
    {
        $closeEvents = 0;
        $this->client->on(Client::EVENT_CLOSE, function () use (&$closeEvents) {
            $closeEvents++;
        });

        $property = new \ReflectionProperty(Client::class, 'connection');
        $property->setAccessible(true);
        /** @var Connection $connection */
        $connection = $property->getValue($this->client);
        $socketProperty = new \ReflectionProperty(Connection::class, 'socket');
        $socketProperty->setAccessible(true);

        // What amphp does after a failed write: only the write side is shut down
        $socketProperty->getValue($connection)->end();

        self::assertFalse($this->client->isConnected());

        // Longer than the connection monitor interval
        delay(6);

        self::assertSame(1, $closeEvents);
    }
}
