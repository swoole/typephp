--TEST--
Async main runs inside a coroutine, receives CLI arguments and drains detached tasks
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--ARGS--
typephp
--FILE--
<?php
function background(): void
{
    usleep(5000);
    echo "background finished\n";
}

function main(int $argc, array $argv): void
{
    var_dump($argc, $argv[1], Swoole\Coroutine::getCid() > 0);
    async background();
    echo "main finished\n";
}
?>
--EXPECT--
int(2)
string(7) "typephp"
bool(true)
main finished
background finished
