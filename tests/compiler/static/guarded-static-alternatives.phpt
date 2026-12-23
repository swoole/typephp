--TEST--
Static dispatch checks the actual receiver for inherited methods, overrides and reassignment
--FILE--
<?php
class LabelBase {
    public static function label(): string { return static::class; }
}
class LabelChild extends LabelBase {}
class LabelOther extends LabelBase {
    public static function label(): string { return 'other'; }
}
function otherLabel(): mixed { return new LabelOther(); }
function main(): void {
    for ($i = 0; $i < 3; $i++) {
        $o = $i === 0 ? new LabelBase() : new LabelChild();
        if ($i === 2) {
            $o = otherLabel();
        }
        echo $o::label(), '/', strlen($o::label()), "\n";
    }
}
?>
--EXPECT--
LabelBase/9
LabelChild/10
other/5
