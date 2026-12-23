--TEST--
Trim consumers preserve all byte values, one-sided bounds, COW and argument cleanup
--FILE--
<?php
declare(strict_types=1);
namespace {
function composedTrim(string $s, int $mode): array {
    if ($mode === 1) { return [strlen(ltrim($s)), strtolower(ltrim($s)), strtoupper(ltrim($s))]; }
    if ($mode === 2) { return [strlen(rtrim($s)), strtolower(rtrim($s)), strtoupper(rtrim($s))]; }
    return [strlen(trim($s)), strtolower(trim($s)), strtoupper(trim($s))];
}
function referenceTrim(string $s, int $mode): array {
    $name = $mode === 1 ? 'ltrim' : ($mode === 2 ? 'rtrim' : 'trim');
    $trimmed = $name($s);
    return [strlen($trimmed), strtolower($trimmed), strtoupper($trimmed)];
}
function mixedTrim(mixed $s): string { return strtolower(trim($s)); }
function maskedTrim(string $s): string { return strtolower(trim($s, '[]')); }
function namedTrim(string $s): int { return strlen(string: trim(string: $s)); }
function normalized(string $s): string { return strtolower(trim($s)); }
class TrimMarker {
    public string $label;
    public function __construct(string $label) { $this->label = $label; }
    public function __destruct() {
        if ($this->label === 'backing') { global $trimBacking; $trimBacking = 'changed'; }
        echo 'drop:', $this->label, "\n";
    }
}
function markerSource(TrimMarker $marker): string { echo 'eval:', $marker->label, "\n"; return " \tAbC\0 "; }
function cleanupTrim(): string { return strtolower(trim(markerSource(new TrimMarker('source')))); }
function backingSource(TrimMarker $marker): string { global $trimBacking; return $trimBacking; }
function backingTrim(): string {
    global $trimBacking;
    $trimBacking = ' AbC ';
    return strtolower(trim(backingSource(new TrimMarker('backing'))));
}
function failingSource(TrimMarker $marker): string { throw new \RuntimeException('source failure'); }
function failingTrim(): int { return strlen(trim(failingSource(new TrimMarker('failed')))); }
function main(): void {
    $cases = ['', ' ', "\0\t\r\n\v", "\f", 'already lower', 'ALREADY UPPER', " \tAbC\0 ", "\xffA\0z\xff", "\0\fAbC\f\0", str_repeat(' AbC ', 512)];
    for ($byte = 0; $byte < 256; ++$byte) {
        $c = chr($byte);
        $cases[] = $c;
        $cases[] = $c . 'AbC' . $c;
        $cases[] = " \t" . $c . 'AbC' . $c . "\0\v";
    }
    $mismatches = 0;
    foreach ($cases as $s) {
        foreach ([1, 2, 3] as $mode) {
            if (composedTrim($s, $mode) !== referenceTrim($s, $mode)) { ++$mismatches; }
        }
    }
    echo 'mismatches:', $mismatches, "\n";
    $s = " \tAbC\0 "; $alias = $s; $result = normalized($s); $result = substr_replace($result, 'Z', 0, 1);
    echo bin2hex($s), ':', bin2hex($alias), ':', $result, "\n";
    try { mixedTrim(42); } catch (\TypeError $e) { echo 'mixed:', $e->getMessage(), "\n"; }
    echo maskedTrim('[ABC]'), ':', namedTrim(' AbC '), "\n";
    echo cleanupTrim(), "\n";
    global $trimBacking;
    echo backingTrim(), ':', $trimBacking, "\n";
    try { failingTrim(); } catch (\RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo \TrimImported\size(' AbC '), ':', \TrimImported\normalize(' AbC '), "\n";
    echo \TrimShadow\size(' AbC '), ':', \TrimShadow\normalize(' AbC '), "\n";
}
}
namespace TrimImported {
use function trim as clean;
use function strlen as sizeOfString;
use function strtolower as lower;
function size(string $s): int { return sizeOfString(clean($s)); }
function normalize(string $s): string { return lower(clean($s)); }
}
namespace TrimShadow {
function trim(string $s): string { return 'SHADOW'; }
function size(string $s): int { return \strlen(trim($s)); }
function normalize(string $s): string { return \strtolower(trim($s)); }
}
?>
--EXPECT--
mismatches:0
20094162430020:20094162430020:Zbc
mixed:trim(): Argument #1 ($string) must be of type string, int given
abc:3
eval:source
drop:source
abc
drop:backing
abc:changed
drop:failed
source failure
3:abc
6:shadow
