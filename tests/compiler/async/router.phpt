--TEST--
std::router shares Std HTTP objects across middleware and routes
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\Http\Request;
use Std\Http\Response;

function request(int $port, string $path, string $body = ''): string
{
    $socket = std::socket(AF_INET, SOCK_STREAM);
    $socket->connect('127.0.0.1', $port, 2.0);
    $method = $body === '' ? 'GET' : 'POST';
    $length = strlen($body);
    $socket->send("$method $path HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nContent-Length: $length\r\n\r\n$body", 2.0);
    $raw = '';
    while (true) {
        $chunk = $socket->recv(4096, 2.0);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    $socket->close();
    return substr($raw, 9, 3) . ' ' . explode("\r\n\r\n", $raw, 2)[1];
}

function main(): void
{
    $app = std::router(['chunk_size' => 1]);
    var_dump($app->port());
    $app->group('/api', function ($api) {
        $api->use(function (Request $req, Response $resp, $next) {
            $resp->status(201);
            $next();
        });
        $api->get('/user/{id:\d+}', function (Request $req, Response $resp) {
            usleep(1000);
            var_dump($req->raw() instanceof Swoole\Http\Request, $resp->raw() instanceof Swoole\Http\Response);
            var_dump(isset($req->raw()->server['route_params']), $resp->isWritable());
            $resp->end($req->param('id') . '/' . $req->query('id') . '/' . $req->header('HOST'));
        });
    });
    $app->get('/health', function ($req, $resp) {
        $resp->end($req->method() . ' ' . $req->path());
    });
    $app->post('/json', function (Request $req, Response $resp) {
        try {
            $resp->status(201)->json(['value' => $req->json()]);
        } catch (JsonException $e) {
            $resp->status(400)->end('invalid json');
        }
    });
    $running = async $app->listen('127.0.0.1:0', ['reuse_port' => false]);
    try {
        var_dump($app->port() > 0);
        $admin = std::router();
        $admin->get('/health', function ($req, $resp) {
            $resp->end('admin');
        });
        $adminRunning = async $admin->listen('127.0.0.1:0');
        try {
            var_dump($admin->port() !== $app->port());
            echo request($admin->port(), '/health'), "\n";
            echo request($app->port(), '/health'), "\n";
        } finally {
            $admin->shutdown();
        }
        await $adminRunning;
        echo request($app->port(), '/api/user/42?id=query'), "\n";
        echo request($app->port(), '/api/user/abc'), "\n";
        echo request($app->port(), '/health/extra'), "\n";
        echo request($app->port(), '/json', '{"id":2}'), "\n";
        echo request($app->port(), '/json', '{'), "\n";
    } finally {
        $app->shutdown();
    }
    await $running;
    var_dump($running);
}
?>
--EXPECT--
int(0)
bool(true)
bool(true)
200 admin
200 GET /health
bool(true)
bool(true)
bool(false)
bool(true)
201 42/query/localhost
404 Not Found
404 Not Found
201 {"value":{"id":2}}
400 invalid json
bool(true)
