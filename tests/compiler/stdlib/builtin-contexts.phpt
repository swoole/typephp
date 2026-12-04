--TEST--
Builtin AST contexts preserve dirname levels, count keys, resolution, errors and operand cleanup
--FILE--
<?php
namespace {
    function contextParents(string $p): string { return dirname(dirname(dirname($p))); }
    function contextLevels(string $p): string { return dirname(dirname($p, 2), 3); }
    function referenceParents(string $p, int $n): string { return dirname(dirname(dirname($p, $n), $n), $n); }
    function contextKeys(array $a): int { return count(array_keys($a)); }
    function filteredKeys(array $a): int { return count(array_keys($a, 1)); }
    function recursiveKeys(array $a): int { return count(array_keys($a), COUNT_RECURSIVE); }
    function mixedKeys(mixed $a): int { return count(array_keys($a)); }
    function invalidLevel(string $p): string { return dirname(dirname($p, 0)); }
    function overflowLevels(string $p): string { return dirname(dirname($p, 2147483647), 1); }
    function namedParents(string $p): string { return dirname(dirname(path: $p)); }
    function touchValue(int &$calls): int { ++$calls; return 1; }
    function literalKeys(int &$calls): int { return count(array_keys([touchValue($calls), touchValue($calls)])); }
    class ContextMarker {
        public function __destruct() { echo "released\n"; }
    }
    function temporaryKeys(): int { return count(array_keys([new ContextMarker()])); }
    class ContextCountable implements \Countable {
        public function count(): int { echo "wrong countable\n"; return 7; }
    }
    function main(): void {
        $mismatches = 0;
        foreach (['', '.', '..', '/', '//', 'a', 'a/b/c', '/a/b/c/d/e/f', 'a//b///c/', 'C:\\a\\b\\c'] as $p) {
            if (contextParents($p) !== referenceParents($p, 1)) { ++$mismatches; }
            if (contextLevels($p) !== dirname($p, 5)) { ++$mismatches; }
            if (namedParents($p) !== dirname($p, 2)) { ++$mismatches; }
        }
        echo 'path mismatches:', $mismatches, "\n";
        echo overflowLevels('a/b/c'), "\n";
        $box = [1];
        $ref =& $box[0];
        $a = ['first' => &$ref, 7 => '1', 'nested' => [1, 2], 'empty' => null];
        $copy = $a;
        echo contextKeys([]), ':', contextKeys($a), ':', filteredKeys($a), ':', recursiveKeys($a), "\n";
        unset($copy['first']); $ref = 9;
        echo contextKeys($copy), ':', contextKeys($a), ':', $a['first'], "\n";
        $calls = 0;
        echo literalKeys($calls), ':', $calls, "\n";
        echo temporaryKeys(), "\n";
        try { invalidLevel('a/b'); echo "unexpected level\n"; }
        catch (\ValueError $e) { echo "level error\n"; }
        try { mixedKeys(new ContextCountable()); echo "unexpected keys\n"; }
        catch (\TypeError $e) { echo "keys type error\n"; }
        echo \ContextImported\entries($a), ':', \ContextImported\parents('a/b/c'), "\n";
        echo \ContextShadow\entries($a), ':', \ContextShadow\parents('a/b/c'), "\n";
    }
}
namespace ContextImported {
    use function count as total;
    use function array_keys as keysOf;
    use function dirname as parentOf;
    function entries(array $a): int { return total(keysOf($a)); }
    function parents(string $p): string { return parentOf(parentOf($p)); }
}
namespace ContextShadow {
    function array_keys(array $a): array { return ['shadow']; }
    function dirname(string $p): string { return 'shadow/path'; }
    function entries(array $a): int { return \count(array_keys($a)); }
    function parents(string $p): string { return \dirname(dirname($p)); }
}
?>
--EXPECT--
path mismatches:0
.
0:4:2:4
3:4:9
2:2
released
1
level error
keys type error
4:a
1:shadow
