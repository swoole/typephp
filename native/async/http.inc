<?php

namespace TypePhp\Async;

use Std\Http\Request;
use Std\Http\Response;
use Swoole\Coroutine\Http\Server;
use TypePhp\Async\FastRoute\Dispatcher;

// Server construction binds the socket. Keep the driver and its settings
// out of route registration and publish the bound port before entering run().
final class HttpListener
{
    private ?object $server = null;
    private int $port;

    private static function parseAddress(int|string $address): array
    {
        if (is_int($address)) {
            if ($address < 0 || $address > 65535) {
                throw new \ValueError('Listening port must be between 0 and 65535');
            }
            return ['0.0.0.0', $address];
        }
        if (!preg_match('/\A(\[[^\]]+\]|[^:\s\[\]\/\x00]*):([0-9]{1,5})\z/', $address, $parts)
            || (int) $parts[2] > 65535) {
            throw new \ValueError('Expected a listening address such as :9501 or 127.0.0.1:9501');
        }
        $host = (string) $parts[1];
        if (str_starts_with($host, '[')) {
            $host = substr($host, 1, -1);
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new \ValueError('Invalid IPv6 listening address');
            }
        }
        return [$host === '' ? '0.0.0.0' : $host, (int) $parts[2]];
    }

    public function __construct(int|string $address, array $options, Dispatcher $dispatcher)
    {
        [$host, $port] = self::parseAddress($address);
        $server = new Server($host, $port,
            (bool) ($options['ssl'] ?? false), (bool) ($options['reuse_port'] ?? false));
        // Some Swoole versions return false for set([]). Keep their defaults.
        if ($options !== [] && !$server->set($options)) {
            throw new \RuntimeException('Cannot configure HTTP server');
        }
        if (!$server->handle('/', new HttpHandler($dispatcher))) {
            throw new \RuntimeException('Cannot register HTTP handler');
        }
        $this->port = (int) $server->port;
        $this->server = $server;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function run(): bool
    {
        try {
            return $this->server->start();
        } finally {
            $this->server = null;
        }
    }

    public function shutdown(): void
    {
        // Cancelling accept() can resume run() and clear the property before
        // shutdown() finishes walking the server's active connections.
        $server = $this->server;
        if ($server !== null) {
            $server->shutdown();
        }
    }
}

// The dispatch table is shared. Only the request owns its path parameters.
final class HttpHandler
{
    private Dispatcher $dispatcher;

    public function __construct(Dispatcher $dispatcher)
    {
        $this->dispatcher = $dispatcher;
    }

    public function __invoke(object $request, object $response): void
    {
        try {
            $method = $request->server['request_method'];
            // Swoole already separates the query and decodes path_info.
            $path = $request->server['path_info'];
            $result = $this->dispatcher->dispatch($method, $path);
            if ($result[0] === Dispatcher::NOT_FOUND) {
                $response->status(404);
                $response->end('Not Found');
                return;
            }
            if ($result[0] === Dispatcher::METHOD_NOT_ALLOWED) {
                $allowed = $result[1];
                if (in_array('GET', $allowed, true)) {
                    $allowed[] = 'HEAD';
                }
                $response->status(405);
                $response->header('Allow', implode(', ', array_unique($allowed)));
                $response->end('Method Not Allowed');
                return;
            }
            $handler = $result[1];
            $handler(new Request($request, $result[2]), new Response($response));
        } catch (\Throwable $error) {
            error_log('HTTP request failed: ' . $error->getMessage());
            if ($response->isWritable()) {
                $response->status(500);
                $response->end('Internal Server Error');
            }
        }
    }
}
