--TEST--
Nullsafe coalesce handles changed property layouts, nulls, falsey values and magic reads
--FILE--
<?php
class NullsafeReader {
    public function __isset(string $name): bool {
        echo "isset $name\n";
        return $name === 'child';
    }
    public function __get(string $name): mixed {
        echo "get $name\n";
        return $this;
    }
}
function readField(mixed $row): mixed {
    return $row?->child?->value ?? 7;
}
function main(): void {
    $row = new stdClass();
    $row->child = new stdClass();
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $row->child->value = $i;
        $sum += $row?->child?->value ?? 7;
    }
    echo $sum, "\n";
    var_dump(readField($row));
    $row->child = (object) ['other' => 1, 'value' => false];
    var_dump(readField($row));
    $row->child = null;
    var_dump(readField($row));
    var_dump(readField(null));
    var_dump(readField(new NullsafeReader()));
}
?>
--EXPECT--
3
int(2)
bool(false)
int(7)
int(7)
isset child
get child
isset value
int(7)
