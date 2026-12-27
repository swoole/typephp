--TEST--
Row filters preserve keys, short circuit, references, callback diagnostics and copy on write
--FILE--
<?php
declare(strict_types=1);

class FilterAccess implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return true;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkRows(array $rows): void
{
    $out = array_filter($rows, static fn(array $r): bool => $r['active']);
    echo json_encode(array_keys($out)), "\n";
    $out['first']['active'] = false;
    echo json_encode([$rows['first'], $out['first']]), "\n";
    echo json_encode(array_keys(array_filter($rows, fn($r) => isset($r['alias'])))), "\n";
    echo json_encode(array_keys(array_filter($rows, fn($r) => !empty($r['alias'])))), "\n";
    echo count(array_filter($rows, fn($r) => $r['active'] && ($r['rank'] >= 2 || $r['tag'] === 'ok'))), "\n";
    echo count(array_filter($rows, static fn(array $r): bool => $r['active'] || $r['meta']['open'])), "\n";
    echo count(array_filter($rows, fn($r) => $r['alias'] !== null)), "\n";
}

function checkFallback(array $rows): void
{
    echo json_encode(array_keys(array_filter($rows, fn($row) => $row['active']))), "\n";
    echo count(array_filter($rows, static fn(mixed $row): bool => isset($row['active']))), "\n";
}

function checkTypes(array $rows): void
{
    try {
        $out = array_filter($rows, static fn(array $r): bool => $r['active']);
        echo count($out), "\n";
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function checkReference(mixed $row): void
{
    $rows = [['active' => true], &$row];
    $out = array_filter($rows, fn($r) => $r['active']);
    $row = ['active' => false];
    echo json_encode($out), "\n";
}

function main(): void
{
    set_error_handler(static function (int $type, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    checkRows([
        'first' => ['active' => true, 'rank' => 2, 'alias' => null],
        9 => ['active' => false, 'meta' => ['open' => true]],
        -4 => ['active' => true, 'rank' => 0, 'tag' => 'ok', 'alias' => '0'],
        '02' => ['active' => true, 'rank' => 3, 'alias' => 'x'],
    ]);
    checkFallback([['active' => true], new FilterAccess(), ['active' => '0']]);
    checkFallback([['active' => true], [], ['active' => 'ok']]);
    checkReference(['active' => true]);
    checkTypes([]);
    checkTypes([['active' => true], ['active' => 1]]);
    checkTypes([['active' => true], 42]);
    restore_error_handler();
}
?>
--EXPECT--
["first",-4,"02"]
[{"active":true,"rank":2,"alias":null},{"active":false,"rank":2,"alias":null}]
[-4,"02"]
["02"]
3
4
Undefined array key "alias"
2
get active
[0,1]
has active
3
Undefined array key "active"
[0,2]
2
[{"active":true},{"active":false}]
0
type error
type error
