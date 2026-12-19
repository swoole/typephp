--TEST--
Map property operands handle subclasses, missing keys, and reentrant getters
--FILE--
<?php
class MapRow {
    public function __construct(public int $value) {}
}
class ReentrantRow extends MapRow {
    public static std::map<string, MapRow> $rows;
    public int $marker = 30;
    public int $value {
        get {
            unset(self::$rows['other']);
            self::$rows->reserve(4096);
            return $this->marker;
        }
        set => $value;
    }
}
function readRows(std::map<string, MapRow> $rows, array $keys): int {
    $sum = 0;
    foreach ($keys as $key) {
        $sum += $rows[(string)$key]->value;
    }
    return $sum;
}
function main(): void {
    $rows = std::map<string, MapRow>();
    $rows['first'] = new MapRow(3);
    $rows['other'] = new ReentrantRow(5);
    ReentrantRow::$rows = $rows;
    var_dump(readRows($rows, ['first', 'first']));
    var_dump(readRows($rows, ['first', 'other', 'first']));
    var_dump(count($rows));
    try {
        readRows($rows, ['missing']);
    } catch (Error $e) {
        echo "missing\n";
    }
}
?>
--EXPECT--
int(6)
int(36)
int(1)
missing
