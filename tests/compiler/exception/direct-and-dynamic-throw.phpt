--TEST--
Direct terminal throw dispatch preserves Zend callback boundaries and exceptional construction
--FILE--
<?php
class ConstructionFailure extends Exception {
    public function __construct() { throw new LogicException('constructor'); }
}

function failDirect(string $message): void { throw new DomainException($message); }
function failConstructing() { throw new ConstructionFailure(); }
function throughZend(string $name, array $args) {
    return call_user_func_array($name, $args);
}
function afterFailure($value) { return $value * 2; }

function main(): void {
    for ($i = 0; $i < 2; $i++) {
        try {
            try {
                failDirect('direct');
            } catch (LogicException $e) {
                throw $e;
            }
        } catch (DomainException $e) {
            echo $e->getMessage(), "\n";
        } finally {
            echo "finally\n";
        }
        try {
            throughZend('failDirect', ['dynamic']);
        } catch (DomainException $e) {
            echo $e->getMessage(), "\n";
        }
        try {
            array_map('failDirect', ['callback']);
        } catch (DomainException $e) {
            echo $e->getMessage(), "\n";
        }
        try {
            failConstructing();
        } catch (LogicException $e) {
            echo $e->getMessage(), "\n";
            foreach ($e->getTrace() as $frame) {
                if (strtolower($frame['function'] ?? '') === 'faildirect') {
                    echo "stale frame\n";
                }
            }
        }
        echo throughZend('afterFailure', [$i + 1]), "\n";
    }
}
?>
--EXPECT--
direct
finally
dynamic
callback
constructor
2
direct
finally
dynamic
callback
constructor
4
