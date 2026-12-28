--TEST--
Callback string chains preserve binary data, case, defaults, short circuits and errors
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

function chains(array $rows, int $limit): void
{
    $a = array_filter($rows, fn($r) => 'ok' === strtolower(trim($r['name'])));
    $b = array_map(fn($r) => [trim($r['note'] ?? '') !== '', str_contains(strtolower(trim($r['name'])), "a\0b")], $rows);
    $c = array_map(fn($r) => str_ends_with(strtoupper(substr(trim($r['name']), -3)), 'OK'), $rows);
    $d = array_find_key($rows, fn($r, $k) => str_starts_with(ltrim($r['name']), 'A') && $k !== 's');
    $e = array_reduce($rows, static function ($s, $r) use ($limit) {
        return $s + (strlen(trim($r['name'])) > $limit ? strlen(substr(trim($r['name']), 1, -1)) : 0);
    }, 0);
    $f = array_map(fn($r) => strlen(trim($r['name'])) === strlen(rtrim($r['note'] ?? '')), $rows);
    $g = array_filter($rows, fn($r) => strtolower(trim($r['name'])) === 'OK');
    echo json_encode([array_keys($a), $b, $c, $d, $e, $f, array_keys($g)]), "\n";
}

function main(): void
{
    chains([], -1);
    $rows = [
        's' => ['name' => "  OK\0", 'note' => ' 0 '],
        -1 => ['name' => " A\0B\t", 'note' => null],
        8 => ['name' => '   '],
        'end' => ['name' => '0', 'note' => 'x'],
        'q' => ['name' => 'xOk', 'note' => 'abc '],
    ];
    chains($rows, -1);
    chains($rows, 2);
    $bad = [['name' => ' ok '], ['name' => []]];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && trim($r['name']) === 'ok')), "\n";
    try {
        echo json_encode(array_map(fn($r) => str_contains(trim($r['name']), ''), $bad)), "\n";
    } catch (TypeError $e) {
        echo "invalid name\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['name' => 'ok'], []];
    try {
        echo json_encode(array_map(fn($r) => trim($r['name']) !== '', $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing name\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0,[],[]]
[["s"],{"s":[true,false],"-1":[false,true],"8":[false,false],"end":[true,false],"q":[true,false]},{"s":true,"-1":false,"8":false,"end":false,"q":true},-1,2,{"s":true,"-1":false,"8":true,"end":true,"q":true},[]]
[["s"],{"s":[true,false],"-1":[false,true],"8":[false,false],"end":[true,false],"q":[true,false]},{"s":true,"-1":false,"8":false,"end":false,"q":true},-1,2,{"s":true,"-1":false,"8":true,"end":true,"q":true},[]]
true
invalid name
2 Undefined array key "name"
missing name
