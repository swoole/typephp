--TEST--
Packed argument calls check the actual function name and preserve fallback binding
--FILE--
<?php
function bump(int $x): int { return $x + 1; }
function twice(int $x): int { return $x * 2; }
function other(int $x): int { return $x - 1; }
function pair(int $x, int $y): int { return $x - $y; }
function main(): void {
    for ($i = 0; $i < 6; ++$i) {
        $fn = ($i & 1) ? 'bump' : 'twice';
        if ($i === 2) {
            $fn = 'other';
        }
        if ($i === 3) {
            $fn = 'TWICE';
        }
        echo call_user_func_array($fn, [$i + 2]), "\n";
    }
    $args = [5];
    echo call_user_func_array('bump', $args), "\n";
    echo call_user_func_array('pair', ['y' => 3, 'x' => 7]), "\n";
    $name = ($i & 1) ? 'twice' : 'bump';
    $name = 'missing_target';
    try {
        call_user_func_array($name, [1]);
    } catch (TypeError $e) {
        echo "invalid callback\n";
    }
}
?>
--EXPECT--
4
4
3
10
12
8
6
4
invalid callback
