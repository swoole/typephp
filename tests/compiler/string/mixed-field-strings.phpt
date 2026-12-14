--TEST--
Field comparisons and string assembly preserve conversions, references, and getter order
--FILE--
<?php
declare(strict_types=1);
final class StringPart {
    public function __toString(): string {
        echo "cast ";
        return 'item';
    }
}
final class StringFields {
    public function __get(string $name): mixed {
        echo $name, ' ';
        if ($name === 'error') { throw new Exception('stop'); }
        if ($name === 'type') { return new StringPart(); }
        return " A\0B ";
    }
}
function fields(array $values, string $text): void {
    $initial = $text;
    $out = [];
    foreach ($values as $v) {
        echo (int)($v->type === 'item'), (int)($v->type == 'item'), (int)($v->type != '1'), "\n";
        $out[] = $v->type . ':' . $v->name;
        $out[] = "{$v->type}:{$v->name}";
        $text .= '<' . $v->name . '>';
        try {
            echo bin2hex(trim($v->name)), ' ', bin2hex(strtolower($v->name)), ' ', (int)str_contains($v->name, "\0"), "\n";
        } catch (TypeError $error) { echo "invalid name\n"; }
    }
    echo bin2hex(implode('|', $out)), ' ', bin2hex($text), ' ', $initial, "\n";
}
function originalName(): mixed { return 'Old'; }
function main(): void {
    $shared = 'before';
    fields([(object)['type'=>'01', 'name'=>$shared], (object)['type'=>true, 'name'=>7], new StringFields()], $shared);
    $name = originalName();
    $rows = [['type'=>'01', 'name'=>&$name], ['type'=>'item', 'name'=>false], ['type'=>true, 'name'=>42]];
    $name = 'New';
    $text = '';
    foreach ($rows as $row) {
        echo (int)($row['type'] == 'item'), (int)($row['type'] == '1'), ' ';
        try { echo strlen($row['name']), "\n"; } catch (TypeError $error) { echo "invalid name\n"; }
        $text .= "[{$row['type']}:{$row['name']}]";
        echo $row['type'] . ':' . $row['name'], "\n";
    }
    echo $text, "\n";
    foreach ([new StringFields()] as $v) {
        try { $text .= $v->error . '-' . $v->name; } catch (Exception $e) { echo $e->getMessage(), "\n"; }
    }
}
?>
--EXPECT--
000
6265666f7265 6265666f7265 0
010
invalid name
type 0type cast 1type cast 1
type cast name type cast name name name 410042 name 2061006220 name 1
30313a6265666f72657c30313a6265666f72657c313a377c313a377c6974656d3a20410042207c6974656d3a2041004220 6265666f72653c6265666f72653e3c373e3c20410042203e before
01 3
01:New
10 invalid name
item:
11 invalid name
1:42
[01:New][item:][1:42]
error stop
