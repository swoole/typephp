--TEST--
Nested thread requests, snapshot order and failures before launch
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class RefuseTransfer
{
    public function __serialize(): array
    {
        throw new RuntimeException('refused');
    }
}

function main(): void
{
    $n = 7;
    $outer = std::thread(function ($before, $after) use ($n) {
        $inner = std::thread(fn() => [$n, $before, $after]);
        $inner->join();
        return $inner->getResult();
    }, $n, ++$n);
    $outer->join();
    var_dump($outer->getResult() === [7, 7, 8], $n);
    try {
        std::thread(function () {}, new RefuseTransfer());
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $bad = ['q' => new Std\Thread\Queue()];
        std::thread(function () use ($bad) {});
    } catch (TypeError $e) {
        echo "nested handle\n";
    }
    try {
        $named = std::any(['a' => 1]);
        std::thread(function () {}, ...$named);
    } catch (TypeError $e) {
        echo "named argument\n";
    }
    $t = std::thread(function () { exit(17); });
    $t->join();
    var_dump($t->getExitStatus(), Std\Thread::activeCount());
}
?>
--EXPECT--
bool(true)
int(8)
refused
nested handle
named argument
int(17)
int(1)
