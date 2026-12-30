--TEST--
Borrowed string transforms preserve ranges, unequal mappings, binary strings and defaults
--FILE--
<?php
class TextSource {
    public string $text = '.a:b..';
}

function main(): void {
    $o = new TextSource();
    $s = ".aa\0:b..";
    $sets = ['.', 'a..z', ".\0", ''];
    $seps = [':', 'aa', "\0", '.'];
    $rows = ['valid' => "a\0b:c"];
    $maps = [['a' => 'b'], ['aa' => 'b'], ['.' => 'a', 'a' => 'z'], [0 => 'abc']];
    for ($i = 0; $i < 4; $i++) {
        $a = strlen(trim($s, $sets[$i]));
        $b = strlen(ltrim($s, $sets[$i]));
        $c = strlen(rtrim($s, $sets[$i]));
        $d = strlen(str_replace($seps[$i], $sets[$i], $s));
        $e = strlen(strtr($s, $maps[$i]));
        $key = ($i & 1) ? 'valid' : 'missing';
        $parts = explode($seps[$i], $rows[$key] ?? 'a:b:c');
        $fields = explode($seps[$i], $o->text, 2);
        echo json_encode([$a, $b, $c, $d, $e, $parts, $fields]), "\n";
    }
}
?>
--EXPECT--
[5,7,6,8,8,["a","b","c"],[".a","b.."]]
[8,8,8,10,7,["a\u0000b:c"],[".a:b.."]]
[5,7,6,9,8,["a:b:c"],[".a:b.."]]
[8,8,8,5,8,["a\u0000b:c"],["","a:b.."]]
