--TEST--
Computed integer min/max preserve snapshots, nesting, and dynamic fallbacks
--FILE--
<?php
function clampInt(int $value, int $offset): int { return min(255, max(0, $value + $offset)); }
function boxedHalf(): mixed { return 0.5; }
function main(): void
{
    echo json_encode([clampInt(-20, 1), clampInt(5, 2), clampInt(300, 1)]), "\n";
    $value = 1;
    var_dump(min($value + 1, (int)($value = 5) + 1), $value);
    $value = 1;
    var_dump(max((int)($value = 2) + 1, (int)($value = 4) * 2), $value);
    $mixed = boxedHalf();
    var_dump(min($mixed + 1, 2), max($mixed + 1, 2));
    var_dump(min(1.5, 2), max(1, 2.5), min(3, 2, 1));
}
?>
--EXPECT--
[0,7,255]
int(2)
int(5)
int(8)
int(4)
float(1.5)
int(2)
float(1.5)
float(2.5)
int(1)
