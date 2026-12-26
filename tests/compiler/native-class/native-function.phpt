--TEST--
Explicit Native functions with scalar signatures call directly and stay out of the Zend function table
--FILE--
<?php
namespace Arithmetic {
    #[\Native]
    function plus(int $left, int $right = 2): int
    {
        return $left + $right;
    }
}
namespace {
    use function Arithmetic\plus as add;

    #[Native]
    function accumulate(int &$sum, int $value): void
    {
        $sum += add($value);
    }

    function main(): void
    {
        $sum = 0;
        accumulate($sum, 40);
        var_dump($sum, add(right: 3, left: 4));
        var_dump(function_exists('Arithmetic\plus'), function_exists('accumulate'));
        var_dump(is_callable('Arithmetic\plus'), is_callable('accumulate'), is_callable('main'));
    }
}
?>
--EXPECT--
int(42)
int(7)
bool(false)
bool(false)
bool(false)
bool(false)
bool(true)
