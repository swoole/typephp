--TEST--
Array search membership preserves falsey keys, strict comparison, numeric strings and argument evaluation
--FILE--
<?php
declare(strict_types=1);

function searchOnce(int &$calls): string
{
    ++$calls;
    return "a\0b";
}

function checkSearch(mixed $value, array $map): void
{
    echo json_encode([
        array_search($value, $map),
        array_search($value, $map, true),
        array_search($value, $map) !== false,
        false === array_search($value, $map, true),
        array_search($value, $map) == false,
        in_array($value, $map, true),
    ]), "\n";
}

function main(): void
{
    $map = ['01', '' => 'other', 'binary' => "a\0b", -2 => '1e2', 'repeat' => '01'];
    foreach (['01', 1, 'other', "a\0b", '100', 'absent'] as $value) {
        checkSearch($value, $map);
    }
    $calls = 0;
    var_dump(false !== array_search(searchOnce($calls), $map, true), $calls);
    var_dump(array_search(1, ['1', 2], true) === false);
}
?>
--EXPECT--
[0,0,true,false,true,true]
[0,false,true,true,true,false]
["","",true,false,true,true]
["binary","binary",true,false,false,true]
[-2,false,true,true,false,false]
[false,false,false,true,true,false]
bool(true)
int(1)
bool(true)
