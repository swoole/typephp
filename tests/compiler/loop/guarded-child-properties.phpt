--TEST--
Property chains respect virtual getters, array property separation and canonical keys
--FILE--
<?php
class GuardLeaf
{
    public int $value = 2;
}
class GuardOwner
{
    public GuardLeaf $leaf;
    public int $number;
    public array $items = ['01'=>4, 1=>null];
    public function __construct(int $a = 1, int $b = 2)
    {
        $this->number = $a + $b;
        $this->leaf = new GuardLeaf();
    }
    public function leaf(): GuardLeaf { return $this->leaf; }
}
class OtherOwner extends GuardOwner
{
    public int $visits = 0;
    public function leaf(): GuardLeaf
    {
        ++$this->visits;
        return $this->leaf;
    }
}
function visitOwner(GuardOwner $owner): void
{
    $sum = 0;
    $saved = $owner->items;
    for ($i = 0; $i < 3; $i++) {
        $owner->leaf->value = $i;
        $sum += $owner->leaf->value;
        $owner->leaf()->value = $i + 2;
        $sum += $owner->leaf()->value;
        $key = $i === 0 ? '01' : '1';
        $owner->items[$key] ??= 8;
        $sum += count($owner->items);
        $sum += $owner->items[$key];
        unset($owner->items[$key]);
        $owner->items[$key] = $i;
    }
    echo $owner->number, '/', $sum, ' ', json_encode([$saved, $owner->items]), "\n";
}
function main(): void
{
    visitOwner(new GuardOwner());
    visitOwner(new GuardOwner(4));
    $child = new OtherOwner(1, 8);
    visitOwner($child);
    echo $child->visits, "\n";
}
?>
--EXPECT--
3/31 [{"01":4,"1":null},{"01":0,"1":2}]
6/31 [{"01":4,"1":null},{"01":0,"1":2}]
9/31 [{"01":4,"1":null},{"01":0,"1":2}]
6
