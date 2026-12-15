--TEST--
Universal string methods preserve replacement type, chaining and by-reference counts
--FILE--
<?php
declare(strict_types=1);

function replaceText(string $value, string $search): string {
    return $value->replace($search, 'x')->upper();
}

function main(): void {
    $source = 'ababab';
    echo replaceText($source, 'ab'), " ", $source->substrCount('aba'), "\n";
    $n = 0;
    echo $source->replace('a', 'y', $n), " ", $n, "\n";
}
?>
--EXPECT--
XXX 1
ybybyb 3
