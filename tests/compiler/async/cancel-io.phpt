--TEST--
Cancel interrupts socket and channel waits and detaches only the canceled Promise waiter
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\CanceledException;

function cancelTask(mixed $task): void
{
    $accepted = $task->cancel();
    $result = $task->wait(2.0);
    var_dump($accepted, $result);
}

function main(): void
{
    $server = std::socket(AF_INET, SOCK_STREAM);
    $server->bind('127.0.0.1', 0);
    $server->listen();
    $address = $server->getsockname();
    $client = std::socket(AF_INET, SOCK_STREAM);
    $client->connect('127.0.0.1', $address['port'], 2.0);
    $peer = $server->accept(2.0);
    $read = async {
        try {
            $client->recv(1, 5.0);
            echo "unexpected recv\n";
        } catch (CanceledException $e) {
            return true;
        } finally {
            $client->close();
            echo "closed\n";
        }
    };
    cancelTask($read);
    $peer->close();
    $server->close();

    $gate = std::chan(1);
    $task = async { return $gate->pull(); };
    $waiting = async {
        try {
            await $task;
        } catch (CanceledException $e) {
            return true;
        }
    };
    cancelTask($waiting);
    $waiters = new ReflectionProperty($task, 'waiters');
    var_dump(count($waiters->getValue($task)));
    $gate->push(17);
    var_dump($task->wait(1.0));

    $blocked = async {
        try {
            $gate->pull();
        } catch (CanceledException $e) {
            return true;
        }
    };
    cancelTask($blocked);
    $gate->close();
}
?>
--EXPECT--
closed
bool(true)
bool(true)
bool(true)
bool(true)
int(0)
int(17)
bool(true)
bool(true)
