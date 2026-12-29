--TEST--
Array guards preserve lazy assignments, nulls, loose switch labels and getter overrides
--FILE--
<?php
class SelectedLeaf {
    public int $value = 4;
    public function next(): ?SelectedLeaf { return null; }
}
class MoreLeaf extends SelectedLeaf {
    public function next(): ?SelectedLeaf { echo "next\n"; return $this; }
}
class SelectionOwner {
    public array $data = ['a' => 2, 'b' => null, 's' => '01', 'zero' => 0];
    public ?int $value = null;
    public ?SelectedLeaf $child = null;
    public static array $table = ['a' => null, 'b' => 8];
    public const PATHS = ['db' => ['primary' => ['port' => 3306]]];
    public const IDS = [2, '3', 4];
    public function leaf(): ?SelectedLeaf { return $this->child; }
}
function visitOwner(SelectionOwner $o): void
{
    $sum = 0;
    $writes = 0;
    $keys = ['a', 'b', 'missing', 's', 'zero', 'missing'];
    for ($i = 0; $i < 6; $i++) {
        $k = (string)$keys[$i];
        switch ($o->data[$k] ?? 0) {
            case 0: $sum += 10; break;
            case 1: $sum += 20;
            default: $sum += 2;
        }
        $sum += isset($o->data[$k]) ? $o->data[$k] : ($o->data[$k] = ++$writes);
        $sum += empty($o->data[$k]) ? 3 : 1;
        $sum += isset($o->data[$k]) ? $o->data['a'] : 8;
        $o->value = ($i & 1) ? $i : null;
        $x = $o->value;
        $sum += $x !== null ? $x : ($o->value ?? 5);
        $sum += array_key_exists($k, SelectionOwner::$table) ? 1 : 0;
        $sum += in_array($i, SelectionOwner::IDS, true) ? 1 : 0;
        $field = ($i & 1) ? 'port' : 'host';
        $sum += strlen((string)(SelectionOwner::PATHS['db']['primary'][$field] ?? 0));
        $sum += $o->leaf()?->next()?->value ?? 9;
    }
    echo json_encode([$sum, $writes, $o->data]), "\n";
}
function main(): void
{
    $owner = new SelectionOwner();
    visitOwner($owner);
    $owner->child = new SelectedLeaf();
    visitOwner($owner);
    $owner->child = new MoreLeaf();
    visitOwner($owner);
}
?>
--EXPECT--
[181,2,{"a":2,"b":1,"s":"01","zero":0,"missing":2}]
[185,0,{"a":2,"b":1,"s":"01","zero":0,"missing":2}]
next
next
next
next
next
next
[155,0,{"a":2,"b":1,"s":"01","zero":0,"missing":2}]
