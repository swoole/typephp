--TEST--
Namespace runtime shadows keep Variant storage and general iteration
--FILE--
<?php
namespace StorageShadow {

function check(): void
{
    $seen = [];
    foreach (array_values([1, 2]) as $key => $value) { $seen[] = [$key, $value]; }
    echo json_encode($seen), "\n";
    echo gettype(substr('abc', 0)), ':', substr('abc', 0), "\n";
    echo in_array(2, [1, 2], true) ? 'yes' : 'shadow';
    echo "\n";
}

}

namespace {
function main(): void
{
    eval('namespace StorageShadow; function array_values($items) { return new \\ArrayIterator(["shadow" => 7]); } function substr($text, $offset) { return 9; } function in_array($needle, $haystack, $strict) { return false; }');
    \StorageShadow\check();
}
}
?>
--EXPECT--
[["shadow",7]]
integer:9
shadow
