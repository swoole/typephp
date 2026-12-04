--TEST--
Byte intrinsics preserve offset warnings, PHP 8.5 deprecations and handler exceptions
--FILE--
<?php
declare(strict_types=1);
function diagnosticByte(string $bytes, int $index): int { return ord($bytes[$index]); }
function diagnosticChr(int $value): string { return chr($value); }
function diagnosticMixedChr(mixed $value): string { return chr($value); }
function diagnosticOrd(string $value): int { return ord($value); }
function main(): void {
    $events = [];
    $messages = [];
    set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$events, &$messages): bool {
        $events[] = $severity;
        $messages[] = $message;
        return true;
    });
    $correct = true;
    foreach ([-1, 256, PHP_INT_MIN, PHP_INT_MAX] as $value) {
        $correct = $correct && diagnosticChr($value) === diagnosticMixedChr($value);
    }
    var_dump($correct, count($events) === (PHP_VERSION_ID >= 80500 ? 8 : 0));
    $sameMessages = true;
    if (PHP_VERSION_ID >= 80500) {
        for ($i = 0; $i < 8; $i += 2) { $sameMessages = $sameMessages && $messages[$i] === $messages[$i + 1]; }
    }
    var_dump($sameMessages);
    $events = [];
    var_dump(diagnosticOrd('') === 0, diagnosticOrd('AB') === 65);
    var_dump(count($events) === (PHP_VERSION_ID >= 80500 ? 2 : 0));
    $events = [];
    foreach ([PHP_INT_MIN, -2, 1, PHP_INT_MAX] as $index) {
        $correct = $correct && diagnosticByte('A', $index) === 0;
    }
    var_dump($correct, count($events) === (PHP_VERSION_ID >= 80500 ? 8 : 4));
    restore_error_handler();

    // The first offset warning must interrupt execution before ord's deprecation.
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        throw new RuntimeException('byte handler');
    });
    $caught = 0;
    try { diagnosticByte('', 0); } catch (RuntimeException $error) { ++$caught; }
    if (PHP_VERSION_ID >= 80500) {
        try { diagnosticChr(-1); } catch (RuntimeException $error) { ++$caught; }
        try { diagnosticMixedChr(256); } catch (RuntimeException $error) { ++$caught; }
        try { diagnosticOrd('AB'); } catch (RuntimeException $error) { ++$caught; }
    }
    restore_error_handler();
    var_dump($caught === (PHP_VERSION_ID >= 80500 ? 4 : 1));

    // Capture the ord result before a diagnostic handler replaces its source.
    $source = 'AB';
    set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$source): bool {
        $source = 'Z';
        return true;
    });
    $value = diagnosticOrd($source);
    restore_error_handler();
    var_dump($value === 65, $source === (PHP_VERSION_ID >= 80500 ? 'Z' : 'AB'));
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
