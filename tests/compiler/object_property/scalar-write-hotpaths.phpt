--TEST--
Bool and float property stores preserve references, uninitialized slots, private scope and subclass hooks
--INI--
precision=17
serialize_precision=-1
--FILE--
<?php
class ScalarWriteTarget {
    public bool $flag = false;
    public float $ratio = 0.0;
    private bool $hiddenFlag;
    private float $hiddenRatio;
    public function storePrivate(bool $flag, float $ratio): array {
        $this->hiddenFlag = $flag;
        $this->hiddenRatio = $ratio;
        return [$this->hiddenFlag, $this->hiddenRatio];
    }
    public function clearPrivate(): void { unset($this->hiddenFlag, $this->hiddenRatio); }
}
class ScalarWriteChild extends ScalarWriteTarget {
    public bool $flag {
        set { echo "flag:hook\n"; $this->flag = !$value; }
    }
    public float $ratio {
        set { echo "ratio:hook\n"; $this->ratio = $value * 2.0; }
    }
}
class ScalarReadonlyTarget {
    public readonly bool $flag;
    public readonly float $ratio;
    public function init(bool $flag, float $ratio): void { $this->flag = $flag; $this->ratio = $ratio; }
}
class ScalarPrivateSetTarget {
    public private(set) bool $flag = false;
    public private(set) float $ratio = 0.0;
    public function store(bool $flag, float $ratio): array {
        $this->flag = $flag; $this->ratio = $ratio;
        return [$this->flag, $this->ratio];
    }
}
function storeScalarFlag(ScalarWriteTarget $target, bool $value): bool { return $target->flag = $value; }
function storeScalarRatio(ScalarWriteTarget $target, float $value): float { return $target->ratio = $value; }
function storeScalarInteger(ScalarWriteTarget $target, int $value): float { return $target->ratio = $value; }
function main(): void {
    $target = new ScalarWriteTarget();
    $alias = $target;
    $a = storeScalarFlag($target, true); $b = storeScalarRatio($target, 2.5);
    echo json_encode([$a, $b, $alias->flag, $alias->ratio], JSON_PRESERVE_ZERO_FRACTION), "\n";
    $flagReference =& $target->flag;
    $ratioReference =& $target->ratio;
    storeScalarFlag($target, false); storeScalarRatio($target, -0.0);
    echo json_encode([$flagReference, $ratioReference], JSON_PRESERVE_ZERO_FRACTION), "\n";
    echo json_encode(storeScalarInteger($target, 7), JSON_PRESERVE_ZERO_FRACTION), "\n";
    $target = new ScalarWriteTarget();
    unset($target->flag, $target->ratio);
    storeScalarFlag($target, true); storeScalarRatio($target, 8.25);
    echo json_encode([$target->flag, $target->ratio, $flagReference, $ratioReference], JSON_PRESERVE_ZERO_FRACTION), "\n";
    echo json_encode($target->storePrivate(true, 1.25), JSON_PRESERVE_ZERO_FRACTION), "\n";
    $target->clearPrivate();
    echo json_encode($target->storePrivate(false, -2.5), JSON_PRESERVE_ZERO_FRACTION), "\n";
    $child = new ScalarWriteChild();
    $a = storeScalarFlag($child, true); $b = storeScalarRatio($child, 3.5);
    echo json_encode([$a, $b, $child->flag, $child->ratio], JSON_PRESERVE_ZERO_FRACTION), "\n";
    $readonly = new ScalarReadonlyTarget(); $readonly->init(true, 2.5);
    try { $readonly->init(false, 3.5); } catch (Error $error) { echo "readonly:error\n"; }
    echo json_encode([$readonly->flag, $readonly->ratio], JSON_PRESERVE_ZERO_FRACTION), "\n";
    $privateSet = new ScalarPrivateSetTarget();
    echo json_encode($privateSet->store(true, 4.25), JSON_PRESERVE_ZERO_FRACTION), "\n";
}
?>
--EXPECT--
[true,2.5,true,2.5]
[false,-0.0]
7.0
[true,8.25,false,7.0]
[true,1.25]
[false,-2.5]
flag:hook
ratio:hook
[true,3.5,false,7.0]
readonly:error
[true,2.5]
[true,4.25]
