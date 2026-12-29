--TEST--
String consumers, array maps and splices preserve conversions, binary data, keys and cursors
--FILE--
<?php
class SourceCell {
    public array $data = ['a' => 1, 'b' => -22];
}
class CellChild extends SourceCell {}
function main(): void
{
    $cell = new SourceCell();
    $cells = [$cell, new SourceCell()];
    $map = ['a' => 3, 'b' => '01'];
    $text = "abc\0abc";
    $needles = ["\0", 'bc', '', 'no'];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $key = ($i & 1) ? 'b' : 'a';
        $cell->data[$key] = $i;
        $values = array_map(function (SourceCell $c) use ($key): int {
            return $c->data[$key] ?? 5;
        }, $cells);
        $sum += $values[1];
        $sum += strlen(implode("|\0", $cell->data ?? []));
        $sum += strlen(implode('--', [$map[$key] ?? 2, 0, 11]));
        $sum += strlen(sprintf('%2$d%% %1$d', $i, $i - 10));
        $sum += count($cell->data ?? []) > 1 ? 1 : 0;
        $a = strpos($text, $needles[$i]);
        $b = strrpos($text, $needles[$i]);
        echo json_encode([$a, $b, array_keys($cell->data ?? [])]), "\n";
        if ($i === 1) { $cells[1] = new CellChild(); }
    }
    $table = [9 => 'a', 'k' => 'b'];
    for ($j = 0; $j < 2; $j++) {
        next($table);
        $removed = array_splice($table, 8, 1);
        echo json_encode([$table, $removed, current($table)]), "\n";
    }
    echo $sum, "\n";
}
?>
--EXPECT--
[3,3,["a","b"]]
[1,5,["a","b"]]
[0,7,["a","b"]]
[false,false,["a","b"]]
[{"0":"a","k":"b"},[],"a"]
[{"0":"a","k":"b"},[],"a"]
35
