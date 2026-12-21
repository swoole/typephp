<?php

namespace TypePhp\Async;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel as SwooleChannel;
use Std\TimeoutException;

// A shallow clone would share driver handles and wakeup channels but copy
// their bookkeeping. Ordinary assignment already shares the entire object.
trait AsyncHandle
{
    private function handleName(): string
    {
        return \substr(\get_class($this), \strlen('Std\\'));
    }

    public function __clone(): void
    {
        throw new \Error('Cannot clone a ' . $this->handleName());
    }

    public function __serialize(): array
    {
        throw new \LogicException('Cannot serialize a ' . $this->handleName());
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Cannot unserialize a ' . $this->handleName());
    }
}

trait WaitTimeout
{
    private function checkTimeout(float $timeout): void
    {
        if (!\is_finite($timeout) || ($timeout < 0 && $timeout !== -1.0)) {
            throw new \ValueError('Expected a timeout in seconds or -1');
        }
    }
}

// Each suspended coroutine owns its wakeup channel. Publish the result before
// waking anyone: a push can immediately transfer control to a waiting task.
trait Completion
{
    use WaitTimeout;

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

    private function waitForCompletion(float $timeout): void
    {
        if ($timeout !== -1.0) {
            $this->checkTimeout($timeout);
        }
        if ($this->completed) {
            return;
        }
        // The driver treats zero as an unbounded wait.
        if ($timeout === 0.0) {
            throw new TimeoutException('Async wait timed out');
        }
        $waiter = new SwooleChannel(1);
        $id = Coroutine::getCid();
        $this->waiters[$id] = $waiter;
        try {
            if (!$waiter->pop($timeout)) {
                if ($waiter->errCode === \SWOOLE_CHANNEL_TIMEOUT) {
                    throw new TimeoutException('Async wait timed out');
                }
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
use TypePhp\Async\AsyncHandle;
use TypePhp\Async\Completion;
use TypePhp\Async\Driver;

final class TimeoutException extends \RuntimeException
{
}

final class Promise
{
    use AsyncHandle;
    use Completion;

    private mixed $value = null;
    private int $taskId = -1;
    private bool $cancelRequested = false;

    private function __construct()
    {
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
                $message = $error->getMessage();
                \error_log('Uncaught exception in async task: ' . ($message === '' ? \get_class($error) : $message));
                exit(255);
            }
        });
        return $promise;
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function cancel(): bool
    {
        if ($this->completed || $this->cancelRequested) {
            return false;
        }
        // Interrupting I/O may resume the task and its waiters inline.
        // Publish the request first, even if the task catches the signal.
        $this->cancelRequested = true;
        if (!Coroutine::cancel($this->taskId, true)) {
            $this->cancelRequested = false;
            return false;
        }
        return true;
    }

    public function wait(float $timeout = -1.0): mixed
    {
        if (!$this->completed && $this->taskId === Coroutine::getCid()) {
            throw new \LogicException('An async task cannot await itself');
        }
        $this->waitForCompletion($timeout);
        return $this->value;
    }

    public static function result(mixed $promise): mixed
    {
        if (!$promise instanceof self) {
            throw new \TypeError('await expects a Std\\Promise');
        }
        return $promise->wait();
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
        // The engine injects its final exception directly at the suspended
        // call, including hooked PHP functions. An alias lets task code catch
        // it there without wrapping every possible suspension point.
        if (!\class_alias(Coroutine\CanceledException::class, 'Std\\CanceledException')) {
            throw new \RuntimeException('Cannot register Std\\CanceledException');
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
