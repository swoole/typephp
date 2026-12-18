--TEST--
Std callback references support writable PHP slots, exception unwinding and alias identity
--FILE--
<?php
class Counter
{
    public int $value = 2;
}

function update_slots(std::func<(int &): int> $fn): void
{
    $values = [1, 'bad'];
    $counter = new Counter();
    var_dump($counter->value);
    $fn($values[0]);
    $fn($counter->value);
    var_dump($values[0], $counter->value);
    $n = 10;
    var_dump($fn($n), $n);
    try {
        $fn($values[1]);
    } catch (TypeError $e) {
        echo "type checked\n";
    }
}

function assignment_order(std::func<(int &): int> $fn): void
{
    $n = 1;
    $n = $fn($n);
    var_dump($n);
    $n = 1;
    var_dump($fn($n) + $n);
}

function update_or_throw(std::func<(int &): void> $fn): void
{
    $x = 1;
    try {
        $fn($x);
    } catch (RuntimeException $e) {
        var_dump($x);
    }
}

function check_writeback(std::func<(mixed &): void> $fn): void
{
    $n = 10;
    try {
        $fn($n);
    } catch (TypeError $e) {
        var_dump($n);
    }
}

function update_pair(std::func<(int &, int &): int> $fn): void
{
    $i = 5;
    $alias =& $i;
    $result = $fn($i, $alias);
    var_dump($result, $i);
    $left = 5;
    $right = 5;
    $result = $fn($left, $right);
    var_dump($result, $left, $right);
}

function main(): void
{
    update_slots(fn(int &$n): int => ++$n);
    assignment_order(function (int &$n): int {
        $n = 5;
        return 10;
    });
    update_or_throw(function (int &$n): void {
        $n = 42;
        throw new RuntimeException();
    });
    update_pair(function (int &$a, int &$b): int
    {
        $a += 2;
        return ++$b;
    });
    check_writeback(function (mixed &$value): void
    {
        $value = 'wrong';
    });
}
?>
--EXPECT--
int(2)
int(2)
int(3)
int(11)
int(11)
type checked
int(10)
int(15)
int(42)
int(8)
int(8)
int(6)
int(7)
int(6)
int(10)
