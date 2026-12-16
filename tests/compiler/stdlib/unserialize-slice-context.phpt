--TEST--
Unserialize suffix contexts preserve bounds, options, callbacks, errors and argument snapshots
--FILE--
<?php
function tailDecode(string $s, int $p, array $options): mixed { return unserialize(substr($s,$p),$options); }
function nullDecode(string $s, int $p): mixed { return unserialize(substr($s,$p,null)); }
function referenceDecode(string $s, int $p, array $options): mixed { $f = 'unserialize'; return $f(substr($s,$p),$options); }
function boundedDecode(string $s): mixed { return unserialize(substr($s,2,1)); }
function negativeLength(string $s): mixed { return unserialize(substr($s,2,-2)); }
function replaceSource(string &$s): array { $s = 'changed'; return []; }
function captureDecode(string $s): mixed { return unserialize(substr($s,2), replaceSource($s)); }
class SuffixWakeup {
    public int $value = 42;
    public function __wakeup(): void { echo "wakeup\n"; }
}
class SuffixThrow {
    public function __unserialize(array $data): void { throw new \RuntimeException('suffix hook'); }
}
function main(): void {
    $errors = 0;
    $warnings = [];
    set_error_handler(function(int $level, string $message, string $file, int $line) use (&$warnings): bool {
        $warnings[] = [$level,$message]; return true;
    });
    // The native decoder attributes diagnostics to the active Zend frame.
    unserialize('bad');
    boundedDecode('xxbad');
    tailDecode('xxbad', 2, []);
    foreach ($warnings as $warning) {
        echo $warning[1], "\n";
    }
    foreach (['','i:42;','b:0;','a:1:{s:1:"x";i:7;}','s:3:"abc";','xxi:42;','bad',"xxi:4;\0more"] as $s) {
        foreach ([-PHP_INT_MAX-1,-99,-2,0,2,99,PHP_INT_MAX] as $p) {
            foreach ([[],['allowed_classes'=>false],['max_depth'=>1]] as $options) {
                $warnings = []; $a = tailDecode($s,$p,$options); $aw = $warnings;
                $warnings = []; $b = referenceDecode($s,$p,$options);
                if ($a !== $b || $aw !== $warnings) { ++$errors; }
            }
            $warnings = []; $a = nullDecode($s,$p); $aw = $warnings;
            $warnings = []; $b = referenceDecode($s,$p,[]);
            if ($a !== $b || $aw !== $warnings) { ++$errors; }
        }
    }
    if (boundedDecode('xxi:42;') !== false || negativeLength('xxi:42;zz') !== 42) { ++$errors; }
    foreach ([['allowed_classes'=>42],['max_depth'=>-1],['max_depth'=>'bad']] as $options) {
        $ae = ''; $be = '';
        try { tailDecode('xxi:42;',2,$options); } catch (\Throwable $e) { $ae = get_class($e) . ':' . $e->getMessage(); }
        try { referenceDecode('xxi:42;',2,$options); } catch (\Throwable $e) { $be = get_class($e) . ':' . $e->getMessage(); }
        if ($ae !== $be || $ae === '') { ++$errors; }
    }
    restore_error_handler();
    echo 'mismatches:', $errors, "\n";
    echo captureDecode('xxi:42;'), "\n";
    $object = tailDecode('xxO:12:"SuffixWakeup":1:{s:5:"value";i:42;}',2,[]);
    echo $object->value, "\n";
    $incomplete = tailDecode('xxO:12:"SuffixWakeup":1:{s:5:"value";i:42;}',2,['allowed_classes'=>false]);
    echo get_class($incomplete), "\n";
    try { tailDecode('xxO:11:"SuffixThrow":0:{}',2,[]); }
    catch (\RuntimeException $e) { echo $e->getMessage(), "\n"; }
}
?>
--EXPECT--
unserialize(): Error at offset 0 of 3 bytes
unserialize(): Error at offset 0 of 1 bytes
unserialize(): Error at offset 0 of 3 bytes
mismatches:0
42
wakeup
42
__PHP_Incomplete_Class
suffix hook
