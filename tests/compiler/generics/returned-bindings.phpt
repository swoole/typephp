--TEST--
Returned Std containers bind in branches and loops and reject uninitialized reads
--FILE--
<?php
function point(int $x): std::array<int, 2> {
    return std::array<int, 2>([$x, 4]);
}
function values(int $x): std::vector<int> {
    if ($x < 0) { throw new Exception('failed'); }
    return std::vector<int>([$x]);
}
function share(std::vector<int> $v): std::vector<int> { return $v; }
function indexMap(): std::map<string, int> { return std::map<string, int>(['x' => 7]); }
function ordered(): std::orderedMap<int, string> { return std::orderedMap<int, string>([2 => 'ok']); }
function readPoint(std::array<int, 2> $p): int { return $p[0]; }
function blank(): std::vector<int> { return std::vector<int>(); }
function matrix(): std::array<int, [2, 3]> { return std::array<int, [2, 3]>(); }
function rebind(bool $set): void {
    $a = point(4);
    $a = point(5);
    echo $a[0], "\n";
    if ($set) {
        $v = blank();
        $m = matrix();
    }
    var_dump(isset($v), empty($v), isset($v[0]), empty($v[0]));
    try { echo count($m[0]), "\n"; } catch (Error $e) { echo "dimension\n"; }
}

function choose(bool $left): void {
    if ($left) {
        $p = point(1);
    } else {
        $p = point(2);
    }
    $p[1] = 5;
    echo readPoint($p), ' ', $p[1], ' ', count($p), "\n";
}
function missing(bool $set): std::array<int, 2> {
    if ($set) { $p = point(3); }
    var_dump(isset($p), empty($p));
    try { echo $p[0]; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { $p[1] = 2; } catch (Error $e) { echo "write\n"; }
    try { echo count($p); } catch (Error $e) { echo "count\n"; }
    try { foreach ($p as $n) { echo $n; } } catch (Error $e) { echo "foreach\n"; }
    try { echo readPoint($p); } catch (Error $e) { echo "argument\n"; }
    return $p;
}
function main(): void {
    rebind(false);
    rebind(true);
    choose(true);
    choose(false);
    try { missing(false); } catch (Error $e) { echo "return\n"; }
    foreach ([1, 2] as $i) {
        $v = values($i);
        $v[] = 9;
        echo $v[0], ' ', count($v), "\n";
    }
    $v = values(10);
    $old = share($v);
    $v[0] = 11;
    $v = values(12);
    try { $v = values(-1); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
    echo $old[0], ' ', $v[0], "\n";
    try {
        $m = indexMap();
        $o = ordered();
    } catch (Exception $e) { return; }
    $m['x'] = 8;
    echo $m['x'], ' ', $o[2], "\n";
}
?>
--EXPECT--
5
bool(false)
bool(true)
bool(false)
bool(true)
dimension
5
bool(true)
bool(true)
bool(false)
bool(true)
3
1 5 2
2 5 2
bool(false)
bool(true)
Uninitialized Std container $p
write
count
foreach
argument
return
1 2
2 2
failed
11 12
8 ok
