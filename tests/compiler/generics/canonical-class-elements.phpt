--TEST--
Generic class identity is independent of spelling and import aliases
--FILE--
<?php
namespace Model {
    class Item { public int $id = 3; }
}
namespace {
    use Model\Item as Entry;
    function check(std::vector<Entry> $v, std::list<Entry> $ids): void {
        var_dump($v[0]->id, $ids[0]->id);
    }
    function recover(mixed $box): void {
        $v = $box->toStdVector<model\ITEM>();
        var_dump($v[0]->id);
    }
    function main(): void {
        $v = std::vector<MODEL\Item>();
        $ids = std::list<model\item>();
        $item = new Entry();
        $v[] = $item;
        $ids[] = $item;
        check($v, $ids);
        recover($v);
    }
}
?>
--EXPECT--
int(3)
int(3)
int(3)
