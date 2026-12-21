--TEST--
Mixed field casts preserve value ownership, offsets and lazy conditions
--FILE--
<?php
declare(strict_types=1);

final class CastSource implements ArrayAccess {
    public int $reads = 0;
    public mixed $value;
    public function __get(string $key): mixed {
        ++$this->reads;
        if ($key === 'bad') { throw new RuntimeException('bad property'); }
        return $this->value;
    }
    public function offsetGet(mixed $key): mixed {
        ++$this->reads;
        if ($key === 2) { throw new RuntimeException('bad offset'); }
        return $this->value;
    }
    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class CastText {
    public function __construct(public CastSource $owner, public bool $fail) {}
    public function __toString(): string {
        $this->owner->value = 'replaced';
        if ($this->fail) { throw new RuntimeException('bad conversion'); }
        return 'converted';
    }
}

function fields(mixed $obj, bool $skip): void {
    $obj->value = '0';
    var_dump(!$obj->flag, $obj->flag && $obj->bad, $skip || $obj[2]);
    var_dump($obj['flag'] ? $obj->bad : 12, $obj->reads);
    $obj->value = '24.5';
    $out = [];
    $out[] = intval($obj->num);
    $out[] = (float) $obj[1];
    $out[] = $obj->value ? 9 : 8;
    $out[] = strval($obj['text']);
    $out[] = boolval($obj->value);
    var_dump($out, $obj->reads);
    try { var_dump((float) $obj->bad); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    try { var_dump(!$obj[2]); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo $obj->reads, "\n";
    $obj->value = new CastText($obj, false);
    $saved = (string) $obj->value;
    var_dump($saved, $obj->value);
    $obj->value = new CastText($obj, true);
    try { var_dump(strval($obj['text'])); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo $obj->value, "\n";
}

function offsets(mixed $row, int $i, string $key): void {
    var_dump((int) $row[$i], floatval($row[$key]), (bool) $row[0], (string) $row['1']);
}

function referenceFields(mixed $value): void {
    $row = ['v' => &$value];
    $saved = (string) $row['v'];
    $value = '0';
    var_dump($saved, (int) $row['v'], !$row['v'], $row['v'] ?: 'default');
}

function main(): void {
    fields(new CastSource(), true);
    offsets([false, 3.5, '12.5'], 1, '2');
    offsets('078', 1, '2');
    referenceFields('original');
    foreach ([null, false, true, 0, -2, 0.0, 0.5, '', '0', "\0", 'no', [], [null]] as $v) {
        $rows = [['v' => $v]];
        foreach ($rows as $row) {
            if ($row['v']) { echo 'T'; }
            else { echo 'F'; }
        }
    }
    echo "\n";
}
?>
--EXPECT--
bool(true)
bool(false)
bool(true)
int(12)
int(3)
array(5) {
  [0]=>
  int(24)
  [1]=>
  float(24.5)
  [2]=>
  int(9)
  [3]=>
  string(4) "24.5"
  [4]=>
  bool(true)
}
int(6)
bad property
bad offset
8
string(9) "converted"
string(8) "replaced"
bad conversion
replaced
int(3)
float(12.5)
bool(false)
string(3) "3.5"
int(7)
float(8)
bool(false)
string(1) "7"
string(8) "original"
int(0)
bool(true)
string(7) "default"
FFTFTFTFFTTFT
