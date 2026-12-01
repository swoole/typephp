--TEST--
Direct array presence and coalesce retain null, reference, lazy fallback and snapshot semantics
--FILE--
<?php
function showArrayPresence(array $values, int $index, string $key): void {
    echo json_encode([isset($values[$index]), isset($values[$key]), $values[$index] ?? 7, $values[$key] ?? 8]), "\n";
}
function missingArrayValue(string $label): string { echo 'fallback:', $label, "\n"; return $label; }
function selectArrayValue(array $values, string $key): mixed { return $values[$key] ?? missingArrayValue('run'); }
function clearPresenceSource(array &$source): string { $source = []; return 'cleared'; }
function arrayPresenceSnapshot(array $source): array { return [$source['slot'] ?? 'missing', clearPresenceSource($source)]; }
function computedPresenceKey(array &$source): string { $source['slot'] = 'changed'; echo "key\n"; return 'slot'; }
function arrayFallbackArgs(): array { echo "args\n"; return ['head']; }
function arrayFallbackTail(): string { echo "tail\n"; return 'tail'; }
function joinArrayFallback(string $head, string $tail): string { echo "join\n"; return $head . ':' . $tail; }
function complexArrayFallback(array $values, string $key): mixed {
    return $values[$key] ?? joinArrayFallback(...arrayFallbackArgs(), tail: arrayFallbackTail());
}
function mixedRefArrayFallback(mixed &$value): string { $value = 23; return 'ref'; }
function showRefArrayFallback(array $values, string $key, int $value): void {
    $selected = $values[$key] ?? mixedRefArrayFallback($value);
    echo json_encode([$selected, $value]), "\n";
}
function main(): void {
    showArrayPresence([false, 'slot' => 0], 0, 'slot');
    showArrayPresence([null, 'slot' => null], 0, 'slot');
    showArrayPresence([], -1, 'missing');
    showArrayPresence(['', 'slot' => []], 0, 'slot');
    showArrayPresence(['2' => 13, '02' => 17], 2, '02');
    $source = ['slot' => null];
    $values = [&$source['slot'], 'slot' => &$source['slot']];
    showArrayPresence($values, 0, 'slot');
    $source['slot'] = 0;
    showArrayPresence($values, 0, 'slot');
    echo json_encode([selectArrayValue(['slot' => false], 'slot'), selectArrayValue([], 'slot')]), "\n";
    echo json_encode(arrayPresenceSnapshot(['slot' => ['kept' => 19]])), "\n";
    $source = ['slot' => 'old'];
    echo $source[computedPresenceKey($source)] ?? 'missing', "\n";
    $calls = 0;
    if (isset($source['missing'], $source[(string)++$calls])) { echo "wrong\n"; }
    echo 'calls:', $calls, "\n";
    echo json_encode(complexArrayFallback(['slot' => 0], 'slot')), "\n";
    echo json_encode(complexArrayFallback([], 'slot')), "\n";
    showRefArrayFallback(['slot' => false], 'slot', 0);
    showRefArrayFallback([], 'slot', 0);
}
?>
--EXPECT--
[true,true,false,0]
[false,false,7,8]
[false,false,7,8]
[true,true,"",[]]
[true,true,13,17]
[false,false,7,8]
[true,true,0,0]
fallback:run
[false,"run"]
[{"kept":19},"cleared"]
key
changed
calls:0
0
args
tail
join
"head:tail"
[false,0]
["ref",23]
