--TEST--
Property probes check the receiver, COW and reference cells on each update
--FILE--
<?php
declare(strict_types=1);
class UpdateLeaf
{
    public int $n = 3;
}
class UpdateOwner
{
    public int $n = 2;
    public array $items = [0 => 1, 1 => null, '01' => 4];
    public UpdateLeaf $child;
    public function __construct()
    {
        $this->child = new UpdateLeaf();
    }
}
function main(): void
{
    $owner = new UpdateOwner();
    $saved = $owner->items;
    $sum = 0;
    for ($i = 0; $i < 6; ++$i) {
        $k = $i & 3;
        $sum += isset($owner->items[$k]) ? $owner->items[$k] : 7;
        $owner->items[$k] = ($owner->items[$k] ?? 10) + 1;
        $sum += $owner?->child?->n ?? 9;
        $sum += $owner->n + $owner->child->n;
        if ($i === 2) {
            $owner->child = new UpdateLeaf();
            $owner->child->n = 10;
        }
    }
    $external = std::any(7);
    $owner->items[1] = &$external;
    for ($i = 0; $i < 4; ++$i) {
        $key = ($i & 1) ? '1' : '01';
        $owner->items[$key] = ($owner->items[$key] ?? 0) - 1;
        $sum += isset($owner->items[$key]) ? $owner->items[$key] : 7;
    }
    echo json_encode([$sum, $saved, $owner->items, $external]), "\n";
}
?>
--EXPECT--
[141,{"0":1,"1":null,"01":4},{"0":3,"1":5,"01":2,"2":11,"3":11},5]
