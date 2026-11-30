--TEST--
Read-only literal prefixes fold while probes, copies and dynamic root keys retain value semantics
--FILE--
<?php
function prefixRead(int $index): int {
    $values = ['north' => [3, 5, 7, 11], 'south' => [13, 17]];
    return (int)$values['north'][$index & 3];
}
function scalarReads(): array {
    $values = ['name' => "a\0b", 'yes' => true, 'number' => 1.5];
    return [$values['name'], $values['yes'], $values['number']];
}
function dynamicRoot(string $key): int {
    $values = ['north' => [3], 'south' => [13]];
    return (int)$values[$key][0];
}
function copiedChild(): array {
    $values = ['north' => [1, 2]];
    $copy = $values['north']; $copy[0] = 9;
    return [$copy, $values['north']];
}
function probedRead(): array {
    $values = ['north' => [1, 2]];
    return [isset($values['north'][0]), empty($values['north'][1]), $values['missing'] ?? 7];
}
function changeFirst(int &$value): void { $value = 8; }
function staticInitializer(): int {
    static $calls = 0; ++$calls;
    $values = ['north' => [3, 5]];
    return (int)$values['north'][0] + (int)$values['north'][1];
}
function referenceArgument(): array {
    $values = ['north' => [1, 2]];
    changeFirst($values['north'][0]);
    return $values['north'];
}
function main(): void
{
    echo json_encode([prefixRead(0), prefixRead(1), prefixRead(6)]), "\n";
    $scalars = scalarReads();
    echo bin2hex($scalars[0]), ":", (int)$scalars[1], ":", $scalars[2], "\n";
    echo dynamicRoot('north'), ':', dynamicRoot('south'), "\n";
    echo json_encode(copiedChild()), "\n";
    echo json_encode(probedRead()), "\n";
    echo json_encode(referenceArgument()), "\n";
    echo staticInitializer(), ':', staticInitializer(), "\n";
}
?>
--EXPECT--
[3,5,7]
610062:1:1.5
3:13
[[9,2],[1,2]]
[true,false,7]
[8,2]
8:8
