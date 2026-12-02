--TEST--
Shared empty array values preserve COW, references, calls and packed fill payloads
--FILE--
<?php
function emptyArrayValue(): array { return []; }
function appendValue(array $value): array { $value[] = 'callee'; return $value; }
function appendReference(array &$value): void { $value[] = 'reference'; }
function makePacked(int $value): array { $rows = [$value, $value + 1]; return $rows; }
function main(): void {
    $left = emptyArrayValue();
    $right = emptyArrayValue();
    $copy = $left;
    $alias =& $left;
    $alias[] = 'caller';
    $result = appendValue($left);
    appendReference($left);
    var_dump($left === ['caller', 'reference'], $result === ['caller', 'callee']);
    var_dump($right === [], $copy === [], emptyArrayValue() === []);
    $right['x'] = 3;
    var_dump($right === ['x' => 3], makePacked(7) === [7, 8]);
    $values = array_fill(0, 64, ['x' => 1]);
    $values[0]['x'] = 9;
    var_dump(count($values) === 64, $values[0] === ['x' => 9], $values[1] === ['x' => 1]);
    $seed = str_repeat('v', 16);
    $seedAlias =& $seed;
    $filled = array_fill(0, 8, $seedAlias);
    $seed = 'changed';
    var_dump($filled[0] === str_repeat('v', 16), $filled[7] === $filled[0]);
    $zero = array_fill(0, 0, null);
    $zero[] = 5;
    var_dump($zero === [5], array_fill(-2, 3, true) === [-2 => true, -1 => true, 0 => true]);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
