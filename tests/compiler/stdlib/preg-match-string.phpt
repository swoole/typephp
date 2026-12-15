--TEST--
Two-argument preg_match keeps PHP diagnostics, error state and return types across cache hits
--FILE--
<?php
declare(strict_types=1);

final class RegexFields {
    public function __get(string $name): mixed { echo "read ", $name, "\n"; return 'x'; }
}

function testRegex(mixed $value): void {
    var_dump(preg_match('/^x$/u', $value));
    var_dump(preg_last_error() === PREG_BAD_UTF8_ERROR);
}

function checkRegexField(mixed $value): void {
    var_dump(preg_match('/^x$/u', $value->name));
}

function invalidRegex(string $text): void {
    var_dump(preg_match('/[/', $text));
}

function main(): void {
    testRegex('x');
    testRegex('y');
    testRegex("\xff");
    testRegex('x');
    checkRegexField(new RegexFields());
    try { testRegex(5); } catch (TypeError $e) { echo "type error\n"; }
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo str_starts_with($message, 'preg_match():') ? "preg warning\n" : "wrong warning\n";
        return true;
    });
    invalidRegex('a');
    invalidRegex('b');
    restore_error_handler();
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException($message);
    });
    try { invalidRegex('c'); } catch (RuntimeException $e) { echo "exception\n"; }
    restore_error_handler();
    testRegex('x');
    $text = 'x';
    preg_match('/^(x)$/', $text, $matches);
    var_dump($matches[1]);
}
?>
--EXPECT--
int(1)
bool(false)
int(0)
bool(false)
bool(false)
bool(true)
int(1)
bool(false)
read name
int(1)
type error
preg warning
bool(false)
preg warning
bool(false)
exception
int(1)
bool(false)
string(1) "x"
