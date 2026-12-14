<?php
namespace {
    function contextFound(mixed $value, array $map): bool { return array_search($value, $map, true) !== false; }
    function contextMissing(mixed $value, array $map): bool { return false === array_search($value, $map); }
    function contextMethod(mixed $value, array $map): bool { return $map->search($value, true) !== false; }
    function contextLoose(mixed $value, array $map): bool { return array_search($value, $map) != false; }
    function contextZero(mixed $value, array $map): bool { return array_search($value, $map) === 0; }
    function contextInvalid(array $map, mixed $strict): bool { return array_search(1, $map, $strict) !== false; }
    function contextParents(string $path): string { return dirname(dirname(dirname($path))); }
    function contextLevels(string $path): string { return dirname(dirname($path, 2), 3); }
    function contextDynamicLevels(string $path, int $levels): string { return dirname(dirname($path, $levels)); }
    function contextInvalidLevels(string $path): string { return dirname(dirname($path, 0)); }
    function contextOverflowLevels(string $path): string { return dirname(dirname($path, 2147483647), 1); }
    function contextNamedParent(string $path): string { return dirname(dirname(path: $path)); }
    function contextMixedParent(mixed $path): string { return dirname(dirname($path)); }
    function contextKeys(array $map): int { return count(array_keys($map)); }
    function contextFiltered(array $map): int { return count(array_keys($map, 'yes')); }
    function contextRecursive(array $map): int { return count(array_keys($map), COUNT_RECURSIVE); }
    function contextMixedKeys(mixed $map): int { return count(array_keys($map)); }
    function contextNamedKeys(array $map): int { return count(array_keys(array: $map)); }
}
namespace ContextImports {
    use function array_search as findKey;
    function found(array $map): bool { return false !== findKey('x', $map); }
    use function dirname as parentOf;
    use function array_keys as keysOf;
    use function count as sizeOf;
    function parents(string $path): string { return parentOf(parentOf($path)); }
    function entries(array $map): int { return sizeOf(keysOf($map)); }
}
namespace ContextShadow {
    function array_search(mixed $value, array $map): bool { return false; }
    function found(array $map): bool { return array_search('x', $map) !== false; }
    function dirname(string $path): string { return 'shadow'; }
    function array_keys(array $map): array { return ['one']; }
    function parents(string $path): string { return \dirname(dirname($path)); }
    function entries(array $map): int { return \count(array_keys($map)); }
}
namespace ContextAmbient {
    function parents(string $path): string { return \dirname(dirname($path)); }
    function entries(array $map): int { return \count(array_keys($map)); }
}
