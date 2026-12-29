--TEST--
Property lookup and mutation guard the receiver, null child, alternate fields and coalesced arrays
--FILE--
<?php
class LookupChild {
    public array $fields = ['a' => 10, 'b' => null];
}
class LookupParent {
    public array $data = ['a' => 2, 'b' => null];
    public array $other = ['a' => 20];
    public ?LookupChild $child = null;
    public function find(string $key): int {
        return $this->child?->fields[$key] ?? 4;
    }
    public function update(string $key, int $delta): void {
        $this->data[$key] = ($this->data[$key] ?? 2) + $delta;
    }
    public function copyFromOther(string $key, int $delta): void {
        $this->data[$key] = ($this->other[$key] ?? 7) + $delta;
    }
}
class OverrideLookup extends LookupParent {
    public function find(string $key): int {
        return 123;
    }
}
function readLookup(LookupParent $obj): int {
    $sum = 0;
    for ($i = 0; $i < 2; $i++) {
        $key = $i ? 'a' : 'b';
        $sum += $obj->find($key);
    }
    return $sum;
}
function main(): void {
    $obj = new LookupParent();
    $saved = $obj->data;
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $key = $i & 1 ? 'b' : 'a';
        $sum += $obj->find($key);
        $sum += array_key_exists($key, $obj->data ?? []) ? 1 : 0;
        $sum += in_array($i & 3, $obj->data ?? [], true) ? 1 : 0;
        $obj->update($key, $i & 3);
        $obj->copyFromOther($key, $i);
        $obj->child = new LookupChild();
    }
    var_dump($sum, $obj->data, $saved, readLookup($obj), readLookup(new OverrideLookup()));
}
?>
--EXPECT--
int(26)
array(2) {
  ["a"]=>
  int(22)
  ["b"]=>
  int(10)
}
array(2) {
  ["a"]=>
  int(2)
  ["b"]=>
  NULL
}
int(14)
int(246)
