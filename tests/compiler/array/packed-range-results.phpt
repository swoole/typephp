--TEST--
Packed array slice, reverse and append preserve bounds, holes, references and failed insertions
--FILE--
<?php
declare(strict_types=1);

function ranges(mixed $input, int $offset, int $length): array {
    return [array_slice($input, $offset), array_slice($input, $offset, $length), array_reverse($input)];
}

function checkRanges(mixed $input): int {
    $errors = 0;
    foreach ([PHP_INT_MIN, -4, -1, 0, 1, 3, PHP_INT_MAX] as $offset) {
        foreach ([PHP_INT_MIN, -3, -1, 0, 1, 4, PHP_INT_MAX] as $length) {
            $expected = [
                array_slice($input, $offset, null, false),
                array_slice($input, $offset, $length, false),
                array_reverse($input, false)
            ];
            if (ranges($input, $offset, $length) !== $expected) { ++$errors; }
        }
    }
    return $errors;
}

function main(): void {
    $holes = [1, 2, 3, 4];
    unset($holes[1]);
    foreach ([[], ['a', 2, null, [5]], $holes, ['k' => 3, 9 => 4, -2 => 'a']] as $input) {
        echo checkRanges($input), "\n";
    }
    checkReferences(7);
}

function checkReferences(mixed $value): void {
    $list = [1, &$value, 'a'];
    $out = [];
    $out[] = array_reverse($list);
    $out[] = array_slice($list, 1, 2);
    $out[] = array_merge($list, $list);
    $alias = $out;
    $out[] = array_reverse($out);
    $value = 8;
    echo json_encode($alias), " ", count($out), "\n";
    $full = [PHP_INT_MAX => 7];
    try { $full[] = array_slice($list, 0); } catch (Error $e) { echo "full ", count($full), "\n"; }
    try { ranges(42, 1, 1); } catch (TypeError $e) { echo "invalid\n"; }
}
?>
--EXPECT--
0
0
0
0
[["a",8,1],[8,"a"],[1,8,"a",1,8,"a"]] 4
full 1
invalid
