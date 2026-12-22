--TEST--
A local throw preserves constructor exceptions, sibling catches and nested rethrows
--FILE--
<?php
class BadConstruction extends Exception {
    public function __construct() {
        throw new LogicException("constructor");
    }
}

function main(): void {
    for ($i = 0; $i < 3; ++$i) {
        try {
            try {
                if ($i === 1) {
                    continue;
                }
                throw new RuntimeException("local");
            } catch (LogicException $wrong) {
                echo "wrong\n";
            }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    try {
        throw new BadConstruction();
    } catch (BadConstruction $bad) {
        echo "wrong\n";
    } catch (LogicException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        throw new stdClass();
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
    try {
        throw new Exception("outer");
    } catch (Exception $e) {
        try {
            throw new RuntimeException("inner", 0, $e);
        } catch (Exception $nested) {
            echo $nested->getPrevious()->getMessage(), "/", $nested->getMessage(), "\n";
        }
    }
}
?>
--EXPECT--
local
local
constructor
Cannot throw objects that do not implement Throwable
outer/inner
