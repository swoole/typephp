--TEST--
Array shorthand ternaries snapshot the winning value and evaluate only necessary defaults
--FILE--
<?php
declare(strict_types=1);

function fallback(int &$calls): int
{
    return 7 + ++$calls;
}

function choose(array $data): void
{
    $calls = 0;
    $v = $data['first'] ?: ($data['second'] ?: fallback($calls));
    echo json_encode($v), '/', $calls, "\n";
}

function main(): void
{
    choose(['first' => 12]);
    choose(['first' => '0', 'second' => '0.0']);
    choose(['first' => [], 'second' => false]);
    choose(['first' => null, 'second' => [3]]);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    choose(['second' => 42]);
    restore_error_handler();
    $a = std::any(5);
    $values = [&$a, 99];
    $v = $values[0] ?: $values[1];
    $a = 11;
    echo $v, '/', $a, "\n";
    $values[0] = 0;
    echo $values[0] ?: $values[1], "\n";
}
?>
--EXPECT--
12/0
"0.0"/0
8/1
[3]/0
Undefined array key "first"
42/0
5/11
99
