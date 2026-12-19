--TEST--
Object Map indexes array elements, checks class contracts and keeps keys valid after compaction
--FILE--
<?php
class Row {
    public function __construct(public int $id) {}
}
class ChildRow extends Row {}
function indexRows(array $ids, array $objects): std::map<string, Row> {
    $index = std::map<string, Row>();
    foreach ($ids as $i => $key) {
        $index[(string)$key] = $objects[$i];
    }
    return $index;
}
function takeOne(array $source, mixed $key): int {
    $index = std::map<int, Row>();
    $index[0] = $source[$key];
    return $index[0]->id;
}
function main(): void {
    $a = new Row(11);
    $b = new ChildRow(21);
    $ids = ['a', 'old', 'b', 'a'];
    unset($ids[1]);
    $ref = std::any($b);
    $rows = [$a, $b, &$ref, new Row(33)];
    $index = indexRows($ids, $rows);
    var_dump(count($index), $index['a']->id, $index['b']->id);
    $ref = new Row(55);
    $b->id = 31;
    var_dump($index['b']->id);
    var_dump(takeOne($rows, '0'), takeOne(['k' => $b], 'k'));
    foreach ([[], [42], [new stdClass()]] as $invalid) {
        try {
            takeOne($invalid, 0);
        } catch (TypeError $e) {
            echo "type error\n";
        }
    }
    $m = std::map<string, Row>();
    for ($i = 0; $i < 1024; ++$i) {
        $m['id:' . $i] = new Row($i);
    }
    for ($i = 0; $i < 1024; $i += 3) {
        unset($m['id:' . $i]);
    }
    $m->reserve(4096);
    for ($i = 0; $i < 1024; $i += 3) {
        $m['id:' . $i] = new Row($i);
    }
    $copy = std::map<string, Row>($m);
    $m->clear();
    $sum = 0;
    foreach ($copy as $key => $row) {
        if ($copy[$key] !== $row || $key !== 'id:' . $row->id) {
            echo "wrong entry\n";
        }
        $sum += $row->id;
    }
    var_dump(count($copy), $sum);
}
?>
--EXPECT--
int(2)
int(33)
int(21)
int(31)
int(11)
int(31)
type error
type error
type error
int(1024)
int(523776)
