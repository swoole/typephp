--TEST--
Captured lookup callbacks preserve keys and replay typed callbacks on late guard misses
--FILE--
<?php
class ProjectItem {
    public int $value = -17;
}
class OtherProjectItem extends ProjectItem {}

function main(): void {
    $list = [new ProjectItem(), new ProjectItem()];
    $data = ['a' => 1, 5 => 2, 'n' => 6];
    for ($i = 0; $i < 3; ++$i) {
        $key = $i ? '5' : 'absent';
        $selected = array_filter($data, function (int $v) use ($data, $key): bool {
            return $v > ($data[$key] ?? 1);
        });
        $scaled = array_map(fn(int $v): int => $v * ($data[$key] ?? 2), $data);
        $labels = array_map(function (ProjectItem $item): string {
            return 'id:' . $item->value;
        }, $list);
        var_dump($selected, $scaled, $labels);
        $list[1] = new OtherProjectItem();
        $list[1]->value = $i;
        $data[5] = '2';
        $data['n'] = '6';
    }
}
?>
--EXPECT--
array(2) {
  [5]=>
  int(2)
  ["n"]=>
  int(6)
}
array(3) {
  ["a"]=>
  int(2)
  [5]=>
  int(4)
  ["n"]=>
  int(12)
}
array(2) {
  [0]=>
  string(6) "id:-17"
  [1]=>
  string(6) "id:-17"
}
array(1) {
  ["n"]=>
  string(1) "6"
}
array(3) {
  ["a"]=>
  int(2)
  [5]=>
  int(4)
  ["n"]=>
  int(12)
}
array(2) {
  [0]=>
  string(6) "id:-17"
  [1]=>
  string(4) "id:0"
}
array(1) {
  ["n"]=>
  string(1) "6"
}
array(3) {
  ["a"]=>
  int(2)
  [5]=>
  int(4)
  ["n"]=>
  int(12)
}
array(2) {
  [0]=>
  string(6) "id:-17"
  [1]=>
  string(4) "id:1"
}
