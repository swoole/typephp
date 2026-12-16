--TEST--
std::socket accepts a wrapped TCP client and exchanges data with the main coroutine
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
function serve(object $server): bool
{
    $client = $server->accept(2.0);
    if ($client === false) {
        return false;
    }
    $data = $client->recv(1, 2.0);
    $sent = $client->send("B", 2.0);
    $client->close();
    return $data === "A" && $sent === 1;
}

function main(): void
{
    $server = std::socket(AF_INET, SOCK_STREAM);
    var_dump($server->bind('127.0.0.1', 0), $server->listen());
    $address = $server->getsockname();
    $ok = async serve($server);
    $client = std::socket(AF_INET, SOCK_STREAM, 0);
    var_dump($client->connect('127.0.0.1', $address['port'], 2.0));
    var_dump($client->send("A", 2.0), $client->recv(1, 2.0));
    await $ok;
    var_dump($ok);
    $client->close();
    $server->close();
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
int(1)
string(1) "B"
bool(true)
