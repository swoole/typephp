--TEST--
Native String and Array call temporaries preserve values, ordering and exceptions
--FILE--
<?php
function textValue(string $value, array &$events): string { $events[] = $value; return $value; }
function listValue(): array { return ['a', 'b']; }
function &referenceText(): string { static $values = ['ref']; return $values[0]; }
function &referenceList(): array { static $values = [['r']]; return $values[0]; }
function main(): void
{
    echo strlen(substr('abcdef', 1, 3)), "\n";
    echo implode('-', array_values(['x' => 'a', 'y' => 'b'])), "\n";
    echo count(explode(',', 'a,b,c')), "\n";
    echo implode('|', array_keys(['x' => 1, 'y' => 2])), "\n";
    echo implode('-', listValue()), "\n";
    echo strlen(referenceText()), ':', implode('-', referenceList()), "\n";
    $events = [];
    echo str_contains(textValue('abc', $events), textValue('b', $events)) ? 'yes' : 'no';
    echo ':', json_encode($events), "\n";
    echo bin2hex(substr("a\0bc", 1, 2)), "\n";
    // PHP string declarations do not imply a String ABI in PHPX.
    echo strlen(md5('x')), "\n";
    try {
        echo strlen(substr('abc', 0, -1));
        explode('', 'abc');
    } catch (ValueError $error) {
        echo ":error\n";
    }
}
?>
--EXPECT--
3
a-b
3
x|y
a-b
3:r
yes:["abc","b"]
0062
32
2:error
