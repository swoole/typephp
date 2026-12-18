<?php

namespace TypePhp\Async;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel as SwooleChannel;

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
        $id = Coroutine::getCid();
        $this->waiters[$id] = $waiter;
        try {
            if (!$waiter->pop()) {
                throw new \RuntimeException('Async wait interrupted');
            }
        } finally {
            // finish() detaches the list before resuming any waiter.
            if (!$this->completed) {
                unset($this->waiters[$id]);
            }
        }
    }
}

namespace Std;

use Swoole\Coroutine;
use TypePhp\Async\Completion;
use TypePhp\Async\Driver;

final class Promise
{
    use Completion;

    private mixed $value = null;
    private int $taskId = -1;

    private function __construct()
    {
    }

    public function __clone(): void
    {
        throw new \Error('Cannot clone a Promise');
    }

    public function __serialize(): array
    {
        throw new \LogicException('Cannot serialize a Promise');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Cannot unserialize a Promise');
    }

    // For methods the compiler supplies two literals or operand indexes.
    // For a dynamic callable the callable itself is always operand zero.
    public static function startDynamic(callable $call, array $operands, array $target, array $keys): mixed
    {
        if ($target) {
            $receiver = is_int($target[0]) ? $operands[$target[0]] : $target[0];
            $method = is_int($target[1]) ? $operands[$target[1]] : $target[1];
            // A missing method may dispatch through __call or __callStatic.
            // Preserve the original invocation and its lexical visibility.
            if (is_string($method) && (is_object($receiver) || is_string($receiver))
                && method_exists($receiver, $method)) {
                $reflection = new \ReflectionMethod($receiver, $method);
                self::checkArguments($reflection->getParameters(), $keys);
            }
        } elseif (is_callable($operands[0])) {
            $function = new \ReflectionFunction(\Closure::fromCallable($operands[0]));
            self::checkArguments($function->getParameters(), $keys);
        }
        return self::start($call, $operands);
    }

    private static function checkArguments(array $parameters, array $keys): void
    {
        foreach ($parameters as $index => $parameter) {
            if (!$parameter->isPassedByReference()) {
                continue;
            }
            // A spread (-1) can supply named arguments as well as positions.
            if ($parameter->isVariadic() || in_array(-1, $keys, true)
                || in_array($index, $keys, true) || in_array($parameter->getName(), $keys, true)) {
                throw new \TypeError('async does not support reference arguments');
            }
        }
    }

    public static function start(callable $call, array $operands): mixed
    {
        $promise = new self();
        Driver::launch(static function () use ($promise, $call, $operands) {
            try {
                $promise->taskId = Coroutine::getCid();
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
            throw new \TypeError('await expects a Std\\Promise');
        }
        if (!$promise->completed && $promise->taskId === Coroutine::getCid()) {
            throw new \LogicException('An async task cannot await itself');
        }
        $promise->waitForCompletion();
        return $promise->value;
    }
}

namespace TypePhp\Async;

use Swoole\Coroutine;
use Swoole\Event;
use Swoole\Runtime;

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
        // Swoole defaults to poll on macOS for cross-process IPC. This
        // single-process driver must select kqueue before creating the reactor.
        if (PHP_OS_FAMILY === 'Darwin' && !\swoole_async_set(['enable_kqueue' => true])) {
            throw new \RuntimeException('Cannot enable kqueue for TypePHP async');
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
