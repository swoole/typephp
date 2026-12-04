--TEST--
Unpack substr contexts preserve bounds, cursor semantics, warnings and snapshots
--FILE--
<?php
function fastHead(string $s): array|false { return unpack('Nvalue', substr($s, 0, 4)); }
function fastByte(string $s, int $p): array|false { return unpack('Cvalue', substr($s, $p, 1)); }
function fastCursor(string $s): array|false { return unpack('Ca/@0/Cb/X1/H2hex', substr($s, 0, 2)); }
function fastSeek(string $s): array|false { return unpack('@3/Cvalue', substr($s, 0, 4)); }
function fastTail(string $s): array|false { return unpack('C*', substr($s, 2)); }
function boundedStar(string $s): array|false { return unpack('C*', substr($s, 2, 2)); }
function shortBound(string $s): array|false { return unpack('Nvalue', substr($s, 0, 3)); }
function zeroSeek(string $s): array|false { return unpack('Ca/@0/Cb', substr($s, 0, 1)); }
function referenceUnpack(string $f, string $s, int $p, ?int $n): array|false { return unpack($f, substr($s, $p, $n)); }
function main(): void {
    $warnings = [];
    set_error_handler(function(int $severity, string $message, string $file, int $line) use (&$warnings): bool { $warnings[] = [$severity,str_replace('PHP Request Startup: ', 'unpack(): ', $message)]; return true; });
    $errors = 0;
    foreach (['', 'A', 'AB', 'ABCD', 'ABCDEFGH', "\0\xff\x80\x01more"] as $s) {
        foreach ([-PHP_INT_MAX-1, -99, -4, -1, 0, 1, 3, 4, 99, PHP_INT_MAX] as $p) {
            $warnings = []; $a = fastByte($s,$p); $aw = $warnings;
            $warnings = []; $b = referenceUnpack('Cvalue',$s,$p,1);
            if ($a !== $b || $aw !== $warnings) { ++$errors; }
        }
        $warnings = []; $a = fastHead($s); $aw = $warnings;
        $warnings = []; $b = referenceUnpack('Nvalue',$s,0,4);
        if ($a !== $b || $aw !== $warnings) { ++$errors; }
        $warnings = []; $a = fastCursor($s); $aw = $warnings;
        $warnings = []; $b = referenceUnpack('Ca/@0/Cb/X1/H2hex',$s,0,2);
        if ($a !== $b || $aw !== $warnings) { ++$errors; }
        $warnings = []; $a = fastSeek($s); $aw = $warnings;
        $warnings = []; $b = referenceUnpack('@3/Cvalue',$s,0,4);
        if ($a !== $b || $aw !== $warnings) { ++$errors; }
        if (fastTail($s) !== referenceUnpack('C*',$s,2,null)) { ++$errors; }
        if (boundedStar($s) !== referenceUnpack('C*',$s,2,2)) { ++$errors; }
        if (shortBound($s) !== referenceUnpack('Nvalue',$s,0,3)) { ++$errors; }
        if (zeroSeek($s) !== referenceUnpack('Ca/@0/Cb',$s,0,1)) { ++$errors; }
    }
    restore_error_handler();
    // The unpack receiver must remain alive when a warning callback replaces
    // the local string through an explicit reference.
    $source = 'AB';
    set_error_handler(function(int $level, string $message, string $file, int $line) use (&$source): bool {
        $source = 'Z'; return true;
    });
    $value = fastSeek($source);
    restore_error_handler();
    if ($value !== ['value'=>65]) { ++$errors; }
    echo 'mismatches:', $errors, "\n";
}
?>
--EXPECT--
mismatches:0
