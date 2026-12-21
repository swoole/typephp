<?php

namespace Std;

use Swoole\Coroutine\Socket as SwooleSocket;
use TypePhp\Async\AsyncHandle;

final class Socket
{
    use AsyncHandle;

    private object $handle;

    private function __construct(object $handle)
    {
        $this->handle = $handle;
    }

    public static function create(int $domain, int $type, int $protocol = 0): self
    {
        return new self(new SwooleSocket($domain, $type, $protocol));
    }

    public function bind(string $address, int $port = 0): bool
    {
        return $this->handle->bind($address, $port);
    }

    public function listen(int $backlog = 512): bool
    {
        return $this->handle->listen($backlog);
    }

    public function accept(float $timeout = 0.0): self|false
    {
        $client = $this->handle->accept($timeout);
        if ($client === false) {
            return false;
        }
        return new self($client);
    }

    public function connect(string $host, int $port = 0, float $timeout = 0.0): bool
    {
        return $this->handle->connect($host, $port, $timeout);
    }

    public function recv(int $length = 65536, float $timeout = 0.0): string|false
    {
        return $this->handle->recv($length, $timeout);
    }

    public function send(string $data, float $timeout = 0.0): int|false
    {
        return $this->handle->send($data, $timeout);
    }

    public function getsockname(): array|false
    {
        return $this->handle->getsockname();
    }

    public function close(): bool
    {
        return $this->handle->close();
    }
}
