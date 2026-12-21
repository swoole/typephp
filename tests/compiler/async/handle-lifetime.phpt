--TEST--
Async handles reject cloning, serialization and forged objects even before first use
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
function checkHandle(object $handle): void
{
    $class = get_class($handle);
    echo $class, "\n";
    try {
        $copy = clone $handle;
    } catch (Error $e) {
        echo "clone rejected\n";
    }
    try {
        serialize($handle);
    } catch (LogicException $e) {
        echo "serialize rejected\n";
    }
    try {
        unserialize('O:' . strlen($class) . ':"' . $class . '":0:{}');
    } catch (LogicException $e) {
        echo "unserialize rejected\n";
    }
}

function main(): void
{
    $latch = std::latch(1);
    $task = async { return $latch->wait(); };
    checkHandle($latch);
    checkHandle(std::chan(1));
    $socket = std::socket(AF_INET, SOCK_STREAM);
    checkHandle($socket);
    $socket->close();
    checkHandle(std::router());
    var_dump($task->isCompleted());
    $latch->done('ok', 1);
    await $task;
    var_dump($task['ok']);
}
?>
--EXPECT--
Std\Latch
clone rejected
serialize rejected
unserialize rejected
Std\Channel
clone rejected
serialize rejected
unserialize rejected
Std\Socket
clone rejected
serialize rejected
unserialize rejected
Std\Router
clone rejected
serialize rejected
unserialize rejected
bool(false)
int(1)
