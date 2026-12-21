--TEST--
Literal defaults preserve BP_VAR_IS for magic properties, ArrayAccess and reentrant conversions
--FILE--
<?php
declare(strict_types=1);

final class LiteralDefaults implements ArrayAccess {
    public string $trace = '';
    public mixed $value;
    public function __isset(string $name): bool {
        $this->trace .= 'I';
        return $name !== 'absent';
    }
    public function __get(string $name): mixed {
        $this->trace .= 'G';
        if ($name === 'bad') { throw new RuntimeException('getter'); }
        return $this->value;
    }
    public function offsetExists(mixed $key): bool {
        $this->trace .= 'E';
        return $key !== 0;
    }
    public function offsetGet(mixed $key): mixed {
        $this->trace .= 'R';
        if ($key === 'bad') { throw new RuntimeException('offset'); }
        return $this->value;
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class ReplacingDefault {
    public function __construct(public LiteralDefaults $owner) {}
    public function __toString(): string {
        $this->owner->value = 'after';
        return 'before';
    }
}

function probeDefaults(mixed $row): void {
    $out = [];
    $out[] = $row->absent ?? [];
    $out[] = $row[0] ?? 7;
    $out[] = is_null($row->absent ?? null);
    $out[] = is_null($row[0] ?? null);
    $out[] = is_string($row->key ?? null);
    $out[] = is_numeric($row['key'] ?? null);
    $out[] = $row->key ?? 'none';
    $out[] = $row[1] ?? false;
    if ($row->key ?? true) { $out[] = 'enabled'; }
    if (!($row[1] ?? false)) { $out[] = 'disabled'; }
    try { var_dump(is_string($row->bad ?? null)); }
    catch (RuntimeException $e) { $out[] = $e->getMessage(); }
    try { var_dump($row['bad'] ?? []); }
    catch (RuntimeException $e) { $out[] = $e->getMessage(); }
    echo json_encode($out), ' ', $row->trace, "\n";
}

function convertDefault(mixed $row): void {
    $saved = (string) ($row->value ?? '');
    echo $saved, ' ', $row->value, "\n";
}

function main(): void {
    $source = new LiteralDefaults();
    foreach ([null, false, '0', '123'] as $value) {
        $source->value = $value;
        $source->trace = '';
        probeDefaults($source);
    }
    $source->value = new ReplacingDefault($source);
    convertDefault($source);
}
?>
--EXPECT--
[[],7,true,true,false,false,"none",false,"enabled","disabled","getter","offset"] IEIEIGERIGERIGERIGER
[[],7,true,true,false,false,false,false,"disabled","getter","offset"] IEIEIGERIGERIGERIGER
[[],7,true,true,true,true,"0","0","disabled","getter","offset"] IEIEIGERIGERIGERIGER
[[],7,true,true,true,true,"123","123","enabled","getter","offset"] IEIEIGERIGERIGERIGER
before after
