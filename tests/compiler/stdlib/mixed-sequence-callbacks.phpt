--TEST--
Mixed sequence operations preserve callback order, coalescing and array snapshots
--FILE--
<?php
declare(strict_types=1);

final class OptionalFields implements ArrayAccess {
    public function __isset(string $name): bool { echo "isset "; return $name === 'hit'; }
    public function __get(string $name): mixed { echo "get "; return 0; }
    public function offsetExists(mixed $offset): bool { echo "exists "; return $offset === 'hit'; }
    public function offsetGet(mixed $offset): mixed { echo "read "; return false; }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}
final class ReplacingLabel {
    public array $parts = [];
    public function __toString(): string {
        $this->parts = ['new'];
        return 'old';
    }
}
final class ThrowingLabel {
    public function __toString(): string { throw new Exception('stop'); }
}
function selectValues(mixed $v): void {
    $out = [];
    $out[] = $v->hit ?? 'absent';
    $out[] = $v->miss ?? 'absent';
    $out[] = $v['hit'] ?? 'absent';
    $out[] = $v['miss'] ?? 'absent';
    echo json_encode($out), "\n";
}
function joinValues(mixed $v): void {
    try { echo implode(',', $v->parts), "\n"; }
    catch (Exception $e) { echo $e->getMessage(), "\n"; }
}
function splitAt(mixed $s): void {
    $n = 0;
    try { echo explode('', $s)[$n++]; }
    catch (ValueError $e) { echo $n, "\n"; }
}
function main(): void {
    selectValues(new OptionalFields());
    $label = new ReplacingLabel();
    $label->parts = [$label, 'tail'];
    joinValues($label);
    joinValues($label);
    joinValues((object)['parts'=>[new ThrowingLabel()]]);
    splitAt('a:b');
}
?>
--EXPECT--
isset get isset exists read exists [0,"absent",false,"absent"]
old,tail
new
stop
0
