<?php

namespace TypePhp\Async;

use TypePhp\Async\FastRoute\BadRouteException;
use TypePhp\Async\FastRoute\Dispatcher;
use TypePhp\Async\FastRoute\Dispatcher\GroupCountBased;

// The dispatch table is shared. Only the request owns its path parameters.
final class HttpHandler
{
    private GroupCountBased $dispatcher;

    public function __construct(array $data)
    {
        // FastRoute normally lets PCRE compile these on the first request.
        foreach ($data[1] as $chunks) {
            foreach ($chunks as $chunk) {
                if (@preg_match($chunk['regex'], '') === false) {
                    throw new BadRouteException('Invalid route pattern: ' . $chunk['regex']);
                }
            }
        }
        $this->dispatcher = new GroupCountBased($data);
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
            $request->server['route_params'] = $result[2];
            $handler = $result[1];
            $handler($request, $response);
        } catch (\Throwable $error) {
            error_log('HTTP request failed: ' . $error->getMessage());
            if ($response->isWritable()) {
                $response->status(500);
                $response->end('Internal Server Error');
            }
        }
    }
}

// Each invocation owns its continuation, including across coroutine suspension.
final class HttpNext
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
