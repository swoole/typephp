--TEST--
By-value dynamic calls keep arithmetic results, reference isolation and property read order
--FILE--
<?php
declare(strict_types=1);

class ArithmeticParent
{
    protected int $fee;
    protected readonly int $initial;
}

class ArithmeticChild extends ArithmeticParent
{
    public function initialize(): void { $this->fee = 7; }

    public function total($value)
    {
        if ($value === null) {
            return 'skip';
        }
        return $value + $this->fee + 5;
    }

    public function missing($value)
    {
        return $value + $this->initial + 5;
    }

    public function ratio(mixed $value, mixed $divisor): mixed
    {
        return ($value - $this->fee) / $divisor;
    }

    public function merge(mixed $left, mixed $right): mixed
    {
        $left['changed'] = true;
        return $left + $right;
    }

    public function ordered($value)
    {
        return ($value + $this->fee) + ++$this->fee;
    }
}

class ArithmeticHook extends ArithmeticChild
{
    protected int $fee = 7 {
        get {
            echo "get\n";
            return $this->fee;
        }
    }
}

function main(): void
{
    $object = new ArithmeticChild();
    $method = 'total';
    $hook = new ArithmeticHook();
    var_dump($hook->{$method}(null), $hook->{$method}(2));
    $method = 'missing';
    try {
        $object->{$method}(2);
    } catch (Error $e) {
        echo "uninitialized\n";
    }
    $method = 'total';
    $object->initialize();
    var_dump($object->{$method}('2'), $object->{$method}(0.5), is_float($object->{$method}(PHP_INT_MAX)));
    try {
        $object->{$method}([]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
    $method = 'ratio';
    var_dump($object->{$method}(14, 2));
    try {
        $object->{$method}(14, 0);
    } catch (DivisionByZeroError $e) {
        echo "zero\n";
    }
    $method = 'merge';
    $source = ['a' => 1];
    $ref =& $source;
    $merged = $object->{$method}($ref, ['b' => 2]);
    var_dump(isset($source['changed']), $merged['changed'], $merged['b']);
    $method = 'ordered';
    var_dump($object->{$method}(5));
}
?>
--EXPECT--
get
string(4) "skip"
int(14)
uninitialized
int(14)
float(12.5)
bool(true)
type error
float(3.5)
zero
bool(false)
bool(true)
int(2)
int(20)
