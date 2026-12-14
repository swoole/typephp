--TEST--
Guarded calls share positional arguments with Zend and preserve override and callback semantics
--FILE--
<?php
declare(strict_types=1);

interface VirtualCost
{
    public function price(int $x, int $y): int;
    public function setFee(int $fee): void;
    public function identity($value);
}

class LocalCost implements VirtualCost
{
    public function __construct(public int $fee) {}

    public function price(int $x, int $y): int
    {
        return $this->fee + 10 * $x + $y;
    }

    public function setFee(int $fee): void { $this->fee = $fee; }
    public function identity($value) { return $value; }

    public function describe(string $label, bool $visible, float $amount): string
    {
        return $visible ? $label . (int) $amount : '';
    }

    public function addFee(int $amount): int
    {
        return $this->fee + $amount;
    }
}

class RemoteCost extends LocalCost
{
    public function price(int $x, int $y): int
    {
        if ($x < 0) {
            throw new RuntimeException('negative');
        }
        return parent::price($x, $y) + 100;
    }
}

class MagicCost
{
    public function __call(string $name, array $args): int
    {
        return 1000 + $args[0] + $args[1];
    }
}

function nextValue(int &$counter): int
{
    return ++$counter;
}

function total(VirtualCost $cost, int &$counter): int
{
    return $cost->price(nextValue($counter), nextValue($counter));
}

function calculate(object $cost, mixed $x): int
{
    return $cost->price($x, 1);
}

function describeCost(object $cost, mixed $value): string
{
    return $cost->describe('fee=', true, $value);
}

function changeFee(VirtualCost $cost, mixed $value): mixed
{
    $cost->setFee(10);
    return $cost->identity($value);
}

function runCallback(callable $callback): int
{
    return $callback(5);
}

function main(): void
{
    $a = new LocalCost(3);
    $b = new RemoteCost(7);
    $c = new LocalCost(9);
    $factory = eval('return static function () { return new class extends LocalCost {
        public function __construct() { parent::__construct(2); }
        public function price(int $x, int $y): int { return 200 + 10 * $x + $y; }
    }; };');
    $other = $factory();
    $counter = 0;
    var_dump(total($a, $counter), total($b, $counter), total($other, $counter), $counter);
    var_dump(calculate($a, 2), calculate($b, 3), calculate(new MagicCost(), 4));
    try {
        calculate($a, []);
    } catch (TypeError $e) {
        echo "bad type\n";
    }
    try {
        calculate($b, -1);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump(runCallback([$a, 'addFee']), runCallback([$c, 'addFee']), runCallback([$b, 'addFee']));
    var_dump(describeCost($a, 1), describeCost($a, 2.5));
    $input = ['held'];
    $alias =& $input;
    $snapshot = changeFee($a, $alias);
    $input[0] = 'changed';
    var_dump($a->fee, $snapshot[0], changeFee($b, null));
}
?>
--EXPECT--
int(15)
int(141)
int(256)
int(6)
int(24)
int(138)
int(1005)
bad type
negative
int(8)
int(14)
int(12)
string(5) "fee=1"
string(5) "fee=2"
int(10)
string(4) "held"
NULL
