<?php

namespace TypePhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Std\Http\Request;
use Std\Http\Response;
use TypePhp\Async\FastRoute\BadRouteException;
use TypePhp\Async\HttpHandler;
use TypePhp\Async\Router;

// Exercise the exact runtime sources even on machines without Swoole.
require_once __DIR__ . '/../../native/async/fast_route.inc';
require_once __DIR__ . '/../../native/async/http_message.inc';
require_once __DIR__ . '/../../native/async/http.inc';
require_once __DIR__ . '/../../native/async/router.inc';

final class RouterTest extends TestCase
{
    private function build(Router $app): HttpHandler
    {
        return (new \ReflectionMethod($app, 'buildHandler'))->invoke($app);
    }

    private function dispatch(HttpHandler $handler, string $method, string $path): RouterTestResponse
    {
        $request = (object) [
            'server' => ['request_method' => $method, 'path_info' => $path],
            'get' => ['id' => 'query'],
        ];
        $response = new RouterTestResponse();
        $handler($request, $response);
        return $response;
    }

    public static function invalidAddresses(): iterable
    {
        foreach (['', '9501', ':', 'x:-1', ':65536', ':12foo', '::1:80', '[bad]:80', 'a/b:80'] as $address) {
            yield [$address];
        }
    }

    #[DataProvider('invalidAddresses')]
    public function testInvalidListenAddress(string $address): void
    {
        $this->expectException(\ValueError::class);
        Router::create($address);
    }

    public function testAddressAndPathParameters(): void
    {
        $app = Router::create(':9501');
        self::assertSame(9501, $app->port());
        self::assertSame('0.0.0.0', (new \ReflectionProperty($app, 'host'))->getValue($app));
        self::assertSame(0, Router::create('[::1]:0')->port());
        $app->get('/users/{id:\d+}[/{page}]', function ($req, $resp) {
            $resp->end($req->param('id') . ':' . $req->param('page', '-') . ':' . $req->query('id'));
        });
        $app->post('/users/{id:\d+}', fn($req, $resp) => $resp->end('post'));
        $handler = $this->build($app);
        self::assertSame('42:p:query', $this->dispatch($handler, 'GET', '/users/42/p')->body);
        self::assertSame('1:-:query', $this->dispatch($handler, 'GET', '/users/1')->body);
        self::assertSame('post', $this->dispatch($handler, 'POST', '/users/1')->body);
        self::assertSame(404, $this->dispatch($handler, 'GET', '/users/x')->status);
        $wrong = $this->dispatch($handler, 'PUT', '/users/1');
        self::assertSame(405, $wrong->status);
        self::assertSame('GET, POST, HEAD', $wrong->headers['Allow']);
    }

    public function testVerbFallbacksAndExactMatches(): void
    {
        $app = Router::create(':0');
        foreach (['get', 'post', 'put', 'patch', 'delete', 'options', 'head'] as $verb) {
            $app->$verb('/p', fn($req, $resp) => $resp->end($verb));
        }
        $app->all('/p', fn($req, $resp) => $resp->end('all'));
        $app->match(['get', 'POST'], '/q', fn($req, $resp) => $resp->end('match'));
        $handler = $this->build($app);
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'] as $verb) {
            self::assertSame(strtolower($verb), $this->dispatch($handler, $verb, '/p')->body);
        }
        self::assertSame('all', $this->dispatch($handler, 'TRACE', '/p')->body);
        self::assertSame('match', $this->dispatch($handler, 'HEAD', '/q')->body);
        self::assertSame(404, $this->dispatch($handler, 'GET', '/p/sub')->status);
        self::assertSame(404, $this->dispatch($handler, 'GET', '/P')->status);
    }

    public function testNestedGroupsAndOrderedMiddlewareAreRequestLocal(): void
    {
        $app = Router::create(':0');
        $app->use(function ($req, $resp, $next) {
            $resp->raw()->body .= 'a';
            $next();
            $resp->raw()->body .= 'z';
        });
        $app->group('/v1/', function ($group) {
            $group->use(function ($req, $resp, $next) {
                $resp->raw()->body .= 'b';
                $next();
            });
            $group->group('/items', function ($items) {
                $items->get('/{id}', fn($req, $resp) => $resp->end($req->param('id')));
            });
            $group->use(fn($req, $resp, $next) => $resp->end('stop'));
            $group->get('/stop', fn($req, $resp) => $resp->end('unexpected'));
        });
        $app->get('/', fn($req, $resp) => $resp->end('root'));
        $handler = $this->build($app);
        self::assertSame('ab1z', $this->dispatch($handler, 'GET', '/v1/items/1')->body);
        self::assertSame('ab2z', $this->dispatch($handler, 'GET', '/v1/items/2')->body);
        self::assertSame('abstopz', $this->dispatch($handler, 'GET', '/v1/stop')->body);
        self::assertSame('arootz', $this->dispatch($handler, 'GET', '/')->body);
    }

    public function testEachRequestSharesOnePairWithMiddleware(): void
    {
        $app = Router::create(':0');
        $seen = [];
        $capture = function (Request $req, Response $resp) use (&$seen) {
            $seen[] = [$req, $resp];
        };
        $app->use(function (Request $req, Response $resp, $next) use ($capture) {
            $capture($req, $resp);
            $next();
        });
        $app->get('/{id}', $capture);
        $handler = $this->build($app);
        $response = $this->dispatch($handler, 'GET', '/a');
        $this->dispatch($handler, 'GET', '/b');
        self::assertSame($seen[0], $seen[1]);
        self::assertSame($seen[2], $seen[3]);
        self::assertNotSame($seen[0][0], $seen[2][0]);
        self::assertNotSame($seen[0][1], $seen[2][1]);
        self::assertSame($response, $seen[0][1]->raw());
        self::assertArrayNotHasKey('route_params', $seen[0][0]->raw()->server);
        self::assertSame('a', $seen[0][0]->param('id'));
        self::assertSame('b', $seen[2][0]->param('id'));
    }

    public function testRequestAccessorsAndDefaults(): void
    {
        $raw = (object) [
            'server' => ['path_info' => '/a', 'request_method' => 'POST'],
            'get' => ['data' => [1], 'zero' => '0'],
            'post' => ['tags' => ['one', 'two']],
            'header' => ['x-id' => '42'],
            'cookie' => ['name' => ''],
            'files' => ['photo' => ['name' => 'a.png']],
        ];
        $req = new Request($raw, []);
        self::assertSame($raw, $req->raw());
        self::assertSame('POST', $req->method());
        self::assertSame('/a', $req->path());
        self::assertSame([1], $req->query('data'));
        self::assertSame('0', $req->query('zero', 1));
        self::assertSame(1, $req->query('missing', 1));
        self::assertSame(['one', 'two'], $req->post('tags'));
        self::assertSame('42', $req->header('X-ID'));
        self::assertSame('', $req->cookie('name', 'default'));
        self::assertSame(['name' => 'a.png'], $req->file('photo'));
        $empty = new Request(new \stdClass(), []);
        self::assertNull($empty->file('photo'));
        self::assertNull($empty->param('id'));
        self::assertNull($empty->post('tags'));
        self::assertNull($empty->header('X-ID'));
        self::assertNull($empty->cookie('name'));
    }

    public function testJsonIsLazyAndCachesEvenNull(): void
    {
        $raw = new class {
            public int $reads = 0;

            public function rawContent(): string
            {
                $this->reads++;
                return 'null';
            }
        };
        $req = new Request($raw, []);
        self::assertSame(0, $raw->reads);
        self::assertNull($req->json());
        self::assertNull($req->json());
        self::assertSame(1, $raw->reads);
    }

    public function testInvalidJsonIsDistinctFromNull(): void
    {
        $req = new Request(new class {
            public function rawContent(): string
            {
                return '{';
            }
        }, []);
        $this->expectException(\JsonException::class);
        $req->json();
    }

    public function testJsonResponseDoesNotSendHeadersOnEncodingFailure(): void
    {
        $raw = new RouterTestResponse();
        $response = new Response($raw);
        try {
            $response->json(NAN);
            self::fail('Expected JSON encoding to fail');
        } catch (\JsonException) {
            self::assertSame([], $raw->headers);
            self::assertSame('', $raw->body);
        }
        self::assertTrue($response->status(201)->header('X-ID', '42')->json(['ok' => true]));
        self::assertSame(201, $raw->status);
        self::assertSame(['X-ID' => '42', 'Content-Type' => 'application/json'], $raw->headers);
        self::assertSame('{"ok":true}', $raw->body);
    }

    public function testDuplicateRouteFailsBeforeListening(): void
    {
        $app = Router::create(':0');
        $app->get('/item/{id}', static function () {});
        $app->get('/item/{other}', static function () {});
        $this->expectException(BadRouteException::class);
        $app->start();
    }

    public function testInvalidRegexFailsBeforeListening(): void
    {
        $app = Router::create(':0');
        $app->get('/item/{id:[}', static function () {});
        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('Invalid route pattern');
        $app->start();
    }
}

final class RouterTestResponse
{
    public int $status = 200;
    public array $headers = [];
    public string $body = '';

    public function status(int $code): bool
    {
        $this->status = $code;
        return true;
    }

    public function header(string $name, string $value): bool
    {
        $this->headers[$name] = $value;
        return true;
    }

    public function end(string $body): bool
    {
        $this->body .= $body;
        return true;
    }
}
