--TEST--
Counting object variables respects property visibility, getters and dynamic properties
--FILE--
<?php
class CountFields {
    public int $id = 1;
    public ?string $name = null;
    public static int $shared = 3;
}
class MoreFields extends CountFields {
    private int $hidden = 2;
    protected int $internal = 4;
    public int $extra = 3;
}
class FieldGetter {
    public int $id = 5;
    public int $computed {
        get {
            echo "getter\n";
            return $this->id + 1;
        }
    }
}
function fieldCount(mixed $record): int {
    return count(get_object_vars($record));
}
function main(): void {
    $plain = new CountFields();
    echo fieldCount($plain), "\n";
    $vars = get_object_vars($plain);
    echo fieldCount($plain), "\n";
    echo fieldCount(new MoreFields()), "\n";
    echo fieldCount(new FieldGetter()), "\n";
    $dynamic = new stdClass();
    $dynamic->value = 1;
    echo fieldCount($dynamic), "\n";
    unset($dynamic->value);
    echo fieldCount($dynamic), "\n";
}
?>
--EXPECT--
2
2
3
getter
2
1
0
