--TEST--
String predicate shortcuts evaluate each field once and propagate strict argument errors
--FILE--
<?php
declare(strict_types=1);

final class PredicateReader implements ArrayAccess {
    public int $reads = 0;
    public function __get(string $name): mixed {
        ++$this->reads;
        if ($name === 'error') { throw new RuntimeException('getter'); }
        return 'AbC';
    }
    public function offsetGet(mixed $offset): mixed { ++$this->reads; return " abc "; }
    public function offsetExists(mixed $offset): bool { return true; }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}
function checkReads(mixed $obj): void {
    echo (int)(substr($obj->name, 1) == 'bC'), (int)(trim($obj['label']) !== ''),
         (int)(strtolower($obj->name) === 'abc'), (int)(stripos($obj['label'], 'A') !== false), "\n";
    try { echo (int)(strtoupper($obj->error) === 'ABC'); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
}
function checkInvalid(mixed $v): void {
    try { echo (int)(substr($v, 1, 2) === 'a'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo (int)(trim($v) != ''); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo (int)(strtolower($v) == 'x'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo (int)(stripos($v, 'x') === 0); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
function main(): void {
    $reader = new PredicateReader();
    checkReads($reader);
    echo $reader->reads, "\n";
    checkInvalid([]);
    checkInvalid(42);
}
?>
--EXPECT--
1111
getter
5
substr(): Argument #1 ($string) must be of type string, array given
trim(): Argument #1 ($string) must be of type string, array given
strtolower(): Argument #1 ($string) must be of type string, array given
stripos(): Argument #1 ($haystack) must be of type string, array given
substr(): Argument #1 ($string) must be of type string, int given
trim(): Argument #1 ($string) must be of type string, int given
strtolower(): Argument #1 ($string) must be of type string, int given
stripos(): Argument #1 ($haystack) must be of type string, int given
