--TEST--
Small literal strict in_array preserves type identity and evaluates the needle once
--FILE--
<?php
function integerMember(int $value): bool { return in_array($value, [1, 2, 6, 15], true); }
function stringMember(string $value): bool { return in_array($value, ['', '1', "a\0b"], true); }
function mixedMember(mixed $value): bool { return in_array($value, [1, '1', 'x'], true); }
function needle(int &$calls): mixed { $calls++; return 'x'; }
function boxedNumber(): mixed { return 2; }
function main(): void
{
    echo json_encode([integerMember(2), integerMember(3), stringMember(''), stringMember('1'), stringMember("a\0b"), stringMember('a')]), "\n";
    $results = [];
    foreach ([1, 1.0, true, false, null, '1', 'x', [], new stdClass()] as $value) {
        $results[] = mixedMember($value);
    }
    echo json_encode($results), "\n";
    $calls = 0;
    var_dump(in_array(needle($calls), [1, 'x'], true));
    echo 'calls=', $calls, "\n";
    $value = 1;
    var_dump(in_array($value++, [1, 2], true));
    echo 'post=', $value, "\n";
    var_dump(in_array(1.0, [1, 2], true), in_array(true, [1, 2], true));
    var_dump(in_array('1', [1], true), in_array(1, ['1'], true));
    // General calls keep their ordinary array/search semantics.
    var_dump(in_array('1', [1], false));
    var_dump(in_array(1, ['same' => 0, 'same' => 1], true));
    $number = boxedNumber();
    var_dump(in_array(2, [&$number], true));
    $values = [1, 2];
    var_dump(in_array(2, [...$values], true));
    var_dump(in_array(2, [0, 1, 2, 3, 4, 5, 6, 7, 8], true));
    var_dump(in_array(2, [], true));
}
?>
--EXPECT--
[true,false,true,true,true,false]
[true,false,false,false,false,true,true,false,false]
bool(true)
calls=1
bool(true)
post=2
bool(false)
bool(false)
bool(false)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
