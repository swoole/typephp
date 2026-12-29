--TEST--
Dynamic byte searches and string defaults preserve false, empty needles, binary strings and loose switch cases
--FILE--
<?php
class ByteTable {
    public array $data = ['a' => '01', 'b' => null, 'c' => 42];
}

function cachedByte(string $key): int {
    static $table = ['a' => 3, 'b' => null];
    return isset($table[$key]) ? $table[$key] : 5;
}

function main(): void {
    $o = new ByteTable();
    $s = "A\0aB\xff";
    $needles = ['a', 'B', "\0", '', 'Ab', 'x', "\xff"];
    $sum = 0;
    for ($i = 0; $i < 7; ++$i) {
        $p = strripos($s, $needles[$i]);
        $q = stripos($s, $needles[$i]);
        var_dump($p, $q);
        $key = ($i & 1) ? 'a' : 'b';
        $sum += strlen('tag:' . ($o->data[$key] ?? 7));
        $sum += cachedByte(($i & 1) ? 'a' : 'b');
        switch ($o->data[$key] ?? 'z') {
            case '1': $sum += 2; break;
            case 'z': $sum += 3; break;
            default: $sum += 5; break;
        }
    }
    var_dump($sum);
}
?>
--EXPECT--
int(2)
int(0)
int(3)
int(3)
int(1)
int(1)
int(5)
int(0)
int(2)
int(2)
bool(false)
bool(false)
bool(false)
int(4)
int(85)
