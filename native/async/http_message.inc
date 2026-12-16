<?php

namespace Std\Http;

final class Request
{
    private object $handle;
    private array $params;
    private bool $parsed = false;
    private mixed $decoded = null;

    public function __construct(object $handle, array $params)
    {
        $this->handle = $handle;
        $this->params = $params;
    }

    public function raw(): object
    {
        return $this->handle;
    }

    public function method(): string
    {
        return $this->handle->server['request_method'];
    }

    public function path(): string
    {
        return $this->handle->server['path_info'];
    }

    public function param(string $name, ?string $default = null): ?string
    {
        return $this->params[$name] ?? $default;
    }

    public function query(string $name, mixed $default = null): mixed
    {
        return $this->handle->get[$name] ?? $default;
    }

    public function post(string $name, mixed $default = null): mixed
    {
        return $this->handle->post[$name] ?? $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->handle->header[strtolower($name)] ?? $default;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->handle->cookie[$name] ?? $default;
    }

    public function file(string $name): ?array
    {
        return $this->handle->files[$name] ?? null;
    }

    public function body(): string
    {
        $body = $this->handle->rawContent();
        if ($body === false) {
            throw new \RuntimeException('Cannot read HTTP request body');
        }
        return $body;
    }

    public function json(): mixed
    {
        if (!$this->parsed) {
            $this->decoded = json_decode($this->body(), true, 512, JSON_THROW_ON_ERROR);
            $this->parsed = true;
        }
        return $this->decoded;
    }
}

final class Response
{
    private object $handle;

    public function __construct(object $handle)
    {
        $this->handle = $handle;
    }

    public function raw(): object
    {
        return $this->handle;
    }

    public function status(int $code): self
    {
        if (!$this->handle->status($code)) {
            throw new \RuntimeException('Cannot set HTTP status');
        }
        return $this;
    }

    public function header(string $name, string|array $value): self
    {
        if (!$this->handle->header($name, $value)) {
            throw new \RuntimeException('Cannot set HTTP header');
        }
        return $this;
    }

    public function cookie(
        string $name,
        string $value = '',
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = false,
        string $sameSite = ''
    ): self {
        if (!$this->handle->cookie($name, $value, $expires, $path, $domain, $secure, $httpOnly, $sameSite)) {
            throw new \RuntimeException('Cannot set HTTP cookie');
        }
        return $this;
    }

    public function isWritable(): bool
    {
        return $this->handle->isWritable();
    }

    public function write(string $content): bool
    {
        return $this->handle->write($content);
    }

    public function end(string $content = ''): bool
    {
        return $this->handle->end($content);
    }

    public function json(mixed $data, int $flags = 0): bool
    {
        $body = json_encode($data, $flags | JSON_THROW_ON_ERROR);
        return $this->header('Content-Type', 'application/json')->end($body);
    }

    public function redirect(string $location, int $code = 302): bool
    {
        return $this->handle->redirect($location, $code);
    }

    public function sendFile(string $filename, int $offset = 0, int $length = 0): bool
    {
        return $this->handle->sendfile($filename, $offset, $length);
    }
}
