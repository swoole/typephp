--TEST--
Array counter updates preserve PHP key conversion, copy-on-write, references and overflow
--FILE--
<?php
final class CounterLimits
{
    public int $limit = PHP_INT_MAX;
}

function updateCounts(array $counts, array $keys, int $step): array
{
    foreach ($keys as $key) {
        $counts[$key]++;
        ++$counts[$key];
        $counts[$key] += $step;
        --$counts[$key];
        $counts[$key]--;
        $counts[$key] -= 1;
    }
    return $counts;
}

function counterValue(mixed $value): mixed { return $value; }

function main(): void
{
    $original = [5, 8, '01' => 10, -2 => 6, "a\0b" => 9, '' => 4];
    $keys = [true, '1', false, 0, '01', '-2', "a\0b", 1.0];
    echo json_encode(updateCounts($original, $keys, 3)), "\n";
    echo json_encode($original), "\n";

    $n = counterValue(4);
    $refs = [&$n, 2];
    $changed = updateCounts($refs, [0, 1], 4);
    echo json_encode([$refs, $changed, $n]), "\n";

    $numbers = [PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MIN, 'az', '10', 0.5];
    $numbers[0]++;
    --$numbers[1];
    $numbers[2] += 5;
    $numbers[3] -= 5;
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        return $level === E_DEPRECATED;
    });
    $numbers[4]++;
    restore_error_handler();
    $numbers[5] -= 2;
    $numbers[6] += 1;
    var_dump(is_float($numbers[0]), is_float($numbers[1]), is_float($numbers[2]), is_float($numbers[3]));
    var_dump($numbers[4], $numbers[5], $numbers[6]);

    $state = new CounterLimits();
    $typed = [&$state->limit];
    try { $typed[0]++; } catch (TypeError $e) { echo "typed increment\n"; }
    try { $typed[0] += 2; } catch (TypeError $e) { echo "typed add\n"; }
    var_dump($state->limit === PHP_INT_MAX);

    try { updateCounts($original, [[]], 2); } catch (TypeError $e) { echo "invalid key\n"; }
    try { updateCounts([[]], [0], 2); } catch (TypeError $e) { echo "invalid value\n"; }
}
?>
--EXPECT--
{"0":9,"1":14,"01":12,"-2":8,"a\u0000b":11,"":4}
{"0":5,"1":8,"01":10,"-2":6,"a\u0000b":9,"":4}
[[7,2],[7,5],7]
bool(true)
bool(true)
bool(true)
bool(true)
string(2) "ba"
int(8)
float(1.5)
typed increment
typed add
bool(true)
invalid key
invalid value
