--TEST--
Interface scalar constants respect inherited, redeclared and implementing scopes
--FILE--
<?php
namespace Fetch {
    interface BaseValues
    {
        public const ZERO = 0;
        public const LABEL = 'base';
        public const WIDTH = 7;
        public const ENABLED = true;
        public const RATIO = 1.5;
    }

    interface Values extends BaseValues
    {
        public const LABEL = 'child';
    }

    class Owner implements Values
    {
        public const WIDTH = 12;
    }
}

namespace {
    use Fetch\{BaseValues, Owner, Values};

    function main(): void
    {
        $sum = 0;
        for ($i = 0; $i < 3; $i++) {
            $sum += Values::WIDTH + BaseValues::ZERO;
        }
        var_dump($sum, Values::LABEL, BaseValues::LABEL, Owner::WIDTH, Values::ENABLED, Values::RATIO);
    }
}
?>
--EXPECT--
int(21)
string(5) "child"
string(4) "base"
int(12)
bool(true)
float(1.5)
