--TEST--
Swiss Map preserves values across growth, deletion, copies and reentrant expressions
--FILE--
<?php
function grow(std::map<string, string> $items): string {
    $items->reserve(1024);
    return '!';
}
function growTotals(std::map<int, bigint> $totals): int {
    $totals->reserve(4096);
    return 5;
}
function makeIndex(array $values): std::map<string, int> {
    $out = std::map<string, int>();
    foreach ($values as $key => $v) {
        $out[(string)$key] = (int)$v;
    }
    return $out;
}
function counters(array $keys): int {
    $counts = std::map<string, int>();
    foreach ($keys as $raw) {
        $key = (string)$raw;
        if (isset($counts[$key])) {
            $counts[$key] += 3;
        } else {
            $counts[$key] = 3;
        }
    }
    return $counts['a'] + $counts['b'];
}
function main(): void {
    $items = std::map<string, string>();
    $items["a\0b"] = 'hello';
    $items['a'] = 'test';
    echo $items["a\0b"] . grow($items), "\n";
    var_dump($items['a']);
    $m = std::map<int, int>();
    for ($i = 0; $i < 4096; ++$i) {
        $m[$i] = $i;
    }
    for ($i = 0; $i < 4096; $i += 2) {
        unset($m[$i]);
    }
    for ($i = 0; $i < 4096; ++$i) {
        $m[$i] += 1;
    }
    $copy = std::map<int, int>($m);
    $m->clear();
    $sum = 0;
    foreach ($copy as $val) {
        $sum += $val;
    }
    var_dump(count($m), count($copy), $sum);
    $totals = std::map<int, bigint>();
    $totals[1] = std::bigInt(10);
    $totals[1] += growTotals($totals);
    var_dump($totals[1]->toString());
    $out = makeIndex(['id' => 4, 'key' => 7]);
    ++$out['key'];
    var_dump($out['key']--);
    var_dump($out['key'], counters(['a', 'b', 'a']));
}
?>
--EXPECT--
hello!
string(4) "test"
int(0)
int(4096)
int(4198400)
string(2) "15"
int(8)
int(7)
int(9)
