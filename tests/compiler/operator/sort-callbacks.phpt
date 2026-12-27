--TEST--
Row sorting preserves stable ties, key policy, copies and observable fallback comparisons
--FILE--
<?php
declare(strict_types=1);

function sortKeys(array $rows): void
{
    $copy = $rows;
    $ok = uasort($rows, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    echo json_encode([$ok, array_keys($rows), array_column($rows, 'id'), array_keys($copy)]), "\n";
    $ok = usort($rows, fn($a, $b) => $a['score'] <=> $b['score']);
    echo json_encode([$ok, array_keys($rows), array_column($rows, 'id')]), "\n";
}

function sortNames(array $rows): void
{
    uasort($rows, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    echo json_encode(array_keys($rows)), "\n";
    usort($rows, fn($a, $b) => ($a['meta']['n'] <=> $b['meta']['n']) ?: strcmp($b['name'], $a['name']));
    echo json_encode(array_column($rows, 'name')), "\n";
}

function sortTies(): void
{
    $rows = [];
    for ($i = 0; $i < 40; ++$i) {
        $rows[] = ['group' => $i % 2, 'rank' => $i % 3, 'id' => $i];
    }
    unset($rows[1], $rows[18]);
    uasort($rows, fn($a, $b) => ($a['group'] <=> $b['group']) ?: ($b['rank'] <=> $a['rank']));
    echo json_encode(array_keys($rows)), "\n";
}

function sortMiss(array $rows): void
{
    $original = $rows;
    try {
        usort($rows, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);
        echo json_encode($rows), "\n";
    } catch (TypeError $e) {
        echo $rows === $original ? "unchanged\n" : "changed\n";
    }
}

function sortSecondary(array $rows): void
{
    usort($rows, fn($a, $b) => ($a['id'] <=> $b['id']) ?: ($a['other'] <=> $b['other']));
    echo json_encode($rows), "\n";
}

function main(): void
{
    sortKeys([]);
    sortKeys(['single' => ['score' => 2, 'id' => 'A']]);
    sortKeys(['last' => ['score' => '10', 'id' => 'A'], 11 => ['score' => 2, 'id' => 'B'],
        -4 => ['score' => '02', 'id' => 'C'], '02' => ['score' => PHP_INT_MIN, 'id' => 'D'],
        'top' => ['score' => PHP_INT_MAX, 'id' => 'E']]);
    sortNames([5 => ['name' => "a\0b", 'meta' => ['n' => 0]],
        2 => ['name' => "A\0b", 'meta' => ['n' => 1]],
        3 => ['name' => "a\0c", 'meta' => ['n' => 0]]]);
    sortTies();
    sortMiss([['score' => 2], ['score' => null], ['score' => 1.5]]);
    sortMiss([['score' => 2], ['score' => 1], 3]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    sortMiss([['score' => 7], [], ['score' => -1]]);
    sortSecondary([['id' => 2], ['id' => 1]]);
    restore_error_handler();
}
?>
--EXPECT--
[true,[],[],[]]
[true,[],[]]
[true,["single"],["A"],["single"]]
[true,[0],["A"]]
[true,["top","last",11,-4,"02"],["E","A","B","C","D"],["last",11,-4,"02","top"]]
[true,[0,1,2,3,4],["D","B","C","A","E"]]
[5,2,3]
["a\u0000c","a\u0000b","A\u0000b"]
[2,8,14,20,26,32,38,4,10,16,22,28,34,0,6,12,24,30,36,5,11,17,23,29,35,7,13,19,25,31,37,3,9,15,21,27,33,39]
[{"score":null},{"score":1.5},{"score":2}]
changed
Undefined array key "score"
Undefined array key "score"
[[],{"score":-1},{"score":7}]
[{"id":1},{"id":2}]
