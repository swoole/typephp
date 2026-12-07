<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    function runtimeUnique(array $a): array
    {
        return array_unique($a);
    }
    function runtimeFilter(array $a, string $callback): array
    {
        return array_filter($a, $callback);
    }
    function runtimeEmptyArgs(): array
    {
        return get_loaded_extensions();
    }
    function runtimeFlags(): int
    {
        return SORT_STRING;
    }
    function runtimeArray(): array
    {
        return ['a', 'a', 'b'];
    }
    function runtimeNamed(): array
    {
        return array_unique(flags: runtimeFlags(), array: runtimeArray());
    }
    function runtimeUnpacked(array $packs): array
    {
        return array_merge(...$packs);
    }
    function runtimeUnion(string $s): array|false
    {
        return preg_split('/,/', $s);
    }
    function runtimeDynamic(string $f, array $a): mixed
    {
        return $f($a);
    }
}

namespace RuntimeArrayImports {
    use function array_unique as distinct;

    function values(array $a): array
    {
        return distinct($a);
    }
}

namespace RuntimeArrayShadow {
    function array_unique(array $a): array
    {
        return $a;
    }
    function values(array $a): array
    {
        return array_unique($a);
    }
}

namespace RuntimeArrayAmbient {
    function values(array $a): mixed
    {
        return array_unique($a);
    }
}
