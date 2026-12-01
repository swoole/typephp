--TEST--
Integer coalesce consumers retain PHP casts, key normalization, fallback laziness and references
--FILE--
<?php
function stringIntegerQuery(array $values, int $fallback): int { return (int)($values['score'] ?? $fallback); }
function integerIntegerQuery(array $values, int $fallback): int { return (int)($values[0] ?? $fallback); }
function variableIntegerQuery(array $values, string $key, int $fallback): int { return (int)($values[$key] ?? $fallback); }
function exactIntegerQuery(array $values): int { return (int)($values['02'] ?? 7); }
function numericIntegerQuery(array $values): int { return (int)($values['2'] ?? 7); }
function specialPresenceKeys(array $values): array {
    return [isset($values['02']), isset($values['+2']), isset($values['-0']), isset($values['']), isset($values["a\0b"]), isset($values['2'])];
}
function noisyIntegerDefault(): int { echo "default\n"; return 31; }
function lazyIntegerQuery(array $values): int { return (int)($values['score'] ?? noisyIntegerDefault()); }
function main(): void {
    $results = [];
    foreach ([11, 11.75, '13', '-2.5', false, true, [], [1], null, '', 'foo'] as $value) {
        $values = ['score' => $value, 0 => $value, '02' => $value];
        $results[] = [stringIntegerQuery($values, 17), integerIntegerQuery($values, 19), variableIntegerQuery($values, '02', 23)];
    }
    echo json_encode($results), "\n";
    $values = [2 => 37, '02' => 41, '+2' => false, '-0' => 0, '' => '', "a\0b" => []];
    echo json_encode([exactIntegerQuery($values), numericIntegerQuery($values), specialPresenceKeys($values)]), "\n";
    $source = ['value' => '43'];
    $values = ['score' => &$source['value']];
    echo stringIntegerQuery($values, 7), "\n";
    $source['value'] = null;
    echo stringIntegerQuery($values, 7), "\n";
    echo lazyIntegerQuery(['score' => 0]), "\n";
    echo lazyIntegerQuery([]), "\n";
}
?>
--EXPECT--
[[11,11,11],[11,11,11],[13,13,13],[-2,-2,-2],[0,0,0],[1,1,1],[0,0,0],[1,1,1],[17,19,23],[0,0,0],[0,0,0]]
[41,37,[true,true,true,true,true,true]]
43
7
0
default
31
