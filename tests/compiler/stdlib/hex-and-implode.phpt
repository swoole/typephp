--TEST--
Hexadecimal length checks retain warnings and binary strings, and implode preserves conversions and references
--FILE--
<?php
declare(strict_types=1);

function measure(string $text): void
{
    try {
        $length = strlen(hex2bin($text));
        echo $length, "\n";
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}

class JoinPiece
{
    public function __toString(): string
    {
        echo "convert\n";
        return 'z';
    }
}

function joined(array $items, string $delimiter): void
{
    echo bin2hex(implode($delimiter, $items)), "\n";
}

function main(): void
{
    echo bin2hex("\x00A\xff\x80"), "\n";
    measure('');
    measure('fFaA00');
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        echo "warning\n";
        return true;
    });
    measure('e');
    measure("0\0");
    measure('0g');
    restore_error_handler();
    joined(["a\0", '', 'Z'], "\0:");
    joined(['a', 'b', 'c'], '');
    joined(['a', 42, new JoinPiece()], ',');
    $word = std::any('ok');
    joined([&$word, 'x'], ':');
    joined(['k' => 'a', 2 => 'b'], '.');
}
?>
--EXPECT--
0041ff80
0
3
warning
invalid
warning
invalid
warning
invalid
6100003a003a5a
616263
convert
612c34322c7a
6f6b3a78
612e62
