--TEST--
Append concatenated and interpolated parts with binary data, sharing, self reads and conversions
--FILE--
<?php
final class AppendLabel {
    public function __toString(): string { echo "convert\n"; return 'obj'; }
}
function assemble(string $out, array $parts): string {
    $start = $out;
    foreach ($parts as $part) {
        $out .= "<$part>";
        $out .= '(' . $part . ')';
    }
    echo $start, "\n";
    return $out;
}
function main(): void {
    echo bin2hex(assemble('pre', ["a\0b", '', 42, new AppendLabel()])), "\n";
    $out = 'x';
    $saved = $out;
    $out .= '[' . $out . ']';
    $i = -13;
    $result = ($out .= "=$i;");
    $out .= '!' . $result;
    echo $out, '|', $saved, '|', $result, "\n";
}
?>
--EXPECT--
convert
convert
pre
7072653c6100623e28610062293c3e28293c34323e283432293c6f626a3e286f626a29
x[x]=-13;!x[x]=-13;|x|x[x]=-13;
