--TEST--
Typed closures forward signatures through functions and infer results across loops and switch arms
--FILE--
<?php
function forward(std::func<(int): int> $fn): std::func<(int): int>
{
    return $fn;
}

function replace(std::func<(int): int> $fn): std::func<(int): int>
{
    $fn = fn(int $n) => $n + 1;
    return $fn;
}

function main(): void
{
    $first = forward(function (int $n): int {
        while (true) {
            if ($n <= 0) return 0;
            if ($n < 10) return $n;
            $n -= 10;
        }
    });
    $second = forward(function (int $n) {
        switch ($n) {
            case 0:
            case 1: return 10;
            default: return 20;
        }
    });
    var_dump(replace($first)(12), $first(12), $second(1), $second(2));
}
?>
--EXPECT--
int(13)
int(2)
int(10)
int(20)
