--TEST--
Integer reductions preserve slice bounds, padding order, duplicate keys, overflow and Zend conversions
--FILE--
<?php
function reductions(array $a, int $offset, int $length, int $value): array {
    return [
        array_product($a), array_sum($a),
        array_sum(array_slice($a, $offset)),
        array_sum(array_slice($a, $offset, $length)),
        array_sum(array_pad($a, $length, $value))
    ];
}
function referenceReductions(array $a, int $offset, int $length, int $value): array {
    $sum = 'array_sum';
    $product = 'array_product';
    $slice = 'array_slice';
    $pad = 'array_pad';
    return [$product($a), $sum($a), $sum($slice($a, $offset)),
        $sum($slice($a, $offset, $length)), $sum($pad($a, $length, $value))];
}
function filled(array $keys, int $value): mixed {
    return array_sum(array_fill_keys($keys, $value));
}
function verifyReductions(mixed $v): void {
    $cases = [[], [1, 2, 3, 4], [1, 2, 3.5], ['3', null, false], [2, &$v, 1],
        [0 => 4, 5 => 6], ['a' => 7, 1 => 4], [PHP_INT_MAX, 2, -2], [PHP_INT_MIN, -1],
        [PHP_INT_MAX, -1], [1, 0, -2]];
    $bad = 0;
    foreach ($cases as $a) {
        foreach ([0, 2, -1, -8, PHP_INT_MIN, PHP_INT_MAX] as $offset) {
            foreach ([0, 2, -1, 7, -7] as $length) {
                foreach ([1, -3, PHP_INT_MAX] as $value) {
                    if (reductions($a, $offset, $length, $value) !== referenceReductions($a, $offset, $length, $value)) {
                        ++$bad;
                    }
                }
            }
        }
    }
    $sum = 'array_sum';
    $fill = 'array_fill_keys';
    foreach ([[], ['a','b'], ['a','a'], [0,64,128], [1,'1','01'], ['-2',-2], [true,1,null,''],
        [1, &$v, '9'], range(1, 70)] as $keys) {
        foreach ([0, 3, -5, PHP_INT_MIN, PHP_INT_MAX] as $value) {
            if (filled($keys, $value) !== $sum($fill($keys, $value))) { ++$bad; }
        }
    }
    var_dump($bad, $v);
    try { reductions([], 0, PHP_INT_MIN, 0); } catch (ValueError $e) { echo "invalid size\n"; }
    $a = [0, 1, 2, 3];
    $copy = $a;
    for ($i = 0; $i < 4; $i++) {
        unset($a[$i & 1]);
    }
    var_dump(array_keys($a), count($copy));
}
function main(): void { verifyReductions(9); }
?>
--EXPECT--
int(0)
int(9)
invalid size
array(2) {
  [0]=>
  int(2)
  [1]=>
  int(3)
}
int(4)
