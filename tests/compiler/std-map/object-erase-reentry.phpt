--TEST--
Object Map publishes the relocated entry before a destructor can reenter the table
--FILE--
<?php
class IndexedRow {
    public static std::map<string, IndexedRow> $rows;
    public function __construct(public int $id) {}
    public function __destruct() {
        if ($this->id === 1) {
            var_dump(count(self::$rows), isset(self::$rows['first']), self::$rows['last']->id);
            self::$rows->reserve(1024);
            self::$rows['added'] = new IndexedRow(3);
        }
    }
}
function populate(array $data): void {
    IndexedRow::$rows['first'] = $data[0];
    IndexedRow::$rows['last'] = $data['key'];
}
function main(): void {
    populate([new IndexedRow(1), 'key' => new IndexedRow(2)]);
    // The Map now holds the only reference to each row.
    unset(IndexedRow::$rows['first']);
    var_dump(count(IndexedRow::$rows), IndexedRow::$rows['last']->id, IndexedRow::$rows['added']->id);
    IndexedRow::$rows->clear();
}
?>
--EXPECT--
int(1)
bool(false)
int(2)
int(2)
int(2)
int(3)
