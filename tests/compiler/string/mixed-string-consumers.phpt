--TEST--
Mixed string operations preserve binary data, strict position checks and builtin fallback
--FILE--
<?php
declare(strict_types=1);
function inspectStrings(array $values): void {
    foreach ($values as $value) {
        echo strlen($value), ' ', bin2hex(trim($value)), ' ', bin2hex(strtolower($value)), ' ', bin2hex(strtoupper($value)), '|', "\n";
        echo (int)str_starts_with($value, "A\0"), (int)str_contains($value, "A\0"),
            (int)(strpos($value, "A\0") === 0), (int)(false !== strpos($value, "A\0")),
            (int)(strpos($value, '') !== 0), (int)(strpos($value, '') === false), "\n";
    }
}
function main(): void {
    inspectStrings(["A\0B ", " A\0b", '']);
    foreach ([[1], new stdClass()] as $value) {
        try { echo strlen($value); } catch (TypeError $e) { echo "length "; }
        try { echo trim($value); } catch (TypeError $e) { echo "trim "; }
        try { echo strtolower($value); } catch (TypeError $e) { echo "case "; }
        try { echo (int)(strpos($value, '0') === 0); } catch (TypeError $e) { echo "position "; }
        try { echo (int)str_contains($value, ''); } catch (TypeError $e) { echo "contains\n"; }
    }
}
?>
--EXPECT--
4 410042 61006220 41004220|
111100
4 410062 20610062 20410042|
010100
0   |
000000
length trim case position contains
length trim case position contains
