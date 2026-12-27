--TEST--
Mapped conditions preserve lazy branches, short-circuit diagnostics, values and fallback order
--FILE--
<?php
declare(strict_types=1);

class ChoiceRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return false;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return $key === 'active' ? true : 'extra';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function selectLabels(array $rows, string $label): void
{
    $a = array_map(fn($r) => $r['active'] ? trim($r['name']) : $label, $rows);
    $b = array_map(fn($r) => isset($r['tag']) && $r['tag'] !== '', $rows);
    $c = array_map(fn($r) => $r['active'] ? $r['name'] : null, $rows);
    echo json_encode([$a, $b, $c]), "\n";
}

function selectNumbers(array $rows, int $limit): void
{
    $a = array_map(fn($r) => $r['qty'] > 0 ? $r['qty'] * $r['price'] : 0, $rows);
    $b = array_map(fn($r) => $r['qty'] === 0 ? false : $r['qty'], $rows);
    $c = array_map(fn($r) => [
        'qty' => $r['qty'] > $limit ? $limit : $r['qty'],
        'costly' => $r['qty'] !== 0 && $r['price'] > $limit,
    ], $rows);
    echo json_encode([$a, $b, $c]), "\n";
}

function selectScalars(array $values): void
{
    $a = array_map(fn($x) => $x > 0 ? ($x > 5 ? 'big' : 'small') : 'none', $values);
    $b = array_map(fn($x) => !$x || $x === 3, $values);
    echo json_encode([$a, $b]), "\n";
}

function main(): void
{
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    selectLabels([], 'nothing');
    $off = ['active' => false];
    $on = ['active' => true, 'name' => " X\0Y ", 'tag' => '0'];
    selectLabels(['a' => $on, 7 => $off, -1 => ['active' => false, 'name' => [], 'tag' => null]], "N\0A");
    selectLabels([$off, $on, new ChoiceRow()], '-');
    selectLabels([$off, ['name' => 'x']], 'default');
    selectNumbers([['qty' => 0], ['qty' => 2, 'price' => 8], ['qty' => 7, 'price' => 1]], 4);
    selectNumbers([['qty' => 0], ['qty' => 2, 'price' => PHP_INT_MAX]], 5);
    selectScalars([0, 3, 4, 10, -2, '3', false]);
    try {
        selectLabels([$off, ['active' => true, 'name' => []]], 'none');
    } catch (TypeError $e) {
        echo "invalid name\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[]]
[{"a":"X\u0000Y","7":"N\u0000A","-1":"N\u0000A"},{"a":true,"7":false,"-1":false},{"a":" X\u0000Y ","7":null,"-1":null}]
get active
get name
has tag
get active
get name
[["-","X\u0000Y","extra"],[false,true,false],[null," X\u0000Y ","extra"]]
2 Undefined array key "active"
2 Undefined array key "active"
[["default","default"],[false,false],[null,null]]
[[0,16,7],[false,2,7],[{"qty":0,"costly":false},{"qty":2,"costly":true},{"qty":4,"costly":false}]]
[[0,1.8446744073709552e+19],[false,2],[{"qty":0,"costly":false},{"qty":2,"costly":true}]]
[["none","small","small","big","none","small","none"],[true,true,false,false,false,false,true]]
invalid name
