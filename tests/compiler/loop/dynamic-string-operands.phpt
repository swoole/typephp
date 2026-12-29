--TEST--
Array operands keep negative offsets, empty needles, binary replacements and lazy integer defaults
--FILE--
<?php
function main(): void {
    $text = "ab\0cd";
    $parts = ["\0", 'cd', '', 'x'];
    $positions = [0, -2, 5, -5];
    $data = ['a' => 3, 'b' => 0, 'y' => 8];
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $start = (int) $positions[$i];
        $p = strpos($text, $parts[$i & 3], $start);
        $s = substr_replace($text, $parts[$i & 3], $start, -1);
        $key = $i & 1 ? 'a' : 'b';
        $sum += ($data[$key] ?? 0) ?: (($data['y'] ?? 0) + ($i & 3));
        $label = sprintf('%d:%s:%d', $i & 7, 'val', $i ^ 1);
        var_dump($p, bin2hex($s), $label);
    }
    var_dump($sum);
    for ($i = 0; $i < 2; ++$i) {
        try {
            var_dump(strpos($text, $parts[$i], $i + 6));
        } catch (ValueError $e) {
            echo "bad offset\n";
        }
    }
}
?>
--EXPECT--
int(2)
string(4) "0064"
string(7) "0:val:1"
int(3)
string(12) "616200636464"
string(7) "1:val:0"
int(5)
string(10) "6162006364"
string(7) "2:val:3"
bool(false)
string(4) "7864"
string(7) "3:val:2"
int(24)
bad offset
bad offset
