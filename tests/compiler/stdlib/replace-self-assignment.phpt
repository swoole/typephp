--TEST--
Equal-width replacement preserves assignment results, string keys and shared values
--FILE--
<?php
declare(strict_types=1);

function replaceBytes(string $search, string $replacement): string {
    $text = str_repeat('ab', 3);
    return $text = str_replace($search, $replacement, $text);
}

function replaceMethod(string $text): string {
    $text = $text->replace('AAA', 'BBB');
    return $text;
}

function replaceMixedValue(mixed $value): mixed {
    $value = str_replace('a', 'A', $value);
    return $value;
}

function main(): void {
    $text = str_repeat('AAA', 2);
    // Populate the cached hash and drop the key's extra ownership before writing.
    $keys = [$text => 1];
    unset($keys);
    $text = str_replace('AAA', 'BBB', $text);
    $lookup = ['BBBBBB' => 'found'];
    echo $text, ' ', $lookup[$text] ?? 'missing', "\n";

    $text = str_repeat('a', 5);
    $text = str_replace('aa', 'ba', $text);
    echo $text, "\n";
    $text = str_repeat("a\0", 3);
    $text = str_replace("a\0", "\0b", $text);
    echo bin2hex($text), "\n";

    $text = str_repeat('AAA', 2);
    $copy = $text;
    $text = str_replace('A', 'C', $text);
    echo $copy, ' ', $text, ' ', replaceMethod($copy), ' ', $copy, "\n";
    echo replaceMethod(str_repeat('AAA', 3)), ' ', replaceMethod('AAA'), ' ', 'AAA', "\n";

    echo replaceBytes('ab', 'ba'), ' ', replaceBytes('z', 'y'), ' ', replaceBytes('', ''), "\n";
    echo replaceBytes('ab', 'x'), ' ', replaceBytes('a', 'xyz'), ' ', replaceBytes('b', ''), "\n";
    $count = 0;
    $text = str_replace('C', 'd', $text, $count);
    echo $text, ' ', $count, "\n";
    $whole = str_repeat('ab', 2);
    $whole = str_replace($whole, 'wxyz', $whole);
    $alias =& $whole;
    $alias = str_replace('xy', '12', $alias);
    echo $whole, ' ', $alias, "\n";
    echo json_encode(replaceMixedValue(['k' => 'aaa', 'v' => 'abc'])), "\n";
}
?>
--EXPECT--
BBBBBB found
babaa
006200620062
AAAAAA CCCCCC BBBBBB AAAAAA
BBBBBBBBB BBB AAA
bababa ababab ababab
xxx xyzbxyzbxyzb aaa
dddddd 6
w12z w12z
{"k":"AAA","v":"Abc"}
