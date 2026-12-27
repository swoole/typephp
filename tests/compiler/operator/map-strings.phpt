--TEST--
String maps preserve byte offsets, default trim bytes, sparse keys, fallback diagnostics and source values
--FILE--
<?php
declare(strict_types=1);

function mappedBytes(array $strings): void
{
    $clean = array_map(static fn(string $v): string => strtolower(trim($v)), $strings);
    $middle = array_map(fn($v) => strtoupper(substr(trim($v), 1, -1)), $strings);
    $suffix = array_map(fn($v) => substr(strtolower($v), -3), $strings);
    $size = array_map(fn($v) => strlen(ucfirst(trim(strtoupper($v)))), $strings);
    $after = array_map(fn($v) => trim(substr($v, 1, -1)), $strings);
    $empty = array_map(fn($v) => substr($v, 100), $strings);
    $twice = array_map(fn($v) => strtoupper(strtolower(trim($v))), $strings);
    foreach ([$clean, $middle, $suffix, $size, $after, $empty, $twice, $strings] as $values) {
        foreach ($values as $key => $value) {
            echo $key, '=', bin2hex((string)$value), ' ';
        }
        echo ".\n";
    }
}

function mappedFields(array $rows): void
{
    $name = array_map(static fn(array $r): string => trim(strtoupper($r['name'] ?? ' none ')), $rows);
    $short = array_map(fn($r) => substr(strtolower(ltrim($r['meta']['title'])), 0, 4), $rows);
    $lengths = array_map(fn($r) => strlen(trim($r['name'] ?? '')), $rows);
    echo json_encode([$name, $short, $lengths]), "\n";
}

function mappedFallback(array $rows): void
{
    try {
        $out = array_map(fn($r) => strtolower(trim($r['name'])), $rows);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function main(): void
{
    mappedBytes([]);
    mappedBytes(['a' => " \0Ab\0C\t", -7 => "\fFoO\f", 2 => " \xc3\xa9z ", '02' => '0', 6 => '', 9 => "\0 \v\n"]);
    mappedFields([3 => ['meta' => ['title' => ' HiT ']],
        'b' => ['name' => null, 'meta' => ['title' => ' WELCOME ']],
        'c' => ['name' => " 0 ", 'meta' => ['title' => '']]]);
    mappedFallback([['name' => ' x '], ['name' => []]]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    mappedFallback([['name' => ' first '], [], ['name' => ' end ']]);
    restore_error_handler();
}
?>
--EXPECT--
.
.
.
.
.
.
.
.
a=61620063 -7=0c666f6f0c 2=c3a97a 02=30 6= 9= .
a=4200 -7=464f4f 2=a9 02= 6= 9= .
a=006309 -7=6f6f0c 2=a97a20 02=30 6= 9=200b0a .
a=34 -7=35 2=33 02=31 6=30 9=30 .
a=41620043 -7=466f4f 2=c3a97a 02= 6= 9= .
a= -7= 2= 02= 6= 9= .
a=41420043 -7=0c464f4f0c 2=c3a95a 02=30 6= 9= .
a=20004162004309 -7=0c466f4f0c 2=20c3a97a20 02=30 6= 9=00200b0a .
[{"3":"NONE","b":"NONE","c":"0"},{"3":"hit ","b":"welc","c":""},{"3":0,"b":0,"c":1}]
type error
Undefined array key "name"
type error
