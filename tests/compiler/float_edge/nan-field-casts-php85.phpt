--TEST--
A field conversion keeps the original value alive when a PHP 8.5 NAN warning replaces the field
--SKIPIF--
<?php
if (PHP_VERSION_ID < 80500) {
    die('skip requires PHP 8.5 or newer');
}
?>
--FILE--
<?php
declare(strict_types=1);

final class WarningField {
    public mixed $value;
}

function castWarningField(mixed $row): void {
    $row->value = NAN;
    set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($row): bool {
        $row->value = false;
        return true;
    });
    var_dump((bool) $row->value, $row->value);
    restore_error_handler();

    $row->value = NAN;
    set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($row): bool {
        $row->value = 7;
        throw new RuntimeException('interrupted');
    });
    try {
        if (!$row->value) { echo "unexpected branch\n"; }
        echo "unreachable\n";
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    restore_error_handler();
    var_dump($row->value);
}

function main(): void {
    castWarningField(new WarningField());
}
?>
--EXPECT--
bool(true)
bool(false)
interrupted
int(7)
