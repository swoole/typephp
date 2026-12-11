--TEST--
Key predicate counts preserve key types, snapshots, source cleanup and exceptions
--FILE--
<?php
class KeyDrop {
    public function __construct(public string $name) {}
    public function __destruct() { global $keyPublished; echo 'drop:', $this->name, ':', $keyPublished, "\n"; }
}
class KeyThrow { public function __destruct() { throw new RuntimeException('key-count-drop'); } }
class KeyReceiver {
    public array $rows = ['a'=>0, 2=>1];
    public function __destruct() { echo "receiver\n"; }
}
function keyReceiver(): KeyReceiver { return new KeyReceiver(); }
function droppedKeys(): array { return ['a'=>new KeyDrop('a'), 0=>[new KeyDrop('b')]]; }
function throwingKeys(): array { return ['a'=>new KeyThrow(), 0=>1]; }
function keyStrings(array $a): int { return count(array_filter(array_keys($a), 'is_string')); }
function keyInts(array $a): int { return count(array_filter(array_keys($a), 'is_int')); }
function keyNone(array $a): int { return count(array_filter(array_keys($a), 'is_null')); }
function keyMethod(array $a): int { return $a->keys()->filter('is_string')->count(); }
function keyNamed(array $a): int { return count(value: array_filter(array_keys(array: $a), 'is_string')); }
function main(): void {
    global $keyPublished;
    $rows = [[], [0,1,2], ['a'=>0,'b'=>false], ['1'=>0,'01'=>false,'+1'=>null,''=>1,"a\0b"=>2,-3=>3]];
    foreach ($rows as $a) { echo keyStrings($a), ':', keyInts($a), ':', keyNone($a), "\n"; }
    $holes = [0,1,2,3,4]; unset($holes[1]); unset($holes[3]);
    echo 'holes:', keyStrings($holes), ':', keyInts($holes), "\n";
    $cell = std::any(0); $a = ['a'=>&$cell, 2=>&$cell]; $alias = $a; $before = serialize($alias);
    next($a); $position = key($a);
    echo 'cow:', keyStrings($a), ':', keyInts($a), ':', (int)($before === serialize($alias)), ':', (int)($position === key($a)), "\n";
    echo 'method:', keyMethod($a), "\n";
    echo 'named:', keyNamed($a), "\n";
    $keyPublished = std::any('old'); $keyPublished = count(array_filter(array_keys(droppedKeys()), 'is_string'));
    echo 'published:', $keyPublished, "\n";
    $keyPublished = 'before';
    try { $keyPublished = count(array_filter(array_keys(throwingKeys()), 'is_null')); }
    catch (Throwable $e) { echo $e->getMessage(), ':', $keyPublished, "\n"; }
    $count = count(array_filter(array_keys(keyReceiver()->rows), 'is_string'));
    echo 'property:', $count, "\n";
    echo 'filtered:', count(array_filter(array_keys(['a'=>0, 1=>1], 0, true), 'is_string')), "\n";
}
?>
--EXPECT--
0:0:0
0:3:0
2:0:0
4:2:0
holes:0:3
cow:1:1:1:1
method:1
named:1
drop:a:old
drop:b:old
published:1
key-count-drop:before
receiver
property:1
filtered:1
