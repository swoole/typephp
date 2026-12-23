--TEST--
Recursive pair operations retain numeric key rules, COW, reference writes and recursion errors
--FILE--
<?php
function replaceCycle(array $cycle): void {
    array_replace_recursive($cycle, $cycle);
}

function main(): void {
    $a = ['row' => ['p' => 7, 'q' => 5], 6 => 'a'];
    $b = ['row' => ['q' => 3], 9 => 'b'];
    $saved = $b;
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $b['row']['q'] = $i;
        $replaced = array_replace_recursive($a, $b);
        $merged = array_merge_recursive($a, $b);
        $sum += $replaced['row']['q'];
        $sum += $merged['row']['q'][1];
        $sum += $merged['missing']['key'] ?? 2;
    }
    echo json_encode($merged), "\n", json_encode($replaced), "\n";
    var_dump($sum, $saved['row']['q'], $a['row']['q']);
    $empty = [];
    $sparse = [3 => 'a', 7 => 'b'];
    $renumbered = array_merge_recursive($sparse, $empty);
    $preserved = array_replace_recursive($sparse, $empty);
    $both = array_merge_recursive($empty, $empty);
    $both[] = 'changed';
    echo json_encode([$renumbered, $preserved, $both, $empty]), "\n";
    $n = std::any(1);
    $refs = ['x' => [&$n]];
    $refs['x'][0] = 8;
    var_dump($n);
    $cycle = std::any([]);
    $cycle['self'] = &$cycle;
    try {
        replaceCycle($cycle);
    } catch (Error $e) {
        echo "recursion\n";
    }
}
?>
--EXPECT--
{"row":{"p":7,"q":[5,2]},"0":"a","1":"b"}
{"row":{"p":7,"q":2},"6":"a","9":"b"}
int(12)
int(3)
int(5)
[["a","b"],{"3":"a","7":"b"},["changed"],[]]
int(8)
recursion
