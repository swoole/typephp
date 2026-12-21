--TEST--
Direct internal handlers preserve argument errors, callback exceptions and the caller
--FILE--
<?php
declare(strict_types=1);

function invalidBuiltin(mixed $value): void {
    try {
        strrev($value);
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        str_split('abc', 0);
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}

function main(): void {
    invalidBuiltin([]);
    invalidBuiltin(42);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException(strrev('gninraw'));
    });
    try {
        hex2bin('z');
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    } finally {
        restore_error_handler();
    }

    try {
        preg_replace_callback('/./', static function (array $match): string {
            throw new DomainException(strrev('kcabllac'));
        }, 'x');
    } catch (DomainException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        throw new RuntimeException('clean');
    } catch (RuntimeException $e) {
        foreach ($e->getTrace() as $frame) {
            if (in_array($frame['function'] ?? '', ['preg_replace_callback', 'strrev', 'hex2bin', 'str_split'], true)) {
                echo "stale\n";
            }
        }
        echo $e->getMessage(), "\n";
    }
    echo strrev('ko'), "\n";
}
?>
--EXPECT--
strrev(): Argument #1 ($string) must be of type string, array given
str_split(): Argument #2 ($length) must be greater than 0
strrev(): Argument #1 ($string) must be of type string, int given
str_split(): Argument #2 ($length) must be greater than 0
warning
callback
clean
ok
