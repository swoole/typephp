--TEST--
Callback signatures survive returns, branch joins and nested calls, and are restored explicitly
--FILE--
<?php
final class Factory
{
    public static function transform(): std::func<(string): int>
    {
        return function ($text) {
            if ($text === '') return 0;
            return strlen($text);
        };
    }
}

function from_object(object $fn): int
{
    return $fn->toStdFunc<(string): int>()('one');
}

function from_callable(callable $fn): int
{
    return $fn->toStdFunc<(string): int>()('four');
}

function from_closure(Closure $fn): int
{
    $restored = $fn->toStdFunc<(string): int>();
    return $restored('ok');
}

function choose(bool $first): std::func<(string): int>
{
    if ($first) {
        $fn = Factory::transform();
    } else {
        $fn = fn(string $s) => 1;
    }
    return $fn;
}

function main(): void
{
    $count = Factory::transform();
    var_dump(from_object($count), from_callable($count), from_closure($count));
    var_dump(choose(true)('abc'), choose(false)('abc'));
    $outer = fn(string $s) => $count($s);
    var_dump($outer('hello'));
    $store = [fn(mixed $x): mixed => $x, fn(string &$s): string => $s .= '!'];
    $identity = $store[0]->toStdFunc<(mixed): mixed>();
    var_dump($identity(123));
    $s = 'ok';
    $result = $store[1]->toStdFunc<(string &): string>()($s);
    var_dump($result, $s);
}
?>
--EXPECT--
int(3)
int(4)
int(2)
int(3)
int(1)
int(5)
int(123)
string(3) "ok!"
string(3) "ok!"
