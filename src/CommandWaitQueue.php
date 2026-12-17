<?php
declare(strict_types=1);

namespace PHPinnacle\Ridge;

use Amp\DeferredFuture;

final class CommandWaitQueue
{
    /** @var DeferredFuture[] */
    private array $waitingCommands = [];

    public function add(DeferredFuture $deferred): void {
        $this->waitingCommands[spl_object_hash($deferred)] = $deferred;
        // finally() also runs when the deferred fails, ignore() keeps the loop from reporting
        // the derived future as unhandled
        $deferred->getFuture()->finally(function() use ($deferred) {
            unset($this->waitingCommands[spl_object_hash($deferred)]);
        })->ignore();
    }

    public function cancel(\Throwable $throwable): void {
        foreach ($this->waitingCommands as $id => $deferred) {
            $deferred->error($throwable);
            unset($this->waitingCommands[$id]);
        }
    }
}
