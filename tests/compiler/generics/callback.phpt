--TEST--
Std function signatures accept typed closures and forwarded callbacks
--FILE--
<?php
function length_of(string $value): int { return strlen($value); }
function measure(std::func<(string): int> $fn, string $text): int { return $fn($text); }
function forward(std::func<(string): int> $fn): int { return measure($fn, 'abcdef'); }
function check_pair(std::func<(int, string): bool> $fn): bool { return $fn(3, 'abc'); }
function finish(std::func<(): void> $fn): void { $fn(); }

function main(): void
{
    var_dump(measure(fn(string $s): int => strlen($s), 'abc'));
    var_dump(forward(fn($s) => length_of($s)));
    var_dump(check_pair(fn(int $n, string $s): bool => strlen($s) === $n));
    finish(function (): void { echo "ok\n"; });
}
?>
--EXPECT--
int(3)
int(6)
bool(true)
ok
