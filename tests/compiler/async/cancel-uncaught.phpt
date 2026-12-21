--TEST--
An unhandled cancellation is fatal inside its task even if the caller catches Throwable
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
function main(): void
{
    $gate = std::chan(1);
    $task = async {
        try {
            $gate->pull();
        } finally {
            echo "cleanup\n";
        }
    };
    try {
        $task->cancel();
        await $task;
    } catch (Throwable $e) {
        echo "caught by caller\n";
    }
    echo "unexpected continuation\n";
}
?>
--EXPECTF--
cleanup
Uncaught exception in async task: %sCanceledException
