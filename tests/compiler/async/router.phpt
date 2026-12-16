--TEST--
std::router dispatches FastRoute paths with the original Swoole request and response
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
function request(int $port, string $path): string
{
    $socket = std::socket(AF_INET, SOCK_STREAM);
    $socket->connect('127.0.0.1', $port, 2.0);
    $socket->send("GET $path HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 2.0);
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
    $app = std::router('127.0.0.1:0');
    $app->group('/api', function ($api) {
        $api->use(function ($req, $resp, $next) {
            $req->server['seen'] = 'yes';
            $next();
        });
        $api->get('/user/{id:\d+}', function ($req, $resp) {
            var_dump($req instanceof Swoole\Http\Request, $resp instanceof Swoole\Http\Response);
            $resp->end($req->server['route_params']['id'] . '/' . $req->get['id'] . '/' . $req->server['seen']);
        });
    });
    $app->get('/health', function ($req, $resp) {
        $resp->end(isset($req->server['seen']) ? 'unexpected' : 'ok');
    });
    $running = async $app->start();
    try {
        echo request($app->port(), '/api/user/42?id=query'), "\n";
        echo request($app->port(), '/api/user/abc'), "\n";
        echo request($app->port(), '/health'), "\n";
        echo request($app->port(), '/health/extra'), "\n";
    } finally {
        $app->shutdown();
    }
    await $running;
    var_dump($running);
}
?>
--EXPECT--
bool(true)
bool(true)
200 42/query/yes
404 Not Found
200 ok
404 Not Found
bool(true)
