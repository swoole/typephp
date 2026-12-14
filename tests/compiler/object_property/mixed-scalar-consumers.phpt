--TEST--
Scalar property consumers preserve property hooks, magic reads, exceptions and visibility
--FILE--
<?php
final class ReadHook {
    public string $name { get { echo "H"; return "a\0b"; } }
    public int $count = 21;
    public bool $visible = true;
}
final class ReadMagic {
    public function __construct(private bool $fail) {}
    public function __get(string $key): mixed {
        echo $key, ".";
        if ($this->fail) { throw new Exception("caught"); }
        return $key === 'name' ? 'name' : '3';
    }
}
function main(): void {
    $items = [new ReadHook(), new ReadMagic(false), new ReadMagic(true),
        (object)['visible'=>false], (object)['visible'=>1, 'count'=>7, 'name'=>'ab'], new ReadHook()];
    foreach ($items as $item) {
        try {
            if ($item->visible) {
                echo (int)$item->count, ':', strlen($item->name);
            }
        } catch (Exception $error) { echo $error->getMessage(); }
        echo "\n";
    }
}
?>
--EXPECT--
21:H3
visible.count.3:name.4
visible.caught

7:2
21:H3
