--TEST--
Property indexes validate dynamic offsets after layout changes and snapshot keys before a getter
--FILE--
<?php
final class MutatingRow {
    public int $id = 7;
    public string $name { get { $this->id = 99; return 'changed'; } }
}
final class IndexMap {
    private array $map = [];
    public function group(array $items): array {
        $i = 1;
        foreach ($items as $row) {
            $this->map[$row->id] = $i++;
            $this->map[] = $row->name;
        }
        return $this->map;
    }
}
function indexValues(array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $out[$row->id] = $row->name;
    }
    return $out;
}
function main(): void {
    $changed = (object)['id'=>11, 'name'=>'remove', 'other'=>'wrong'];
    unset($changed->name);
    $changed->name = 'last';
    $rows = [(object)['id'=>0, 'name'=>'a'], (object)['name'=>'b', 'id'=>1],
        (object)['other'=>4, 'name'=>'c', 'id'=>2], $changed, new MutatingRow(),
        (object)['name'=>'end', 'id'=>'01']];
    echo json_encode(indexValues($rows)), "\n";
    echo json_encode((new IndexMap())->group($rows)), "\n";
}
?>
--EXPECT--
{"0":"a","1":"b","2":"c","11":"last","7":"changed","01":"end"}
{"0":1,"1":2,"2":3,"3":"c","11":4,"12":"last","99":5,"100":"changed","01":6,"101":"end"}
