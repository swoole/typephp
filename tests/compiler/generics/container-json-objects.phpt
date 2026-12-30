--TEST--
Std jsonEncode traverses declared object fields and distinguishes aliases from cycles
--FILE--
<?php
class ParentRecord {
    public int $id = 7;
    private int $hidden = 99;
}
final class Order extends ParentRecord {
    public static int $counter = 42;
    public string $label = 'initial';
    public ?string $note = null;
    public std::vector<int> $items;
}
final class Batch {
    public std::vector<Order> $orders;
}
#[Native]
class Tree {
    public uint16 $id = 1;
    public std::vector<Tree> $children;
}
function main(): void {
    $order = new Order();
    unset($order->label); // TypePHP resets a typed string to its default value.
    $order->items = std::vector<int>([3, 5]);
    $batch = new Batch();
    $batch->orders = std::vector<Order>([$order, $order]);
    $batches = std::orderedMap<string, Batch>(['batch' => $batch]);
    echo $batches->jsonEncode(), "\n";
    echo $order->items->jsonEncode(), "\n";
    $root = new Tree();
    $trees = std::vector<Tree>([$root]);
    echo $trees->jsonEncode(), "\n";
    $root->children[] = $root;
    try { $trees->jsonEncode(JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getCode(), "\n"; }
    echo $trees->jsonEncode(JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
    echo json_last_error(), "\n";
    $root->children->clear();
    echo $trees->jsonEncode(), "\n";
}
?>
--EXPECT--
{"batch":{"orders":[{"id":7,"label":"initial","note":null,"items":[3,5]},{"id":7,"label":"initial","note":null,"items":[3,5]}]}}
[3,5]
[{"id":1,"children":[]}]
6
[{"id":1,"children":[null]}]
6
[{"id":1,"children":[]}]
