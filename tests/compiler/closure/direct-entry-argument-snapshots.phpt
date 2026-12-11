--TEST--
Direct Closure entries keep strict scalar checks, float widening and owning argument snapshots
--FILE--
<?php
declare(strict_types=1);
function directEntryIdentity(mixed $value): mixed { return $value; }
function directEntryFactory(): Closure {
    return static function (int $number, float $ratio, bool $flag, string $text): array {
        return [$number, $ratio, $flag, $text];
    };
}
function directEntryString(mixed &$source): Closure {
    return static function (string $text) use (&$source): string {
        $source = 'changed';
        return $text;
    };
}
function directEntryWiden(): Closure { return static fn (int $value): float => $value; }
function directEntryChecked(mixed $source): Closure { return static fn (): int => $source; }
function directEntryFinally(): Closure {
    return static function (int $value): int {
        try { return $value; }
        finally { $value = 99; }
    };
}
function directEntryRefFloat(mixed &$source): Closure {
    return static function () use (&$source): float { return $source; };
}
function main(): void {
    $typed = directEntryFactory();
    var_dump($typed(3, 2, true, 'ok'));
    try { $typed(directEntryIdentity('3'), 2, true, 'ok'); }
    catch (TypeError $error) { echo "int checked\n"; }
    try { $typed(3, 2, directEntryIdentity(1), 'ok'); }
    catch (TypeError $error) { echo "bool checked\n"; }
    try { $typed(3, 2, true, directEntryIdentity(1)); }
    catch (TypeError $error) { echo "string checked\n"; }
    $source = directEntryIdentity('original');
    $read = directEntryString($source);
    var_dump($read($source), $source);
    $widen = directEntryWiden();
    var_dump($widen(3));
    $tmp_var_0_capture = 7;
    $counter = 1;
    $snapshot = static function () use ($counter, $tmp_var_0_capture): int {
        $tmp_var_1_capture = 10;
        return ++$counter + $tmp_var_0_capture + $tmp_var_1_capture;
    };
    var_dump($snapshot(), $snapshot(), $counter);
    $checked = directEntryChecked('bad');
    try { $checked(); }
    catch (TypeError $error) { echo "return checked\n"; }
    $finally = directEntryFinally();
    var_dump($finally(5));
    $number = directEntryIdentity(3);
    $readFloat = directEntryRefFloat($number);
    var_dump($readFloat(), $number);
}
?>
--EXPECT--
array(4) {
  [0]=>
  int(3)
  [1]=>
  float(2)
  [2]=>
  bool(true)
  [3]=>
  string(2) "ok"
}
int checked
bool checked
string checked
string(8) "original"
string(7) "changed"
float(3)
int(19)
int(19)
int(1)
return checked
int(5)
float(3)
int(3)
