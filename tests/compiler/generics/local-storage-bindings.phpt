--TEST--
Private scalar Std bindings preserve old values on failure and release storage on unset
--FILE--
<?php
function branch(bool $bind): void {
    if ($bind) {
        $v = std::vector<int>([5]);
    }
    var_dump(isset($v), empty($v));
    try { echo count($v), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    unset($v);
    unset($v);
    try { echo $v[0]; } catch (Error $e) { echo "released\n"; }
    $v = std::vector<int>(2);
    echo $v[1], "\n";
}

function failValue(): int {
    throw new Exception('element');
}

function replaceValues(array $bad, array $short, array $labels): void {
    $v = std::vector<int>([7, 8]);
    $v = std::vector<int>([$v[1], $v[0]]);
    try {
        $v = std::vector<int>([1, failValue()]);
    } catch (Exception $e) {
        echo $e->getMessage(), ' ', $v[0], ' ', $v[1], "\n";
    }
    try { $v = std::vector<int>($bad); } catch (TypeError $e) { echo "type ", $v[0], "\n"; }
    $a = std::array<int, 2>([3, 4]);
    try { $a = std::array<int, 2>($short); } catch (ValueError $e) { echo "shape ", $a[1], "\n"; }
    $tree = std::orderedMap<string, string>(['old' => 'value']);
    $tree = std::orderedMap<string, string>($labels);
    foreach ($tree as $k => $name) { echo $k, '=', $name, "\n"; }
    unset($tree, $a);
    var_dump(isset($tree), empty($a));
    try { $a = std::array<int, 2>($short); } catch (ValueError $e) { var_dump(isset($a)); }
}

function loops(): void {
    for ($i = std::int(0); $i < 3; ++$i) {
        $v = std::vector<int>();
        $v[] = $i;
        $fresh = std::vector<string>();
        echo $fresh->capacity(), ' ';
        $fresh->reserve(12);
        $map = std::map<string, int>();
        $map['item'] = $v[0];
        echo count($v), ' ', $map['item'], "\n";
    }
}

function main(): void {
    branch(false);
    branch(true);
    replaceValues([1, 'bad'], [1], ['z' => 'last', 'a' => 'first']);
    loops();
    $shared = std::vector<int>([6]);
    $alias = $shared->toStdVector<int>();
    $shared = std::vector<int>([9]);
    unset($shared);
    echo $alias[0], "\n";
}
?>
--EXPECT--
bool(false)
bool(true)
Uninitialized Std container $v
released
0
bool(true)
bool(false)
1
released
0
element 8 7
type 8
shape 4
a=first
z=last
bool(false)
bool(true)
bool(false)
0 1 0
0 1 1
0 1 2
6
