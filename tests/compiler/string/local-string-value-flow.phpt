--TEST--
Local string SSA preserves byte lengths, loop-carried stores, and foreach fetches
--FILE--
<?php
function flowRecords(array $rows): array {
    $prefix = "r\0";
    $suffix = '!';
    $out = 'empty';
    $log = [];
    foreach ($rows as $key => $value) {
        if ($value === 'skip') { continue; }
        $out = "{$prefix}:{$suffix}";
        $log[] = [bin2hex($out), strlen($out), $key, $value];
        if ($value === 'stop') { break; }
        $out = substr_replace($out, 'X', 0, 1);
    }
    return [bin2hex($out), $log];
}
function flowBranch(bool $flag): array {
    if ($flag) { $s = "0"; } else { $s = "x"; }
    if ($s) { $truth = "true"; } else { $truth = "no"; }
    if ($s === "0") { $test = "zero"; } else { $test = "other"; }
    return [$s, strlen($s), strlen($s . "\0"), $truth . '!', $test . '!'];
}
function flowReassign(int $n): array {
    $s = 'start';
    $seen = [];
    $prefix = 'a';
    for ($i = 0; $i < $n; ++$i) {
        if ($i === 2) { $s = 'other'; continue; }
        $s = $prefix . '!';
        $seen[] = $s;
    }
    return [$s, $seen];
}
function flowMixed(string $id): string {
    $a = "p\0";
    $b = "b";
    return $a . $b . '/' . $id;
}
function flowReferences(array $values): string {
    foreach ($values as &$s) { $s = "changed"; }
    $s = "final";
    return $s . ':' . $values[0];
}
function main(): void {
    echo json_encode(flowRecords([])), "\n";
    echo json_encode(flowRecords(['one','skip','stop','four'])), "\n";
    echo json_encode([flowBranch(true),flowBranch(false)]), "\n";
    echo json_encode([flowReassign(0),flowReassign(3),flowReassign(4)]), "\n";
    echo bin2hex(flowMixed("id\0")), "\n";
    echo flowReferences(['old']), "\n";
}
?>
--EXPECT--
["656d707479",[]]
["72003a21",[["72003a21",4,0,"one"],["72003a21",4,2,"stop"]]]
[["0",1,2,"no!","zero!"],["x",1,2,"true!","other!"]]
[["start",[]],["other",["a!","a!"]],["a!",["a!","a!","a!"]]]
7000622f696400
final:final
