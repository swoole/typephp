--TEST--
Literal switch dispatch preserves loose comparison, label order, grouped cases and receiver effects
--FILE--
<?php
declare(strict_types=1);

final class SwitchRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "unexpected isset "; return false; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return $key === 'meta' ? ['status' => '01'] : '2';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function localSwitch(array $values): void
{
    foreach ($values as $value) {
        switch ($value) {
            default: echo 'D'; break;
            case 0: echo '0'; break;
            case '01': echo '1'; break;
            case 1: echo 'duplicate'; break;
            case 'a':
            case 'b': echo 'L'; break;
            case "a\0b": echo 'N'; break;
            case '2': echo '2'; break;
            case null: echo 'E'; break;
            case 3:
        }
    }
    echo "\n";
}

function numericSwitch(array $values): void
{
    foreach ($values as $value) {
        switch ($value) {
            case '0': echo 'Z'; break;
            case 1: echo 'A'; break;
            case '1': echo 'duplicate'; break;
            case 2: echo 'B'; break;
            default: echo 'D'; break;
        }
    }
    echo "\n";
}

function textSwitch(array $values): void
{
    foreach ($values as $value) {
        switch ($value) {
            case 'red': echo 'R'; break;
            case 'blue':
            case "A\0B": echo 'B'; break;
            default: echo 'D'; break;
        }
    }
    echo "\n";
}

function fields(array $rows): void
{
    foreach ($rows as $row) {
        switch ($row['status']) {
            case 1: echo 'one '; break;
            case 2: echo 'two '; break;
            default: echo 'other '; break;
        }
        switch ($row['meta']['status']) {
            case '1': echo 'one '; break;
            case 'two': echo 'two '; break;
            default: echo 'other '; break;
        }
        echo "done\n";
    }
}

function withReferences(mixed $status): void
{
    fields([['status' => &$status, 'meta' => ['status' => &$status]], new SwitchRow()]);
}

function label(int $n): int { echo "test($n) "; return $n; }

function effects(array $rows): void
{
    foreach ($rows as $row) {
        switch ($row['status']) {
            case 1: echo 'first '; break;
            case label(2): echo 'second '; break;
            case label(3): echo 'third '; break;
        }
        switch ($row['status']) {
            case true: echo 'true'; break;
            case false: echo 'false'; break;
        }
        echo "\n";
    }
}

function missing(array $rows): void
{
    foreach ($rows as $row) {
        switch ($row['status']) {
            case null: echo "empty\n"; break;
            default: echo "other\n"; break;
        }
    }
}

function main(): void
{
    localSwitch([0, '00', 1, '1', '01', '1.0', '1e0', 1.0, 'a', 'b', "a\0b", '2', 3, '', null, true, false, [], 'no']);
    numericSwitch(['0', '00', 0, '1e0', ' 1 ', '001', '2', 2.0, '1x', true, false, null, [], PHP_INT_MAX]);
    textSwitch(['blue', "A\0B", 'A', 'red', true, false, 0, null]);
    withReferences('01');
    effects([['status' => 1], ['status' => 2], ['status' => 0]]);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    missing([[], ['status' => null], ['status' => false], ['status' => '0']]);
    restore_error_handler();
}
?>
--EXPECT--
00111111LLN2E010ED
ZZZAAABBDAZDDD
BBDRRDDD
one one done
get(status) two get(meta) one done
first true
test(2) second true
test(2) test(3) false
Undefined array key "status"
empty
empty
empty
other
