--TEST--
Regex callbacks preserve PHP results, errors, short circuits and fallback reads
--FILE--
<?php
declare(strict_types=1);

class RegexField implements ArrayAccess
{
    public function offsetExists(mixed $k): bool { echo "has $k ", preg_last_error(), "\n"; return true; }
    public function offsetGet(mixed $k): mixed { echo "get $k\n"; return 'xx'; }
    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

function regexValues(array $values): void
{
    $raw = array_map(fn(string $s) => preg_match('/^x/u', $s), $values);
    echo json_encode($raw), ' ', preg_last_error(), "\n";
    $flags = array_map(static fn($s): bool => preg_match('/^x/u', $s) !== 1, $values);
    echo json_encode($flags), ' ', preg_last_error(), "\n";
    $positive = array_filter($values, static function ($s) { return preg_match('/^x/u', $s); });
    echo json_encode($positive), ' ', preg_last_error(), "\n";
}

function regexRows(array $rows): void
{
    $map = array_map(fn($r) => preg_match('/^x/u', $r['meta']['name'] ?? 'x'), $rows);
    echo json_encode($map), ' ', preg_last_error(), "\n";
    $key = array_find_key($rows, fn($r, $k): bool => preg_match('/^x/u', $r['meta']['name'] ?? '') === 1);
    echo json_encode($key), ' ', preg_last_error(), "\n";
}

function regexQueries(array $values): void
{
    var_dump(array_any($values, fn($s, $k): bool => (bool) preg_match('/^x/u', $s)));
    var_dump(array_all($values, fn($s, $k): bool => !preg_match('/^x/u', $s)));
    var_dump(array_find($values, fn($s, $k) => preg_match('/^x/u', $s)));
    echo preg_last_error(), "\n";
}

function invalidRegex(array $values): void
{
    $out = array_map(fn($s) => preg_match('/[/', $s), $values);
    echo json_encode($out), ' ', preg_last_error(), "\n";
}

function referencedText(mixed $ref): void
{
    regexValues(['a', &$ref]);
}

function main(): void
{
    $values = [5 => 'x', 'id' => 'z', 9 => "\xff"];
    regexValues($values);
    regexValues($values);
    regexValues([]);
    regexQueries(['x', new stdClass()]);
    regexRows(['a' => ['meta' => ['name' => null]], 'b' => [], 8 => ['meta' => ['name' => 'x']]]);
    regexRows([['meta' => ['name' => "\xff"]], ['meta' => new RegexField()]]);
    referencedText('x');
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($level === E_WARNING) {
            echo "warning\n";
        }
        return true;
    });
    invalidRegex([]);
    invalidRegex(['x', 'z']);
    restore_error_handler();
}
?>
--EXPECT--
{"5":1,"id":0,"9":false} 4
{"5":false,"id":true,"9":true} 4
{"5":"x"} 4
{"5":1,"id":0,"9":false} 4
{"5":false,"id":true,"9":true} 4
{"5":"x"} 4
[] 4
[] 4
[] 4
bool(true)
bool(false)
string(1) "x"
0
{"a":1,"b":1,"8":1} 0
8 0
has name 4
get name
[false,1] 0
has name 4
get name
1 0
[0,1] 0
[true,false] 0
{"1":"x"} 0
[] 0
warning
warning
[false,false] 1
