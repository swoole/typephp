--TEST--
Thread instance capture and argument serialization preserve only intra-snapshot aliases
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class ThreadCounter
{
    private int $value = 10;
    public int $writes = 0;

    public function __serialize(): array
    {
        $this->writes++;
        return [$this->value];
    }

    public function __unserialize(array $data): void
    {
        $this->value = $data[0];
    }

    public function check(): void
    {
        $a = std::thread(fn() => ++$this->value);
        $a->join();
        var_dump($a->getResult(), $this->value, $this->writes);
        $b = std::thread(function (): int {
            $read = fn() => $this->value;
            $this->value = 15;
            return $read();
        });
        $b->join();
        var_dump($b->getResult(), $this->value, $this->writes);
        $c = std::thread(function (int $n): int { return $n; }, $this->value);
        $c->join();
        var_dump($c->getResult(), $this->writes);
    }
}

function main(): void
{
    $counter = new ThreadCounter();
    $counter->check();
    $obj = new stdClass();
    $obj->n = 1;
    $n = std::any(10);
    $pair = [&$n, &$n];
    $thread = std::thread(function ($other, array $copy) use ($obj, $pair): array {
        $other->n = 2;
        $copy[0] = 12;
        $pair[0] = 11;
        return [$obj->n, $other->n, $copy[1], $pair[1]];
    }, $obj, $pair);
    $thread->join();
    var_dump($thread->getResult() === [1, 2, 12, 11], $obj->n, $n);
}
?>
--EXPECT--
int(11)
int(10)
int(1)
int(15)
int(10)
int(2)
int(10)
int(2)
bool(true)
int(1)
int(10)
