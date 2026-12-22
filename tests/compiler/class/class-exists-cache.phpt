--TEST--
Class existence checks cache only linked targets and preserve autoload and kind checks
--FILE--
<?php
class LookupTarget {}
interface LookupContract {}
enum LookupEnum { case One; }

function checkKinds(string $name): void {
    echo class_exists($name) ? 1 : 0, interface_exists($name) ? 1 : 0,
        trait_exists($name) ? 1 : 0, enum_exists($name) ? 1 : 0, "\n";
}

function main(): void {
    checkKinds('LookupTarget');
    checkKinds('LookupContract');
    checkKinds('LookupEnum');
    spl_autoload_register(function (string $class): void {
        echo 'load ', $class, "\n";
        if ($class === 'FailLoad') {
            throw new RuntimeException('stop');
        }
    });
    $names = ['LookupTarget', 'LookupContract', 'LookupTarget', 'LATENAME', 'LATENAME',
              'LATENAME', '\lookuptarget', 'FailLoad', 'LookupEnum', 'LookupContract'];
    for ($i = 0; $i < count($names); ++$i) {
        $name = (string) $names[$i];
        if ($i === 5) {
            class_alias(LookupTarget::class, 'LateName');
        }
        try {
            echo class_exists($name) ? "yes\n" : "no\n";
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    var_dump(class_exists('SkipLoad', false));
}
?>
--EXPECT--
1000
0100
1001
yes
no
yes
load LATENAME
no
load LATENAME
no
yes
yes
load FailLoad
stop
yes
no
bool(false)
