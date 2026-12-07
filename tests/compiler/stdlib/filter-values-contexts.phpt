--TEST--
Filter-values fusion preserves falsey values, keys, references, producer cleanup and callbacks
--FILE--
<?php
declare(strict_types=1);
namespace {
function composedValues(array $a): array { return array_values(array_filter($a)); }
function composedNull(array $a): array { return array_values(array_filter($a, null)); }
function referenceValues(array $a): array { $f = 'array_filter'; return array_values($f($a)); }
function localReferences(bool $list): array {
    $value = \std::any(7);
    return $list ? [&$value, 0] : ['key' => &$value, 'zero' => 0];
}
function transientValues(bool $list): array { return array_values(array_filter(localReferences($list))); }
function refBits(array $a): string {
    $bits = '';
    foreach ($a as $key => $value) { $bits .= \ReflectionReference::fromArrayElement($a, $key) === null ? 'V' : 'R'; }
    return $bits;
}
function callbackValues(array $a): array { return array_values(array_filter($a, 'is_int')); }
function namedValues(array $a): array { return array_values(array_filter(array: $a)); }
function mixedValues(mixed $a): array { return array_values(array_filter($a)); }
class FilterMarker {
    public function __destruct() { global $filterShared; $filterShared = 0; echo "drop:producer\n"; }
}
function producerValues(FilterMarker $marker): array { global $filterShared; return ['key' => &$filterShared]; }
function cleanupValues(): array { return array_values(array_filter(producerValues(new FilterMarker()))); }
function main(): void {
    $cases = [[], [0, false, null, '', '0', [], -0.0], [1, 2, 3], [0, 1, 0, 2],
        ['a' => 0, 'b' => 1, 'c' => '0', 'd' => "\0", 'e' => []],
        [-5 => 1, 7 => 0, PHP_INT_MAX => 'yes'], [[1], [], [0]], [INF, 0.0, -1]];
    $bad = 0;
    foreach ($cases as $a) {
        $expected = referenceValues($a);
        if (serialize(composedValues($a)) !== serialize($expected)) { ++$bad; }
        if (serialize(composedNull($a)) !== serialize($expected)) { ++$bad; }
    }
    echo 'mismatches:', $bad, "\n";
    $nan = \std::any(NAN); $warnings = \std::any(0);
    set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings, &$nan): bool {
        ++$warnings; $nan = 0.0; return true;
    });
    try { $nanResult = composedValues([&$nan]); } finally { restore_error_handler(); }
    $expectedWarnings = PHP_VERSION_ID >= 80500 ? 1 : 0;
    $expectedSize = PHP_VERSION_ID >= 80500 ? 0 : 1;
    echo 'nan:', (int) ($warnings === $expectedWarnings && count($nanResult) === $expectedSize), "\n";
    $value = \std::any(7); $source = ['key' => &$value, 'zero' => 0];
    $result = composedValues($source); $copy = $result; $result[0] = 9;
    echo $value, ':', $source['key'], ':', $copy[0], ':', refBits($result), "\n";
    foreach ([false, true] as $list) {
        $a = transientValues($list); $copy = $a; $a[0] = 11;
        echo $a[0], ':', $copy[0], ':', refBits($a), "\n";
    }
    $value = \std::any(7); $shared = [&$value, &$value, 0];
    $result = composedValues($shared); $result[1] = 12;
    echo $result[0], ':', $value, ':', refBits($result), "\n";
    $object = new \stdClass(); $object->name = 'kept';
    $a = composedValues(['none' => 0, 'object' => $object]);
    echo get_class($a[0]), ':', $a[0]->name, "\n";
    echo json_encode(callbackValues([0, '', 2, false])), ':', json_encode(namedValues([0, 2])), "\n";
    try { mixedValues('bad'); } catch (\TypeError $e) { echo $e->getMessage(), "\n"; }
    global $filterShared; $filterShared = 7;
    echo json_encode(cleanupValues()), ':', $filterShared, "\n";
    echo json_encode(\FilterImported\values([0, 2])), ':', json_encode(\FilterShadow\values([0, 2])), "\n";
}
}
namespace FilterImported {
use function array_filter as keep;
use function array_values as reindex;
function values(array $a): array { return reindex(keep($a)); }
}
namespace FilterShadow {
function array_filter(array $a): array { return ['fake' => 'shadow']; }
function values(array $a): array { return \array_values(array_filter($a)); }
}
?>
--EXPECT--
mismatches:0
nan:1
9:9:9:R
11:7:V
11:7:V
12:12:RR
stdClass:kept
[0,2]:[2]
array_filter(): Argument #1 ($array) must be of type array, string given
drop:producer
[]:0
[2]:["shadow"]
