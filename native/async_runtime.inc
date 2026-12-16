<?php

namespace TypePhp\Async;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel as SwooleChannel;
use Swoole\Event;
use Swoole\Runtime;

// Each suspended coroutine owns its wakeup channel. Publish the result before
// waking anyone: a push can immediately transfer control to a waiting task.
trait Completion
{
    private bool $completed = false;
    private array $waiters = [];

    private function finish(): void
    {
        $this->completed = true;
        $waiting = $this->waiters;
        $this->waiters = [];
        foreach ($waiting as $waiter) {
            $waiter->push(true);
        }
    }

    private function waitForCompletion(): void
    {
        if ($this->completed) {
            return;
        }
        $waiter = new SwooleChannel(1);
        $this->waiters[] = $waiter;
        if (!$waiter->pop()) {
            throw new \RuntimeException('Async wait interrupted');
        }
    }
}

final class Promise
{
    use Completion;

    private mixed $value = null;
    private int $taskId = -1;

    private function __construct()
    {
    }

    public static function start(callable $call, array $operands): mixed
    {
        $promise = new self();
        $promise->taskId = Driver::launch(static function () use ($promise, $call, $operands) {
            try {
                $value = $call(...$operands);
                $promise->value = $value;
                $promise->finish();
            } catch (\Throwable $error) {
                \error_log('Uncaught exception in async task: ' . $error->getMessage());
                exit(255);
            }
        });
        return $promise;
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public static function result(mixed $promise): mixed
    {
        if (!$promise instanceof self) {
            throw new \TypeError('await expects a TypePHP Promise');
        }
        $promise->waitForCompletion();
        return $promise->value;
    }
}

final class Driver
{
    // The executable owns one event loop. main() and every child task run
    // inside it, so even the first blocking operation can suspend normally.
    public static function runMain(callable $main, array $args): void
    {
        $version = phpversion('swoole');
        if ($version === false || version_compare($version, '6.3.0', '<')) {
            throw new \RuntimeException('TypePHP async requires Swoole 6.3.0 or later');
        }
        if (!Runtime::enableCoroutine()) {
            throw new \RuntimeException('Cannot enable Swoole coroutine hooks');
        }
        self::launch($main, $args);
        Event::wait();
    }

    public static function launch(callable $task, array $args = []): int
    {
        $id = Coroutine::create($task, ...$args);
        if ($id === false) {
            throw new \RuntimeException('Cannot start async task');
        }
        return (int) $id;
    }
}
