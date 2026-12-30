--TEST--
Indexed string reads and writes preserve binary strings, defaults and falsey suffixes
--FILE--
<?php
class TextBranch {
    public array $items = [];
    public array $data = ['a' => 'hello', 'z' => null];
    public string $text = "x\0y0";
}
function main(): void {
    $o = new TextBranch();
    $o->items = [new TextBranch(), new TextBranch()];
    $needles = ["\0", '0', '', 'xy'];
    $sum = 0;
    $copy = $o->items[0]->data;
    for ($i = 0; $i < 8; $i++) {
        $k = ($i & 1) ? 'z' : 'a';
        $o->items[$i & 1]->text = 'abc:' . ($i & 3);
        $o->items[$i & 1]->data['a'] = 'v' . ($i & 7);
        $sum += strlen($o->items[$i & 1]->data[$k] ?? 'fallback');
        $sum += strlen(sprintf('%s:%d', $o->items[$i & 1]->data[$k] ?? 'missing', $i & 3));
        $sum += strlen(strstr($o->text, $needles[$i & 3]) ?: 'miss');
        $sum += strlen(substr_replace($o->text, 'XY', $i & 7, 2));
        $sum += str_contains($o->text, $needles[$i & 3]) ? 1 : 0;
        $sum += str_ends_with($o->text, $needles[$i & 3]) ? 1 : 0;
        echo $sum, "\n";
    }
    echo json_encode([$copy, $o->items[0]->data, $o->items[1]->text]), "\n";
}
?>
--EXPECT--
14
41
57
83
99
128
146
173
[{"a":"hello","z":null},{"a":"v6","z":null},"abc:3"]
