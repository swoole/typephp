--TEST--
Mixed comparisons preserve Zend scalar coercion, numeric strings, strict identity and reference reads
--FILE--
<?php
declare(strict_types=1);

final class ValueCell {
    public function __construct(public mixed $val) {}
}

function comparisons(mixed $a, mixed $b, mixed $row, mixed $cell): array {
    return [
        $a == $b, $a != $b, $a === null, false !== $a, $a == 7, 0 != $a, $a == '01', '0e4' == $a,
        $row['val'] == $b, $b != $row['val'], $row['val'] === $b, $b !== $row['val'],
        $cell->val == $b, $b != $cell->val, $cell->val === $b, $b !== $cell->val,
        $cell->val == 7, 7 === $cell->val, $row['val'] !== 0, $cell->val === false,
        $row['val'] == false, $row['val'] === null, null === $cell->val, $cell->val == null,
        '01' == $row['val'], $cell->val == '0e4', $row['val'] == "a\0b", 'text' === $cell->val,
    ];
}

function referenceRead(mixed $n, int $id): void {
    $row = ['val' => &$n];
    var_dump($row['val'] === $id);
    $n = '07';
    var_dump($row['val'] === $id, $row['val'] == $id);
    $n = null;
    var_dump(null === $row['val']);
}

function main(): void {
    $values = [null, true, false, 0, 1, 7, -1, 7.0, 0.5, NAN, INF, PHP_INT_MAX,
        '', '0', '01', '1', '07', ' 7 ', '7x', '7.0', '0e123', 'text', "a\0b", [], [1], ['a' => 1]];
    $results = [];
    foreach ($values as $a) {
        $row = ['val' => $a];
        $cell = new ValueCell($a);
        foreach ($values as $b) {
            $results[] = comparisons($a, $b, $row, $cell);
        }
    }
    echo count($results), ' ', md5(serialize($results)), "\n";
    referenceRead(7, 7);
}
?>
--EXPECT--
676 f00e3ddd774e9b93e9ab90c7c26917b1
bool(true)
bool(false)
bool(true)
bool(true)
