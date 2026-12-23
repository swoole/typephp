--TEST--
Class relation caches handle identity, aliases, missing names, visibility and string autoload
--FILE--
<?php
interface NamedRecord { public function name(): string; }
class ParentRecord implements NamedRecord {
    public function name(): string { return 'parent'; }
    protected function hidden(): void {}
}
class ChildRecord extends ParentRecord {
    public function extra(): void {}
}
class OtherRecord {
    public function one(): void {}
    public function two(): void {}
}

function main(): void {
    $input = [new ParentRecord(), new ChildRecord(), new OtherRecord(), new ChildRecord()];
    $names = ['ParentRecord', 'ParentRecord', 'ChildRecord', 'NamedRecord'];
    for ($i = 0; $i < 4; ++$i) {
        $record = $input[$i];
        $target = (string) $names[$i];
        echo (int) is_subclass_of($record, $target), '/', (int) is_a($record, $target),
            '/', count(get_class_methods($record)), "\n";
    }
    $child = new ChildRecord();
    for ($j = 0; $j < 3; ++$j) {
        $alias = $j === 2 ? 'parentrecord' : 'ParentAlias';
        var_dump(is_subclass_of($child, $alias));
        if ($j === 0) {
            class_alias(ParentRecord::class, 'ParentAlias');
        }
    }
    spl_autoload_register(function (string $name): void {
        echo 'load ', $name, "\n";
        class_alias(ChildRecord::class, $name);
    });
    $class = std::any('LoadedChild');
    $base = 'ParentRecord';
    for ($k = 0; $k < 2; ++$k) {
        var_dump(is_subclass_of($class, $base));
    }
}
?>
--EXPECT--
0/1/1
1/1/2
0/0/2
1/1/2
bool(false)
bool(true)
bool(true)
load LoadedChild
bool(true)
bool(true)
