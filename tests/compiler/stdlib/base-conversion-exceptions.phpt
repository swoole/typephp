--TEST--
Base conversion diagnostics and infinite results throw before subsequent statements
--FILE--
<?php
function main(): void {
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        throw new RuntimeException('conversion handler');
    });
    $continued = 0;
    $caught = 0;
    try { $value = bindec('2'); ++$continued; }
    catch (RuntimeException $error) { ++$caught; }
    try { $value = hexdec('G'); ++$continued; }
    catch (RuntimeException $error) { ++$caught; }
    try { $value = octdec('8'); ++$continued; }
    catch (RuntimeException $error) { ++$caught; }
    try { $value = base_convert('2', 2, 10); ++$continued; }
    catch (RuntimeException $error) { ++$caught; }
    restore_error_handler();
    var_dump($continued, $caught);

    try {
        $value = base_convert(str_repeat('1', 2048), 2, 10);
        echo "unexpected infinite conversion\n";
    } catch (ValueError $error) {
        echo $error->getMessage(), "\n";
    }
    var_dump(bindec('1010'), hexdec('A'), octdec('12'), base_convert('1010', 2, 10));
}
?>
--EXPECT--
int(0)
int(4)
An infinite value cannot be converted to base 10
int(10)
int(10)
int(10)
string(2) "10"
