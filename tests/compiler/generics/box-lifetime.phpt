--TEST--
Box conversion, conditional construction, rebinding and immediate release of ordinary Std containers
--FILE--
<?php
class Tracked {
    public function __destruct() { echo "destroyed\n"; }
}
function readVector(std::vector<int> $v): int { return $v[0]; }
function fromBox(array $boxes): std::vector<int> { return $boxes['v']->toStdVector<int>(); }
function drop(std::vector<int> $v): void {
    unset($v);
    var_dump(isset($v));
    $v = std::vector<int>([99]);
    echo $v[0], "\n";
}
function recover(array $boxes, bool $load): void {
    try { $first = $boxes['bad']->toStdVector<int>(); } catch (TypeError $e) { var_dump(isset($first)); }
    echo $boxes['a']->toStdArray<int, 2>()[0], ' ', count($boxes['v']->toStdVector<int>()), "\n";
    echo readVector($boxes['v']->toStdVector<int>()), ' ', fromBox($boxes)[0], "\n";
    foreach ($boxes['v']->toStdVector<int>() as $item) { echo $item, "\n"; }
    try { $boxes['bad']->toStdVector<int>(); } catch (TypeError $e) { echo "rejected\n"; }
    if ($load) {
        $a = $boxes['a']->toStdArray<int, 2>();
        $m = $boxes['m']->toStdMap<string, int>();
        $o = $boxes['o']->toStdOrderedMap<int, string>();
        $a[0] = 2;
        $m['x'] = 3;
        $o[5] = 'ok';
    }
    if (isset($a)) { echo $a[0], ' ', $m['x'], ' ', $o[5], "\n"; }
    unset($a, $m, $o);
    var_dump(isset($a), empty($m), isset($o));
    try { echo count($a); } catch (Error $e) { echo $e->getMessage(), "\n"; }
    foreach (['v', 'bad', 'v'] as $k) {
        try {
            $v = $boxes[$k]->toStdVector<int>();
            $v[0]++;
        } catch (TypeError $e) { echo "mismatch\n"; }
        echo $v[0], "\n";
    }
}
function main(): void {
    $a = std::array<int, 2>();
    $m = std::map<string, int>();
    $o = std::orderedMap<int, string>();
    $v = std::vector<int>([4]);
    recover(['a' => $a, 'm' => $m, 'o' => $o, 'v' => $v, 'bad' => $m], true);
    drop($v);
    echo $v[0], "\n";
    $iterations = 0;
    while (isset($v) && $iterations < 2) {
        unset($v);
        $iterations++;
    }
    echo "iterations ", $iterations, "\n";
    unset($v, $v);
    var_dump(isset($v), empty($v));
    try { echo $v[0]; } catch (Error $e) { echo "unset\n"; }
    foreach ([7, 8] as $n) {
        $v = std::vector<int>([(int) $n]);
        echo $v[0], "\n";
        unset($v);
    }
    $items = std::vector<Tracked>();
    $items[] = new Tracked();
    $alias = $items->toStdVector<Tracked>();
    unset($items);
    echo "shared ", count($alias), "\n";
    unset($alias);
    echo "released\n";
}
?>
--EXPECT--
bool(false)
0 1
4 4
4
rejected
2 3 ok
bool(false)
bool(true)
bool(false)
Uninitialized Std container $a
5
mismatch
5
6
bool(false)
99
6
iterations 1
bool(false)
bool(true)
unset
7
8
shared 1
destroyed
released
