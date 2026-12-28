--TEST--
Counting arrays in callbacks preserves short circuits, Countable effects, exceptions and missing keys
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class ObservedCount implements Countable
{
    public int $calls = 0;

    public function count(): int
    {
        ++$this->calls;
        echo "count ", $this->calls, "\n";
        if ($this->calls === 3) {
            throw new RuntimeException('third call');
        }
        return 4;
    }
}

function countRows(array $rows, int $limit): void
{
    $ids = array_filter($rows, fn($r) => count($r['tags']) > $limit);
    $pairs = array_map(static function (array $r) use ($limit) {
        return [sizeof($r['tags']), count($r['meta']['ids'] ?? []) + $limit];
    }, $rows);
    $sum = array_reduce($rows, fn($s, $r) => $s + count($r['tags']) * $limit, 7);
    echo json_encode([array_keys($ids), $pairs, $sum]), "\n";
}

function main(): void
{
    countRows([], -1);
    $sparse = [3 => 1, 17 => 2, 'key' => 3];
    unset($sparse[17]);
    $rows = [
        'foo' => ['tags' => $sparse, 'meta' => ['ids' => [null]]],
        9 => ['tags' => [], 'meta' => null],
        'end' => ['tags' => [1, 2, 3]],
    ];
    countRows($rows, 2);
    countRows($rows, -1);
    $counter = new ObservedCount();
    $objects = [['tags' => [2]], ['tags' => $counter], ['tags' => []]];
    $hit = array_find_key($objects, fn($r, $k) => count($r['tags']) === 1 && $k === 0);
    echo json_encode([$hit, $counter->calls]), "\n";
    echo json_encode(array_map(fn($r) => count($r['tags']), $objects)), "\n";
    echo array_reduce($objects, fn($s, $r) => $s + sizeof($r['tags']), 10), "\n";
    try {
        $out = array_filter($objects, fn($r) => count($r['tags']) > 0);
        echo json_encode($out), "\n";
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    $bad = [['tags' => [1]], ['tags' => 'invalid']];
    try {
        $out = array_map(fn($r) => count($r['tags'] ?? []), $bad);
        echo json_encode($out), "\n";
    } catch (TypeError $e) {
        echo "invalid\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['tags' => [1]], []];
    try {
        echo json_encode(array_map(fn($r) => count($r['tags']), $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing\n";
    }
    try {
        echo json_encode(array_map(fn($r) => sizeof($r['tags']), $missing)), "\n";
    } catch (TypeError $e) {
        echo "missing alias\n";
    }
    $nested = [['meta' => ['tags' => []]], ['meta' => []]];
    try {
        echo json_encode(array_map(fn(array $r) => count($r['meta']['tags']), $nested)), "\n";
    } catch (TypeError $e) {
        echo "nested\n";
    }
    try {
        echo json_encode(array_map(fn(array $r) => sizeof($r['meta']['tags']), $nested)), "\n";
    } catch (TypeError $e) {
        echo "nested alias\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],7]
[["end"],{"foo":[2,3],"9":[0,2],"end":[3,2]},17]
[["foo",9,"end"],{"foo":[2,0],"9":[0,-1],"end":[3,-1]},2]
[0,0]
count 1
[1,4,0]
count 2
15
count 3
third call
invalid
2 Undefined array key "tags"
missing
2 Undefined array key "tags"
missing alias
2 Undefined array key "tags"
nested
2 Undefined array key "tags"
nested alias
