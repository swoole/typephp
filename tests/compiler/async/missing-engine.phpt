--TEST--
Async requires Swoole at module startup even when main never starts a task
--SKIPIF--
<?php if (extension_loaded('swoole')) die('skip requires PHP without Swoole'); ?>
--FILE--
<?php
function unusedTask(): void
{
    async strlen('test');
}

function main(): void
{
    echo "main reached\n";
}
?>
--EXPECTF--
Warning: Cannot load module "%s" because required module "swoole" is not loaded in Unknown on line 0
