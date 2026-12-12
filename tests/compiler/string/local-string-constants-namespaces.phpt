--TEST--
Local string folding preserves imported functions, shadowed strlen and by-reference arguments
--FILE--
<?php
namespace ConstantLocal {
use function strlen as bytes;
function strlen(string $value): int { return 99; }
function touch(string &$value): void { $value = 'changed'; }
function modify(string &...$values): void { foreach ($values as &$value) { $value = 'variadic'; } }
function value(string $value): string { return $value; }
function run(): array {
    $left = 'head';
    $right = '.tail';
    value(value: $right);
    $out = $left . $right;
    return [strlen($out), bytes($out), $out];
}
}
namespace {
use function ConstantLocal\touch as renameString;
use function ConstantLocal\modify as replaceStrings;
function changed(): array {
    $first = 'first';
    $second = 'second';
    renameString(value: $first);
    replaceStrings($second);
    return [$first . '!', $second . '!'];
}
function main(): void {
    echo json_encode(\ConstantLocal\run()), "\n";
    echo json_encode(changed()), "\n";
}
}
?>
--EXPECT--
[99,9,"head.tail"]
["changed!","variadic!"]
