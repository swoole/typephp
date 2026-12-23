--TEST--
Shorthand ternary evaluates a namespaced call and its arguments once
--FILE--
<?php
namespace Example {
    function nextText(string $text): string
    {
        echo "read\n";
        return $text;
    }

    function choose(string $text): string
    {
        return trim(nextText($text)) ?: 'fallback';
    }
}

namespace {
    function main(): void
    {
        var_dump(Example\choose(' word '), Example\choose(' '));
    }
}
?>
--EXPECT--
read
read
string(4) "word"
string(8) "fallback"
