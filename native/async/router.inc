<?php

namespace TypePhp\Async;

use TypePhp\Async\FastRoute\DataGenerator\GroupCountBased;

// Keep FastRoute's matching strategy and customize only its grouping hint.
final class RouteDataGenerator extends GroupCountBased
{
    private int $chunkSize;

    public function __construct(int $chunkSize)
    {
        $this->chunkSize = $chunkSize;
    }

    protected function getApproxChunkSize()
    {
        return $this->chunkSize;
    }
}

namespace Std;

use TypePhp\Async\AsyncHandle;
use TypePhp\Async\FastRoute\Dispatcher\GroupCountBased as RouteDispatcher;
use TypePhp\Async\FastRoute\RouteParser\Std as RouteParser;
use TypePhp\Async\HttpListener;
use TypePhp\Async\RouteDataGenerator;
use TypePhp\Async\RouteNext;

final class Router
{
    use AsyncHandle;

    private int $chunkSize = 10;
    private ?HttpListener $listener = null;
    private array $routes = [];
    private string $prefix = '';
    private array $middleware = [];

    private function __construct(array $options)
    {
        foreach ($options as $name => $value) {
            if ($name !== 'chunk_size') {
                throw new \ValueError('Unknown router option: ' . $name);
            }
            if (!is_int($value) || $value < 1) {
                throw new \ValueError('Router chunk_size must be a positive integer');
            }
            $this->chunkSize = $value;
        }
    }

    public static function create(array $options = []): self
    {
        return new self($options);
    }

    public function port(): int
    {
        return $this->listener === null ? 0 : $this->listener->port();
    }

    private function checkRegistration(): void
    {
        if ($this->listener !== null) {
            throw new \LogicException('Router has already been bound');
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
        return static function (object $request, object $response) use ($middleware, $next): void {
            $middleware($request, $response, new RouteNext($next, $request, $response));
        };
    }

    public function match(array $methods, string $path, callable $handler): self
    {
        $this->checkRegistration();
        if (!str_starts_with($path, '/')) {
            throw new \ValueError('A route path must start with /');
        }
        if (!$methods) {
            throw new \ValueError('Expected at least one route method');
        }
        $verbs = [];
        foreach ($methods as $method) {
            if (!is_string($method) || !preg_match('/\A(?:[A-Za-z][A-Za-z0-9-]*|\*)\z/', $method)) {
                throw new \ValueError('Invalid route method');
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

    private function buildDispatcher(): RouteDispatcher
    {
        $parser = new RouteParser();
        $generator = new RouteDataGenerator($this->chunkSize);
        foreach ($this->routes as $route) {
            $patterns = $parser->parse($route[1]);
            foreach ($route[0] as $method) {
                foreach ($patterns as $pattern) {
                    $generator->addRoute($method, $pattern, $route[2]);
                }
            }
        }
        $data = $generator->getData();
        // FastRoute normally lets PCRE compile these on the first request.
        foreach ($data[1] as $chunks) {
            foreach ($chunks as $chunk) {
                if (@preg_match($chunk['regex'], '') === false) {
                    throw new BadRouteException('Invalid route pattern: ' . $chunk['regex']);
                }
            }
        }
        return new RouteDispatcher($data);
    }

    public function listen(int|string $address, array $options = []): bool
    {
        $this->checkRegistration();
        // Finish route validation before the driver binds any socket.
        $dispatcher = $this->buildDispatcher();
        $listener = new HttpListener($address, $options, $dispatcher);
        $this->listener = $listener;
        $this->routes = [];
        $this->middleware = [];
        return $listener->run();
    }

    public function shutdown(): void
    {
        if ($this->listener !== null) {
            $this->listener->shutdown();
        }
    }
}

namespace TypePhp\Async;

// Each invocation owns its continuation, including across coroutine suspension.
final class RouteNext
{
    private mixed $handler;
    private object $request;
    private object $response;

    public function __construct(callable $handler, object $request, object $response)
    {
        $this->handler = $handler;
        $this->request = $request;
        $this->response = $response;
    }

    public function __invoke(): void
    {
        if ($this->handler === null) {
            throw new \LogicException('Middleware called next() more than once');
        }
        $handler = $this->handler;
        $this->handler = null;
        $handler($this->request, $this->response);
    }
}
