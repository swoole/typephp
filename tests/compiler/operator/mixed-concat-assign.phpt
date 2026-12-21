--TEST--
Mixed concat assignment keeps snapshots, aliases and PHP conversion failures
--FILE--
<?php
declare(strict_types=1);

final class AppendToken
{
    public int $calls = 0;

    public function __toString(): string
    {
        if (++$this->calls > 1) {
            throw new RuntimeException('failed');
        }
        return 'token';
    }
}

function appendMixedParts(mixed $buffer, mixed $part): void
{
    $before = $buffer;
    $snapshot = ($buffer .= $part);
    $buffer .= "\0" . $part;
    $buffer .= ":{$part}";
    echo bin2hex($before), '|', bin2hex($snapshot), '|', bin2hex($buffer), "\n";
}

function appendConverted(mixed $buffer, mixed $part): void
{
    try {
        $buffer .= '[' . $part . ']';
        $buffer .= '!' . $part;
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    $buffer .= $buffer;
    echo $buffer, "\n";
}

function main(): void
{
    $shared = str_repeat('x', 2);
    appendMixedParts($shared, $shared);
    appendMixedParts('s', "a\0b");
    appendMixedParts('', -42);
    appendMixedParts('p', false);
    appendMixedParts('p', null);
    appendMixedParts('p', 2.5);
    appendConverted(null, 'a');
    appendConverted(17, true);
    $token = new AppendToken();
    appendConverted('p', $token);
    echo $token->calls, "\n";
}
?>
--EXPECT--
7878|78787878|787878780078783a7878
73|73610062|73610062006100623a610062
|2d3432|2d3432002d34323a2d3432
70|70|70003a
70|70|70003a
70|70322e35|70322e3500322e353a322e35
[a]!a[a]!a
17[1]!117[1]!1
failed|p[token]p[token]
2
