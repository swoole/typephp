--TEST--
Literal trim character sets preserve binary ranges, warnings, late argument reads and cleanup
--FILE--
<?php
declare(strict_types=1);
namespace {
function composedMask(string $s, int $kind, int $mode): array {
    if ($kind === 0) {
        if ($mode === 1) { return [strlen(ltrim($s, '[]')), strtolower(ltrim($s, '[]')), strtoupper(ltrim($s, '[]'))]; }
        if ($mode === 2) { return [strlen(rtrim($s, '[]')), strtolower(rtrim($s, '[]')), strtoupper(rtrim($s, '[]'))]; }
        { return [strlen(trim($s, '[]')), strtolower(trim($s, '[]')), strtoupper(trim($s, '[]'))]; }
    }
    if ($kind === 1) {
        if ($mode === 1) { return [strlen(ltrim($s, '0..9')), strtolower(ltrim($s, '0..9')), strtoupper(ltrim($s, '0..9'))]; }
        if ($mode === 2) { return [strlen(rtrim($s, '0..9')), strtolower(rtrim($s, '0..9')), strtoupper(rtrim($s, '0..9'))]; }
        { return [strlen(trim($s, '0..9')), strtolower(trim($s, '0..9')), strtoupper(trim($s, '0..9'))]; }
    }
    if ($kind === 2) {
        if ($mode === 1) { return [strlen(ltrim($s, "\0\xff")), strtolower(ltrim($s, "\0\xff")), strtoupper(ltrim($s, "\0\xff"))]; }
        if ($mode === 2) { return [strlen(rtrim($s, "\0\xff")), strtolower(rtrim($s, "\0\xff")), strtoupper(rtrim($s, "\0\xff"))]; }
        { return [strlen(trim($s, "\0\xff")), strtolower(trim($s, "\0\xff")), strtoupper(trim($s, "\0\xff"))]; }
    }
    if ($kind === 3) {
        if ($mode === 1) { return [strlen(ltrim($s, "\0..\xff")), strtolower(ltrim($s, "\0..\xff")), strtoupper(ltrim($s, "\0..\xff"))]; }
        if ($mode === 2) { return [strlen(rtrim($s, "\0..\xff")), strtolower(rtrim($s, "\0..\xff")), strtoupper(rtrim($s, "\0..\xff"))]; }
        { return [strlen(trim($s, "\0..\xff")), strtolower(trim($s, "\0..\xff")), strtoupper(trim($s, "\0..\xff"))]; }
    }
    if ($kind === 4) {
        if ($mode === 1) { return [strlen(ltrim($s, '...z')), strtolower(ltrim($s, '...z')), strtoupper(ltrim($s, '...z'))]; }
        if ($mode === 2) { return [strlen(rtrim($s, '...z')), strtolower(rtrim($s, '...z')), strtoupper(rtrim($s, '...z'))]; }
        { return [strlen(trim($s, '...z')), strtolower(trim($s, '...z')), strtoupper(trim($s, '...z'))]; }
    }
    if ($kind === 5) {
        if ($mode === 1) { return [strlen(ltrim($s, '')), strtolower(ltrim($s, '')), strtoupper(ltrim($s, ''))]; }
        if ($mode === 2) { return [strlen(rtrim($s, '')), strtolower(rtrim($s, '')), strtoupper(rtrim($s, ''))]; }
        { return [strlen(trim($s, '')), strtolower(trim($s, '')), strtoupper(trim($s, ''))]; }
    }
    if ($kind === 6) {
        if ($mode === 1) { return [strlen(ltrim($s, "\x80..\xff")), strtolower(ltrim($s, "\x80..\xff")), strtoupper(ltrim($s, "\x80..\xff"))]; }
        if ($mode === 2) { return [strlen(rtrim($s, "\x80..\xff")), strtolower(rtrim($s, "\x80..\xff")), strtoupper(rtrim($s, "\x80..\xff"))]; }
        { return [strlen(trim($s, "\x80..\xff")), strtolower(trim($s, "\x80..\xff")), strtoupper(trim($s, "\x80..\xff"))]; }
    }
    if ($kind === 7) {
        if ($mode === 1) { return [strlen(ltrim($s, '#')), strtolower(ltrim($s, '#')), strtoupper(ltrim($s, '#'))]; }
        if ($mode === 2) { return [strlen(rtrim($s, '#')), strtolower(rtrim($s, '#')), strtoupper(rtrim($s, '#'))]; }
        { return [strlen(trim($s, '#')), strtolower(trim($s, '#')), strtoupper(trim($s, '#'))]; }
    }
    if ($kind === 8) {
        if ($mode === 1) { return [strlen(ltrim($s, 'a..zA..Z')), strtolower(ltrim($s, 'a..zA..Z')), strtoupper(ltrim($s, 'a..zA..Z'))]; }
        if ($mode === 2) { return [strlen(rtrim($s, 'a..zA..Z')), strtolower(rtrim($s, 'a..zA..Z')), strtoupper(rtrim($s, 'a..zA..Z'))]; }
        { return [strlen(trim($s, 'a..zA..Z')), strtolower(trim($s, 'a..zA..Z')), strtoupper(trim($s, 'a..zA..Z'))]; }
    }
    return [];
}
function referenceMask(string $s, string $mask, int $mode): array {
    $name = $mode === 1 ? 'ltrim' : ($mode === 2 ? 'rtrim' : 'trim');
    $trimmed = $name($s, $mask);
    return [strlen($trimmed), strtolower($trimmed), strtoupper($trimmed)];
}
function lateMask(string &$s): string { $s = '[XYZ]'; return '[]'; }
function changingMask(): string { $s = '[ABC]'; return strtolower(trim($s, lateMask($s))); }
function changingLeftMask(): string { $s = '[ABC]'; return strtolower(ltrim($s, lateMask($s))); }
function changingRightMask(): string { $s = '[ABC]'; return strtolower(rtrim($s, lateMask($s))); }
function capturedFirstMask(): string { $s = '[ABC]'; return strtolower(trim(substr($s, 0), lateMask($s))); }
function invalidMask(string &$s): string { return strtolower(trim($s, 'z..a')); }
function namedMask(string $s): string { return strtolower(trim(string: $s, characters: '[]')); }
function mixedMask(mixed $s): string { return strtolower(trim($s, '[]')); }
class MaskMarker {
    public function __destruct() { global $maskSource; $maskSource = 'changed'; echo "drop:source\n"; }
}
function sourceValue(MaskMarker $m): string { global $maskSource; return $maskSource; }
function capturedMask(): string { return strtolower(trim(sourceValue(new MaskMarker()), '[]')); }
function main(): void {
    $masks = ['[]', '0..9', "\0\xff", "\0..\xff", '...z', '', "\x80..\xff", '#', 'a..zA..Z'];
    $cases = ['', '[AbC]', '0012AbC9988', "\0AbC\xff", "\xff\fAbC\f\xff", str_repeat('[AbC]', 256)];
    for ($i = 0; $i < 256; ++$i) {
        $c = chr($i); $cases[] = $c; $cases[] = $c . 'AbC' . $c;
    }
    $bad = 0;
    foreach ($cases as $s) {
        foreach ($masks as $kind => $mask) {
            foreach ([1, 2, 3] as $mode) {
                if (composedMask($s, $kind, $mode) !== referenceMask($s, $mask, $mode)) { ++$bad; }
            }
        }
    }
    echo 'mismatches:', $bad, "\n";
    echo changingMask(), ':', changingLeftMask(), ':', changingRightMask(), ':', capturedFirstMask(), ':', namedMask('[AbC]'), "\n";
    try { mixedMask(42); } catch (\TypeError $e) { echo $e->getMessage(), "\n"; }
    $s = '[ABC]';
    set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$s): bool {
        echo 'warning:', str_contains($message, "Invalid '..'-range, '..'-range needs to be incrementing") ? 'invalid range' : $message, "\n"; $s = 'changed'; return true;
    });
    try { echo invalidMask($s), ':', $s, "\n"; } finally { restore_error_handler(); }
    global $maskSource; $maskSource = '[AbC]';
    echo capturedMask(), ':', $maskSource, "\n";
    $s = '[AbC]'; $alias = $s; $result = composedMask($s, 0, 3);
    $result[1] = substr_replace($result[1], 'Z', 0, 1);
    echo $s, ':', $alias, ':', $result[1], "\n";
    echo \MaskImported\normalize('[AbC]'), ':', \MaskShadow\normalize('[AbC]'), "\n";
}
}
namespace MaskImported {
use function trim as clean;
use function strtolower as lower;
function normalize(string $s): string { return lower(clean($s, '[]')); }
}
namespace MaskShadow {
function trim(string $s, string $mask): string { return 'SHADOW'; }
function normalize(string $s): string { return \strtolower(trim($s, '[]')); }
}
?>
--EXPECT--
mismatches:0
xyz:abc]:[abc:abc:abc
trim(): Argument #1 ($string) must be of type string, int given
warning:invalid range
[abc]:changed
drop:source
abc:changed
[AbC]:[AbC]:Zbc
abc:shadow
