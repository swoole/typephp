--TEST--
Inferred callbacks preserve identity, captures and exact signatures through dynamic storage
--FILE--
<?php
function make_adder(int $offset): std::func<(int): int>
{
    return fn($n) => $n + $offset;
}
function operate(std::func<(int): int> $fn): int
{
    return $fn(3);
}
function erase(mixed $value): mixed
{
    return $value;
}
function recover(mixed $value): void
{
    try {
        $f = $value->toStdFunc<(int): int>();
        var_dump($f(2));
    } catch (TypeError $e) {
        echo "rejected\n";
    }
}
function main(): void
{
    $fn = fn(int $n) => $n + 1;
    var_dump(operate($fn), operate(fn($n) => $n + 2));
    $fn = make_adder(10);
    $items = ['fn' => $fn];
    $copy = $items['fn']->toStdFunc<(int): int>();
    $items['fn'] = make_adder(20);
    var_dump($copy(5), $copy === $fn);
    recover($items['fn']);
    recover(erase(fn(int $a): int => $a));
    recover(fn(string $a): int => strlen($a));
    recover(fn(int $a): string => (string) $a);
    recover(fn(int &$a): int => $a);
    recover(fn($a) => $a);
    recover(fn(int $a = 1): int => $a);
    recover(fn(int ...$args): int => count($args));
    recover('abs');
    recover(abs(...));
    $list = [function (int &$n) { $n++; }, fn() => 4, function () {}];
    $inc = $list[0]->toStdFunc<(int &): void>();
    $n = 4;
    $inc($n);
    $get = $list[1]->toStdFunc<(): int>();
    $noop = $list[2]->toStdFunc<(): void>();
    $noop();
    var_dump($n, $get());
}
?>
--EXPECT--
int(4)
int(5)
int(15)
bool(true)
int(22)
int(2)
rejected
rejected
rejected
rejected
rejected
rejected
rejected
rejected
int(5)
int(4)
