<?php

namespace TypePhp\Async;

use Swoole\Coroutine\Channel as SwooleChannel;

final class TimeoutException extends \RuntimeException
{
}

final class Channel
{
    private object $handle;
    private bool $closed = false;

    private function __construct(int $capacity)
    {
        if ($capacity < 1) {
            throw new \ValueError('Channel capacity must be positive');
        }
        $this->handle = new SwooleChannel($capacity);
    }

    public static function create(int $capacity): self
    {
        return new self($capacity);
    }

    private function checkTimeout(float $timeout): void
    {
        if (!\is_finite($timeout) || ($timeout < 0 && $timeout !== -1.0)) {
            throw new \ValueError('Expected a timeout in seconds or -1');
        }
    }

    private function fail(): void
    {
        if ($this->handle->errCode === \SWOOLE_CHANNEL_TIMEOUT) {
            throw new TimeoutException('Channel operation timed out');
        }
        throw new \RuntimeException($this->closed ? 'Channel is closed' : 'Channel operation interrupted');
    }

    public function push(mixed $data, float $timeout = -1.0): bool
    {
        $this->checkTimeout($timeout);
        if ($this->closed) {
            throw new \RuntimeException('Channel is closed');
        }
        if ($timeout === 0.0 && $this->handle->isFull()) {
            throw new TimeoutException('Channel operation timed out');
        }
        // Swoole uses false for errors and may retain a previous errCode.
        // Wrap each payload to distinguish a successful false or null.
        if (!$this->handle->push([$data], $timeout)) {
            $this->fail();
        }
        return true;
    }

    public function pull(float $timeout = -1.0): mixed
    {
        $this->checkTimeout($timeout);
        if ($timeout === 0.0 && !$this->closed && $this->handle->isEmpty()) {
            throw new TimeoutException('Channel operation timed out');
        }
        $message = $this->handle->pop($timeout);
        if ($message === false) {
            $this->fail();
        }
        return $message[0];
    }

    public function close(): bool
    {
        if ($this->closed) {
            return false;
        }
        $this->closed = true;
        return $this->handle->close();
    }
}
