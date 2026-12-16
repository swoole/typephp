--TEST--
Static Zend callbacks keep the actual called class across inherited and nested calls
--FILE--
<?php
declare(strict_types=1);

class CallbackBase {
    public static function label(int $value): string {
        return static::class . ':' . get_called_class() . ':' . $value;
    }

    public static function visit(int &$value, int $key): void {
        $value += $key;
        echo static::class, " ", implode(',', array_map([CallbackOther::class, 'label'], [$value])),
            " ", get_called_class(), "\n";
    }

    public function instance(int $value): string {
        return get_class($this) . ':' . $value;
    }
}

class CallbackChild extends CallbackBase {}
class CallbackOther extends CallbackBase {}

function main(): void {
    foreach ([CallbackChild::class, CallbackBase::class, CallbackOther::class] as $class) {
        $numbers = [1, 2];
        array_walk($numbers, [$class, 'visit']);
        echo implode(',', array_map([$class, 'label'], $numbers)), "\n";
    }
    $child = new CallbackChild();
    echo implode(',', array_map([$child, 'instance'], [4, 5])), "\n";
    echo implode(',', array_map([$child, 'label'], [6, 7])), "\n";
}
?>
--EXPECT--
CallbackChild CallbackOther:CallbackOther:1 CallbackChild
CallbackChild CallbackOther:CallbackOther:3 CallbackChild
CallbackChild:CallbackChild:1,CallbackChild:CallbackChild:3
CallbackBase CallbackOther:CallbackOther:1 CallbackBase
CallbackBase CallbackOther:CallbackOther:3 CallbackBase
CallbackBase:CallbackBase:1,CallbackBase:CallbackBase:3
CallbackOther CallbackOther:CallbackOther:1 CallbackOther
CallbackOther CallbackOther:CallbackOther:3 CallbackOther
CallbackOther:CallbackOther:1,CallbackOther:CallbackOther:3
CallbackChild:4,CallbackChild:5
CallbackChild:CallbackChild:6,CallbackChild:CallbackChild:7
