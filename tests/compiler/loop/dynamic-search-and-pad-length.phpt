--TEST--
Dynamic suffix searches and padded lengths handle binary strings and invalid needles
--FILE--
<?php
function main(): void {
    $s = "foo\0barbaz";
    $keys = ['', 'ba', 'az', 'barx', 'z', 'not found', "\0", 'foo'];
    $words = ['a' => 'ababab', 'b' => null];
    for ($i = 0; $i < 8; ++$i) {
        echo json_encode([strstr($s, $keys[$i]), strrchr($s, $keys[$i])]), "\n";
        $key = ($i & 1) ? 'a' : 'b';
        if ($i) {
            echo substr_count($words[$key] ?? 'baz', $keys[$i]), "\n";
        }
    }
    try {
        echo substr_count($words['a'] ?? 'abc', $keys[0]), "\n";
    } catch (ValueError $e) {
        echo "empty needle\n";
    }
    $data = ['a' => -123456, 'b' => 0, 'c' => 'abcdef', 'd' => false];
    foreach (['a', 'b', 'c', 'd', 'e'] as $k) {
        echo strlen(str_pad((string) ($data[$k] ?? 13579), 4, 'ab', STR_PAD_LEFT)), "\n";
    }
}
?>
--EXPECT--
["foo\u0000barbaz","\u0000barbaz"]
["barbaz","baz"]
2
["az","az"]
1
[false,"baz"]
0
["z","z"]
1
[false,false]
0
["\u0000barbaz","\u0000barbaz"]
0
["foo\u0000barbaz","foo\u0000barbaz"]
0
empty needle
7
4
6
4
5
