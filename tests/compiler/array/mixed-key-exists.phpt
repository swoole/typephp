--TEST--
Mixed array_key_exists receivers, numeric keys and fields used as keys
--FILE--
<?php
declare(strict_types=1);
final class ExistsKey {
    public function __get(string $name): string { echo "read "; return '01'; }
}
function checkRows(array $rows, string $key): void {
    $map = ['01'=>null, 'x'=>1];
    foreach ($rows as $row) {
        try {
            echo (int)array_key_exists('1', $row), (int)array_key_exists($key, $row),
                (int)array_key_exists(1, $row), (int)array_key_exists("a\0b", $row),
                (int)array_key_exists($row['name'], $map), "\n";
        } catch (TypeError $e) { echo "invalid\n"; }
    }
    foreach ([new ExistsKey(), (object)['name'=>'1']] as $obj) {
        echo (int)array_key_exists($obj->name, $map), "\n";
    }
}
function main(): void {
    $value = null;
    checkRows([['01'=>&$value, "a\0b"=>null, 'name'=>'01'], [1=>null, 'name'=>'1'], new stdClass(), false], '01');
}
?>
--EXPECT--
01011
10100
invalid
invalid
read 1
0
