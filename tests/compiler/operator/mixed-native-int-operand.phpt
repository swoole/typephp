--TEST--
Mixed numeric locals keep overflow, coercion and exception semantics with native integer operands
--FILE--
<?php
function calculate(mixed $x, int $y): void
{
    var_dump($x + $y, $x - $y, $x * $y);
}

function increment(mixed $x): mixed
{
    return $x + 1;
}

function main(): void
{
    calculate(3, 2);
    calculate(2.5, 2);
    calculate("1.5", 2);
    var_dump(is_float(increment(PHP_INT_MAX)));
    try {
        increment([]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
    var_dump(increment(4));
}
?>
--EXPECT--
int(5)
int(1)
int(6)
float(4.5)
float(0.5)
float(5)
float(3.5)
float(-0.5)
float(3)
bool(true)
type error
int(5)
