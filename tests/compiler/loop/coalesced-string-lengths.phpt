--TEST--
Substring and case conversion lengths preserve binary strings, defaults and slice bounds
--FILE--
<?php
function main(): void {
    $data = ['x' => "a\0bCd", 'empty' => '', 'null' => null];
    $keys = ['x', 'empty', 'null', 'missing'];
    for ($i = 0; $i < 4; $i++) {
        $k = (string)$keys[$i];
        $start = $i - 2;
        $a = strlen(substr($data[$k] ?? 'ABCd', $start, -1));
        $b = strlen(substr($data[$k] ?? 'ABCd', $i & 3, 2));
        $c = strlen(strtolower($data[$k] ?? 'ABCd'));
        $d = strlen(strtoupper($data[$k] ?? 'ABCd'));
        echo json_encode([$a, $b, $c, $d]), "\n";
    }
}
?>
--EXPECT--
[1,2,5,5]
[0,0,0,0]
[3,2,4,4]
[2,1,4,4]
