--TEST--
A thread entry in an unused function still requires Swoole before main
--SKIPIF--
<?php if (extension_loaded('swoole')) die('skip requires PHP without Swoole'); ?>
--FILE--
<?php
function unusedWorker(): void
{
    std::thread(function () {})->join();
}

function main(): void
{
    echo "unexpected main\n";
}
?>
--EXPECTF--
Warning: Cannot load module "%s" because required module "swoole" is not loaded in Unknown on line 0
