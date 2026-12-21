--TEST--
String builtin slow paths retain strict type errors and charset diagnostics
--FILE--
<?php
declare(strict_types=1);

final class RenderableText {
    public function __toString(): string {
        echo 'convert ';
        return ' x& ';
    }
}

function strictText(mixed $value): void {
    try { trim(substr($value, 0)); } catch (TypeError $e) { echo "slice "; }
    try { str_repeat($value, 2); } catch (TypeError $e) { echo "repeat "; }
    try { str_pad($value, 6, '.'); } catch (TypeError $e) { echo "pad "; }
    try { strtr($value, 'x', 'X'); } catch (TypeError $e) { echo "translate "; }
    try { htmlspecialchars($value); } catch (TypeError $e) { echo "html\n"; }
}

function warningText(mixed $value): void {
    echo htmlspecialchars($value, ENT_QUOTES, 'invalid-encoding'), "\n";
}

function main(): void {
    strictText(new RenderableText());
    strictText(12);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    warningText('a&b');
    restore_error_handler();
}
?>
--EXPECT--
slice repeat pad translate html
slice repeat pad translate html
htmlspecialchars(): Charset "invalid-encoding" is not supported, assuming UTF-8
a&amp;b
