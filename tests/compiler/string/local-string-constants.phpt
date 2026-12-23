--TEST--
Local string folding preserves loop writes, references, snapshots and variable-name reads
--FILE--
<?php
function literalPair(int $count): array {
    $prefix = "head\0";
    $suffix = '.tail';
    $out = '';
    $sum = 0;
    for ($i = 0; $i < $count; ++$i) {
        $out = $prefix . $suffix;
        $sum += strlen($out);
    }
    return [bin2hex($out), $sum];
}
function changingPair(int $count): string {
    $prefix = 'a';
    $out = '';
    for ($i = 0; $i < $count; ++$i) {
        $out = $prefix . '!';
        $prefix = 'b';
    }
    return $out;
}
function conditionalPair(bool $flag): string {
    $prefix = 'a';
    if ($flag) { $prefix = 'b'; }
    return $prefix . '!';
}
function replaceString(string &$value): void { $value = 'changed'; }
function referencePair(): string {
    $prefix = 'old';
    replaceString(value: $prefix);
    return $prefix . '!';
}
function capturedPair(): string {
    $prefix = 'old';
    $callback = function () use (&$prefix): void { $prefix = 'captured'; };
    $callback();
    return $prefix . '!';
}
class StringConstantTypedReference { public int $value = 1; }
function referenceAssignmentResult(): array {
    $object = new StringConstantTypedReference();
    $binding =& $object->value;
    if ($binding = '0.0') { $out = 'nonzero'; } else { $out = 'zero'; }
    return [$out . '!', $object->value];
}
function snapshotPair(): array {
    $prefix = 'old';
    $copy = $prefix;
    $prefix = substr_replace($prefix, 'X', 0, 1);
    return [$copy . '!', $prefix . '!'];
}
function namedRead(): array {
    $prefix = 'left';
    $suffix = 'right';
    $out = $prefix . $suffix;
    return compact('prefix', 'suffix', 'out');
}
function staticPair(): string {
    static $prefix = 'a';
    $out = $prefix . '!';
    $prefix = 'b';
    return $out;
}
function main(): void {
    echo json_encode([literalPair(0), literalPair(1), literalPair(3)]), "\n";
    echo json_encode([changingPair(0), changingPair(1), changingPair(3)]), "\n";
    echo conditionalPair(false), ',', conditionalPair(true), "\n";
    echo referencePair(), ',', capturedPair(), "\n";
    echo json_encode(referenceAssignmentResult()), "\n";
    echo json_encode(snapshotPair()), "\n";
    echo json_encode(namedRead()), "\n";
    echo staticPair(), ',', staticPair(), "\n";
}
?>
--EXPECT--
[["",0],["68656164002e7461696c",10],["68656164002e7461696c",30]]
["","a!","b!"]
a!,b!
changed!,captured!
["zero!",0]
["old!","Xld!"]
{"prefix":"left","suffix":"right","out":"leftright"}
a!,b!
