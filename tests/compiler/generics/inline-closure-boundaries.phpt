--TEST--
Inline callbacks check dynamic returns, preserve by-value capture timing and finish filtering before mapping
--FILE--
<?php
function rawValue(int $n) {
    return $n === 1 ? 1 : 'invalid';
}
function side(int $n): bool {
    echo 'f', $n;
    return $n > 1;
}
function convertNumber(int $n): int {
    echo 'm', $n;
    return $n * 2;
}
function initial(int &$x): int {
    $x = 100;
    return 10;
}
function main(): void {
    $v = std::vector<int16>([1, 2, 3]);
    $out = $v->filter(fn(int $n): bool => side($n))
             ->map(fn(int $n): int => convertNumber($n));
    echo "\n";
    var_dump($out->count());
    $delta = 2;
    $sum = $v->reduce(fn(int $s, int $n): int => $s + $n + $delta, initial($delta));
    var_dump($sum, $delta);
    try {
        $v->map(fn(int $n): int => rawValue($n))->count();
    } catch (TypeError $e) { echo "invalid\n"; }
    $v->push(4);
    $calls = 0;
    $keep = $v->filter(function(int $n) use (&$calls): bool {
        $calls++;
        return $n > 3;
    });
    var_dump($calls, $keep->count());
    $rows = [['size' => 2, 'index' => 1], ['size' => 2, 'index' => 0], ['size' => 3, 'index' => 2]];
    usort($rows, static function (array $a, array $b): int {
        return ($b['size'] <=> $a['size']) ?: ($a['index'] <=> $b['index']);
    });
    var_dump($rows[0]['index'], $rows[1]['index']);
    $tie = $v->map(fn(int16 $n): int => ($n <=> 1) ?: ($n <=> 2));
    var_dump($tie->first(), $tie->last());
    $cmp = $v->map(fn(int $n): int => $n <=> 2);
    var_dump($cmp->first(), $cmp->last());
}
?>
--EXPECT--
f1f2f3m2m3
int(2)
int(22)
int(100)
invalid
int(4)
int(1)
int(2)
int(0)
int(-1)
int(1)
int(-1)
int(1)
