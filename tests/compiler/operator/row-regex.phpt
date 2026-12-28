--TEST--
Loop regex subjects preserve input snapshots, missing offsets, captures and PCRE errors
--FILE--
<?php
declare(strict_types=1);

class RegexOffsets implements ArrayAccess
{
    public function offsetExists(mixed $k): bool { echo "has $k\n"; return $k !== 'none'; }
    public function offsetGet(mixed $k): mixed { echo "get $k\n"; return "ABC"; }
    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

function matchRows(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += preg_match('/^([a-z]+)$/iu', $row['body']['name'] ?? '', $matches);
        echo json_encode($matches), " ", preg_last_error() === PREG_BAD_UTF8_ERROR ? 'utf8' : 'ok', "\n";
        if (preg_match('/^(?<word>.+)$/', $row['id'], $matches)) {
            echo strlen($matches[1]), " ", strlen($matches['word']), "\n";
        }
    }
    echo $sum, "\n";
}

function aliases(mixed $v): void
{
    $matches = &$v;
    $row = ['name' => &$v];
    foreach ([$row] as $item) {
        preg_match('/^(a+)$/', $item['name'], $matches);
        echo json_encode($v), "\n";
    }
}

function emptyMatchOutput(array $rows): void
{
    $matches = [];
    foreach ($rows as $r) {
        echo preg_match('/^(a+)$/', $r['name'], $matches), ' ', json_encode($matches), "\n";
    }
    // A failed pattern must leave the previous output untouched.
    foreach ($rows as $r) {
        try {
            preg_match('/[/', $r['name'], $matches);
        } catch (RuntimeException $e) {
            echo "invalid ", json_encode($matches), "\n";
            break;
        }
    }
}

function main(): void
{
    matchRows([
        ['body' => ['name' => 'Test'], 'id' => '123'],
        ['body' => ['name' => "\xff"], 'id' => ''],
        ['body' => new RegexOffsets(), 'id' => 'a'],
        ['body' => ['name' => null], 'id' => ''],
        ['id' => 'abc'],
        ['body' => ['name' => 'ABC'], 'id' => "x\0y"],
    ]);
    aliases('aaa');
    foreach ([new RegexOffsets()] as $row) {
        echo preg_match('/^A/', $row['name'], $matches), "\n";
        echo preg_match('/^B/', $row['none'] ?? 'B', $matches), "\n";
    }
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        if ($level !== E_WARNING || $file === '' || $line < 1) { return false; }
        echo str_contains($message, 'Undefined array key') ? "missing\n" : "other\n";
        return true;
    });
    foreach ([['name' => 'ABC'], [], ['name' => 123], ['name' => 'XYZ']] as $row) {
        try {
            echo preg_match('/^([A-Z]+)$/', $row['name'], $matches), "\n";
        } catch (TypeError $e) { echo "type\n"; }
        echo json_encode($matches), "\n";
    }
    restore_error_handler();
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        if ($level !== E_WARNING || $file === '' || $line < 1) { return false; }
        throw new RuntimeException($message);
    });
    emptyMatchOutput([['name' => 'x'], ['name' => 'aa'], ['name' => ''], ['name' => 'aaa']]);
    restore_error_handler();
}
?>
--EXPECT--
["Test","Test"] ok
3 3
[] utf8
has name
get name
["ABC","ABC"] ok
1 1
[] ok
[] ok
3 3
["ABC","ABC"] ok
3 3
3
["aaa","aaa"]
get name
1
has none
1
1
["ABC","ABC"]
missing
type
["ABC","ABC"]
type
["ABC","ABC"]
1
["XYZ","XYZ"]
0 []
1 ["aa","aa"]
0 []
1 ["aaa","aaa"]
invalid ["aaa","aaa"]
