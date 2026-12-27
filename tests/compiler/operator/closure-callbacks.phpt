--TEST--
Single-return closures in array operations preserve explicit uses, exceptions, diagnostics and sort order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class ClosureRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "exists $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return 5;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function closureValues(array $rows, int $row, string $prefix): void
{
    $mapped = array_map(function ($r) use ($row, $prefix) {
        return ['n' => $r['n'] + $row, 'label' => $prefix . $r['name']];
    }, $rows);
    $selected = array_filter($rows, static function ($r, $k) use ($row): bool {
        return is_string($k) && $r['n'] >= $row;
    }, ARRAY_FILTER_USE_BOTH);
    $total = array_reduce($rows, function ($carry, $r) { return $carry + $r['n']; }, 0);
    $order = $rows;
    uasort($order, static function (array $a, array $b): int { return $a['n'] <=> $b['n']; });
    echo json_encode([$mapped, array_keys($selected), $total, array_keys($order), array_keys($rows)]), "\n";
}

function ordinaryUses(array $rows, mixed $n): void
{
    $out = array_map(function ($r) use (&$n) { return $r['n'] + $n++; }, $rows);
    echo json_encode([$out, $n]), "\n";
    $filtered = array_filter($rows, static function ($r) {
        echo $r['name'], "\n";
        return $r['n'] > 1;
    });
    echo json_encode(array_keys($filtered)), "\n";
}

function main(): void
{
    closureValues([], 2, 'item:');
    $rows = ['z' => ['n' => 3, 'name' => 'Z'], 8 => ['n' => 1, 'name' => 'A'], 'a' => ['n' => 3, 'name' => 'B']];
    closureValues($rows, 2, 'item:');
    ordinaryUses($rows, 4);
    $mixed = ['hit' => ['n' => 1], 'next' => new ClosureRow()];
    $hit = array_find_key($mixed, function ($r, $k) { return $r['n'] === 1; });
    $other = array_find_key($mixed, function ($r, $k) { return $r['n'] === 5; });
    $numbers = array_map(function ($r) { return $r['n']; }, $mixed);
    echo json_encode([$hit, $other, $numbers]), "\n";
    $big = [['n' => PHP_INT_MAX], ['n' => 2]];
    $total = array_reduce($big, function ($sum, $r) { return $sum + $r['n']; }, 0);
    echo gettype($total), "\n";
    $bad = [['n' => 2], 'not a row'];
    try {
        $out = array_map(static function (array $r): int { return $r['n']; }, $bad);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid row\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['n' => null], []];
    echo json_encode(array_map(function ($r) { return $r['n']; }, $missing)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
[[],[],0,[],[]]
[{"z":{"n":5,"label":"item:Z"},"8":{"n":3,"label":"item:A"},"a":{"n":5,"label":"item:B"}},["z","a"],7,[8,"z","a"],["z",8,"a"]]
[{"z":7,"8":6,"a":9},7]
Z
A
B
["z","a"]
get n
get n
["hit","next",{"hit":1,"next":5}]
double
invalid row
2 Undefined array key "n"
[null,null]
