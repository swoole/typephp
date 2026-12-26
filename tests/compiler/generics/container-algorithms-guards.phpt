--TEST--
Algorithm callbacks execute once, guard aliases and release the guard on exceptions
--FILE--
<?php
class Holder {
    public static std::vector<int> $items;
}
function accepts(int $x): bool {
    Holder::$items->push($x);
    return true;
}
function main(): void {
    Holder::$items->push(20);
    Holder::$items->push(30);
    Holder::$items->push(10);
    try {
        Holder::$items->filter(fn(int $x): bool => accepts($x))->count();
    } catch (Error $e) { echo "guard\n"; }
    try {
        Holder::$items->sort(function(int $a, int $b): int {
            if ($a === 10) { throw new RuntimeException("stop"); }
            return $a <=> $b;
        });
    } catch (RuntimeException $e) { echo "stop\n"; }
    var_dump(Holder::$items->first(), Holder::$items->last());
    Holder::$items->push(5);
    var_dump(Holder::$items->count());
    $v = std::vector<int>([1, 2, 3]);
    $calls = 0;
    $all = $v->map(function(int $x) use (&$calls): int {
        $calls++;
        return $x;
    });
    var_dump($calls, $all->count());
    $fn = fn(int $n): int => $n + 1;
    $inc = $v->map($fn);
    var_dump($inc->first());
    $alias = $v->toStdVector<int>();
    foreach ($v as $x) {
        try { $alias->swapRemove(0); } catch (Error $e) { echo "swap\n"; }
        try { $alias->reverse(); } catch (Error $e) { echo "reverse\n"; }
        try { $alias->sort(); } catch (Error $e) { echo "sort\n"; }
        break;
    }
    $scores = std::map<int8, string>();
    $scores[255] = 'abc';
    $lengths = $scores->map(fn(string $text): int => strlen($text));
    var_dump($lengths[-1]);
}
?>
--EXPECT--
guard
stop
int(20)
int(10)
int(4)
int(3)
int(3)
int(2)
swap
reverse
sort
int(3)
