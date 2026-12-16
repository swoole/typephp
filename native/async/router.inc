<?php

namespace TypePhp\Async;

use Std\Http\Request;
use Std\Http\Response;
use Swoole\Coroutine\Http\Server;
use TypePhp\Async\FastRoute\DataGenerator\GroupCountBased;
use TypePhp\Async\FastRoute\RouteParser\Std as RouteParser;

final class Router
{
    private string $host;
    private int $port;
    private array $options;
    private ?object $server = null;
    private bool $started = false;
    private array $routes = [];
    private string $prefix = '';
    private array $middleware = [];

    private function __construct(string $address, array $options)
    {
        if (!preg_match('/\A(\[[^\]]+\]|[^:\s\[\]\/\x00]*):([0-9]{1,5})\z/', $address, $parts)
            || (int) $parts[2] > 65535) {
            throw new \ValueError('Expected a router address such as :9501 or 127.0.0.1:9501');
        }
        $host = (string) $parts[1];
        if (str_starts_with($host, '[')) {
            $host = substr($host, 1, -1);
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new \ValueError('Invalid router IPv6 address');
            }
        }
        $this->host = $host === '' ? '0.0.0.0' : $host;
        $this->port = (int) $parts[2];
        $this->options = $options;
    }

    public static function create(string $address, array $options = []): self
    {
        return new self($address, $options);
    }

    public function port(): int
    {
        return $this->port;
    }

    private function checkRegistration(): void
    {
        if ($this->started) {
            throw new \LogicException('Router has already started');
        }
    }

    public function use(callable $middleware): self
    {
        $this->checkRegistration();
        $this->middleware[] = $middleware;
        return $this;
    }

    public function group(string $prefix, callable $register): self
    {
        $this->checkRegistration();
        if (!str_starts_with($prefix, '/')) {
            throw new \ValueError('A route group must start with /');
        }
        $previous = $this->prefix;
        $middleware = $this->middleware;
        $this->prefix = $previous . rtrim($prefix, '/');
        try {
            $register($this);
        } finally {
            $this->prefix = $previous;
            $this->middleware = $middleware;
        }
        return $this;
    }

    private static function wrap(callable $middleware, callable $next): \Closure
    {
        return static function (Request $request, Response $response) use ($middleware, $next): void {
            $middleware($request, $response, new HttpNext($next, $request, $response));
        };
    }

    public function match(array $methods, string $path, callable $handler): self
    {
        $this->checkRegistration();
        if (!str_starts_with($path, '/')) {
            throw new \ValueError('A route path must start with /');
        }
        if (!$methods) {
            throw new \ValueError('Expected at least one HTTP method');
        }
        $verbs = [];
        foreach ($methods as $method) {
            if (!is_string($method) || !preg_match('/\A(?:[A-Za-z][A-Za-z0-9-]*|\*)\z/', $method)) {
                throw new \ValueError('Invalid HTTP method');
            }
            $verbs[] = strtoupper($method);
        }
        // Compose once, preserving the middleware in scope when the route was added.
        foreach (array_reverse($this->middleware) as $middleware) {
            $handler = self::wrap($middleware, $handler);
        }
        $this->routes[] = [$verbs, $this->prefix . $path, $handler];
        return $this;
    }

    public function get(string $path, callable $handler): self
    {
        return $this->match(['GET'], $path, $handler);
    }

    public function post(string $path, callable $handler): self
    {
        return $this->match(['POST'], $path, $handler);
    }

    public function put(string $path, callable $handler): self
    {
        return $this->match(['PUT'], $path, $handler);
    }

    public function delete(string $path, callable $handler): self
    {
        return $this->match(['DELETE'], $path, $handler);
    }

    public function patch(string $path, callable $handler): self
    {
        return $this->match(['PATCH'], $path, $handler);
    }

    public function head(string $path, callable $handler): self
    {
        return $this->match(['HEAD'], $path, $handler);
    }

    public function options(string $path, callable $handler): self
    {
        return $this->match(['OPTIONS'], $path, $handler);
    }

    public function all(string $path, callable $handler): self
    {
        return $this->match(['*'], $path, $handler);
    }

    private function buildHandler(): HttpHandler
    {
        $parser = new RouteParser();
        $generator = new GroupCountBased();
        foreach ($this->routes as $route) {
            $patterns = $parser->parse($route[1]);
            foreach ($route[0] as $method) {
                foreach ($patterns as $pattern) {
                    $generator->addRoute($method, $pattern, $route[2]);
                }
            }
        }
        return new HttpHandler($generator->getData());
    }

    public function start(): bool
    {
        $this->checkRegistration();
        // Validate all routes before binding. Server construction already listens.
        $handler = $this->buildHandler();
        $server = new Server($this->host, $this->port,
            (bool) ($this->options['ssl'] ?? false), (bool) ($this->options['reuse_port'] ?? false));
        // Some Swoole versions return false for set([]). Keep their defaults.
        if ($this->options !== [] && !$server->set($this->options)) {
            throw new \RuntimeException('Cannot configure HTTP server');
        }
        if (!$server->handle('/', $handler)) {
            throw new \RuntimeException('Cannot register HTTP handler');
        }
        $this->port = (int) $server->port;
        $this->server = $server;
        $this->started = true;
        $this->routes = [];
        $this->middleware = [];
        try {
            return $server->start();
        } finally {
            $this->server = null;
        }
    }

    public function shutdown(): void
    {
        if ($this->server !== null) {
            $this->server->shutdown();
        }
    }
}
