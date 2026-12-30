<?php

use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class StdContainerParameterTest extends BaseTest
{
    public function testLibraryStubPreservesContainerContracts(): void
    {
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $generator = new \TypePhp\Generator\LibraryImportStubGenerator(
            (new ReflectionProperty($compiler, 'parser'))->getValue($compiler),
            (new ReflectionProperty($compiler, 'printer'))->getValue($compiler),
        );
        $code = $generator->generate([TYPEPHP_ROOT_PATH . '/phpunit/code/std-container-parameters.php'], []);
        self::assertStringContainsString("StdContainer('vector'", $code);
        self::assertStringContainsString("StdContainer('array'", $code);
        self::assertStringContainsString("StdContainer('map'", $code);
        self::assertStringContainsString("StdContainer('orderedmap'", $code);
        self::assertStringContainsString('Type::Int', $code);
        self::assertStringContainsString('StdParameterUser::class', $code);
    }

    public function testBoxAbiAndNativeContainerBindings(): void
    {
        $this->compile('std-container-parameters.php');
        global $translator;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/std-container-parameters.php';
        $code = file_get_contents($translator->getCppFile($source));
        self::assertStringContainsString('php_std_parameter_vector(php::Var vec)', $code);
        self::assertStringContainsString('auto &vec_ref = php::toStdContainer<php::StdVector<php::Int>>(vec, ', $code);
        self::assertStringContainsString('auto &matrix_ref = php::toStdContainer<php::StdArray<php::StdArray<php::Int, 3>, 2>>(matrix, ', $code);
        self::assertStringContainsString('auto &map_ref = php::toStdContainer<', $code);
        self::assertStringContainsString('auto &users_ref = php::toStdContainer<', $code);
        self::assertStringContainsString('[[maybe_unused]] auto &values_ref = php::toStdContainer<', $code);
        self::assertStringContainsString('[[maybe_unused]] auto &values_ref = values.toBox<php::StdContainerBox<', $code);
        self::assertStringContainsString('php_std_parameter_map(values)', $code);
        self::assertStringContainsString('php_forward_map(values)', $code);
        self::assertStringNotContainsString('php::Var vec;', $code);
        $function = (new ReflectionMethod($translator, 'getFunction'))->invoke($translator, 'std_parameter_vector');
        $parameter = $function->argInfoList[0];
        self::assertFalse($parameter->undeclared);
        self::assertFalse($parameter->nullable);
        self::assertSame('vector', $parameter->stdContainer['kind']);
        self::assertArrayNotHasKey('typeId', $parameter->stdContainer);
        self::assertSame($parameter->stdContainer, unserialize(serialize($parameter))->stdContainer);
        $matrix = (new ReflectionMethod($translator, 'getFunction'))->invoke($translator, 'std_parameter_matrix')->argInfoList[0];
        self::assertSame('array', $matrix->stdContainer['kind']);
        self::assertSame([2, 3], $matrix->stdContainer['dimensions']);
        self::assertSame([3, 2], $matrix->stdContainer['sizes']);
    }

    public function testFixedWidthStorageAndMatchingNativeFields(): void
    {
        $this->compile('std-fixed-width.php');
        global $translator;
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/std-fixed-width.php'));
        self::assertStringContainsString('php::StdMap<uint8_t, int16_t>', $code);
        self::assertStringContainsString('php::StdOrderedMap<int32_t, uint64_t>', $code);
        self::assertStringContainsString('php::StdVector<float>', $code);
        self::assertStringContainsString('php::StdArray<php::StdArray<uint16_t, 3>, 2>', $code);
        self::assertStringContainsString('map_ref.offsetSet(row->key, row->value)', $code);
        self::assertStringContainsString('samples_ref.push_back(row->ratio)', $code);
        self::assertStringContainsString('map_ref.offsetSet(static_cast<uint8_t>(', $code);
        self::assertStringContainsString('static_cast<int16_t>(', $code);
        self::assertStringContainsString('static_cast<php::Int>(map_ref.readValue(row->key))', $code);
        $function = (new ReflectionMethod($translator, 'getFunction'))->invoke($translator, 'fixed_storage');
        self::assertSame(12, $function->argInfoList[0]->stdContainer['bytes']);
    }

    public function testNativeElementsUseOnlyTypedReferences(): void
    {
        $this->compile('native-std-container-parameters.php');
        global $translator;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/native-std-container-parameters.php';
        $code = file_get_contents($translator->getCppFile($source));
        $function = (new ReflectionMethod($translator, 'getFunction'))->invoke($translator, 'show_item');
        $parameter = $function->argInfoList[0];
        self::assertSame(\TypePhp\Type::STD_MAP, $parameter->type);
        self::assertArrayNotHasKey('typeId', $parameter->stdContainer);
        self::assertTrue($translator->isNativeFunctionForStub('show_item'));
        self::assertStringContainsString('php_show_item(' . $parameter->stdContainer['decl'] . ' &map)', $code);
        self::assertStringContainsString('php_show_item(map_ref)', $code);
        self::assertStringContainsString('[[maybe_unused]] auto &map_ref = map;', $code);
        self::assertSame(1, substr_count($code, 'php::NativeContainerRootFrame<'));
        self::assertStringNotContainsString('StdContainerBox', $code);
        self::assertStringNotContainsString('toStdContainer', $code);
        self::assertStringNotContainsString('php::Var map', $code);
    }

    #[DataProvider('invalidDeclarations')]
    public function testInvalidDeclarations(string $source, string $message): void
    {
        $directory = sys_get_temp_dir() . '/std-parameter-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/invalid.php';
        file_put_contents($file, '<?php ' . $source);
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        global $translator;
        $translator = $compiler;
        try {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $compiler->convertFile($file);
            self::fail('Invalid container parameter was accepted');
        } catch (\PhpParser\Error|TestError|\TypePhp\Exception\SyntaxError $error) {
            self::assertStringContainsString($message, $error->getMessage());
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public static function invalidDeclarations(): iterable
    {
        foreach (['int8', 'uint8', 'int16', 'uint16', 'int32', 'uint32', 'uint64', 'float32'] as $width) {
            yield "list $width" => ["function f(std::list<$width> \$a) {}", 'does not support fixed-width type'];
            yield "dict $width" => ["function f() { \$a = std::dict<int, $width>(); }", 'does not support fixed-width type'];
        }
        yield 'fixed dict key' => ['function f(std::dict<uint16, int> $a) {}', 'does not support fixed-width type'];
        foreach (['map', 'orderedMap'] as $kind) {
            yield "float32 key $kind" => ["function f() { \$a = std::{$kind}<float32, int>(); }", 'cannot use float32 as a key'];
        }
        foreach ([
            'class C { public uint16 $x; }',
            'class C { function __construct(public int8 $x) {} }',
            '#[Native] class C { function f(uint32 $x) {} }',
            'function f(?uint64 $x) {}',
            'function f(): float32 { return 1.0; }',
            'function f(int16|string $x) {}',
        ] as $declaration) {
            yield $declaration => [$declaration, 'only allowed on Native properties'];
        }
        yield 'fixed callback' => ['function f(std::func<(int8): int> $fn) {}', 'not allowed in std::func'];
        yield 'fixed callback result' => ['function f(std::func<(float): float32> $fn) {}', 'not allowed in std::func'];
        yield 'fixed value mismatch' => [
            'function f(std::vector<uint8> $v) {} function g(std::vector<int8> $v) { f($v); }',
            'std::vector<uint8>, got std::vector<int8>',
        ];
        yield 'fixed key mismatch' => [
            'function f(std::map<uint16, float32> $v) {} function g(std::map<int, float32> $v) { f($v); }',
            'std::map<uint16, float32>, got std::map<int, float32>',
        ];
        yield 'fixed row mismatch' => [
            'function f(std::array<uint16, [2, 2]> $a, std::array<uint8, 2> $v) { $a[1] = $v; }',
            'Cannot assign non-matching',
        ];
        yield 'fixed wrong value' => ['function f(std::vector<int32> $v) { $v[] = "42"; }', 'value must have type'];
        yield 'fixed wrong key' => ['function f(std::map<uint64, int> $v) { $v["2"] = 1; }', 'key must have type'];
        yield 'invalid key' => ['function foo(std::map<float, int> $vec): void {}', 'key only supports int or string'];
        yield 'reference' => ['function foo(std::vector<int> &$vec): void {}', 'does not support reference'];
        yield 'variadic' => ['function foo(std::vector<int> ...$vec): void {}', 'does not support reference'];
        yield 'default' => ['function foo(std::vector<int> $vec = null): void {}', 'does not support reference'];
        yield 'closure' => ['$fn = function(std::vector<int> $vec) {};', 'named function or method'];
        yield 'arrow' => ['$fn = fn(std::vector<int> $vec) => 1;', 'named function or method'];
        yield 'generator' => ['function foo(std::vector<int> $vec) { yield 1; }', 'not supported on generators'];
        $native = '#[Native] class User {} ';
        $consume = $native . 'function consume(std::vector<User> $vec): void {} ';
        yield 'native property' => [$native . 'class State { public std::array<User, 2> $items; }', 'cannot hold Native objects'];
        $state = $native . '#[Native] class State { public static std::map<string, User> $map; } ';
        $holder = $native . '#[Native] class State { public std::vector<User> $items; } ';
        yield 'zend static native container' => [$native . 'class State { public static std::map<int, User> $items; }', 'cannot hold Native objects'];
        yield 'native instance default' => [$native . '#[Native] class State { public std::vector<User> $items = []; }', 'cannot declare defaults'];
        yield 'native instance replace' => [$holder . 'function f(State $s) { $s->items = []; }', 'cannot be replaced'];
        yield 'native instance escape' => [$holder . 'function f(State $s) { var_dump($s->items); }', 'cannot be used as PHP values'];
        yield 'native instance element escape' => [$holder . 'function f(State $s) { $a = []; $a[] = $s->items[0]; }', 'Native objects cannot'];
        yield 'native instance element dynamic argument' => [$holder . 'function f(State $s, $fn) { $fn($s->items[0]); }', 'Native objects cannot'];
        yield 'native foreach dynamic argument' => [
            $holder . 'function f(State $s, $fn) { foreach ($s->items as $item) { $fn($item); } }', 'Native objects cannot',
        ];
        yield 'native after foreach dynamic argument' => [
            $holder . 'function f(State $s, $fn) { foreach ($s->items as $item) {} $fn($item); }', 'Native objects cannot',
        ];
        $grid = $native . '#[Native] class Grid { public std::array<User, [2, 2]> $rows; } ';
        yield 'native row dynamic argument' => [$grid . 'function f(Grid $s, $fn) { $fn($s->rows[0]); }', 'Native array row'];
        yield 'native row return' => [$grid . 'function f(Grid $s): array { return $s->rows[0]; }', 'Native array row'];
        yield 'native row foreach' => [$grid . 'function f(Grid $s) { foreach ($s->rows as $row) {} }', 'Native array row'];
        yield 'native instance element mismatch' => [$holder . 'function f(State $s) { $s->items[] = new stdClass(); }', 'Cannot assign'];
        yield 'native instance parameter mismatch' => [
            $holder . 'function g(std::vector<State> $items) {} function f(State $s) { g($s->items); }', 'matching Native std container',
        ];
        yield 'native instance private' => [
            $native . '#[Native] class State { private std::vector<User> $items; }
                function f(State $s) { $s->items[] = new User(); }', 'Cannot access private property',
        ];
        yield 'native instance dynamic name' => [
            $holder . 'function f(State $s, string $name) { var_dump($s->$name[0]); }', 'Dynamic native object property',
        ];
        yield 'native static default' => [$native . '#[Native] class State { public static std::vector<User> $items = null; }', 'cannot declare defaults'];
        yield 'native static private' => [
            $native . '#[Native] class State { private static std::vector<User> $items; }
                function test() { State::$items[] = new User(); }', 'Cannot access private property',
        ];
        yield 'native static wrong contract' => [
            $state . 'function consume(std::map<int, User> $map) {}
                function test() { consume(State::$map); }', 'matching Native std container',
        ];
        yield 'native static override' => [
            $state . '#[Native] class Child extends State { public static std::map<int, User> $map; }',
            'must be compatible',
        ];
        yield 'native static replace' => [$state . 'function test() { State::$map = []; }', 'cannot be replaced'];
        yield 'native static escape' => [$state . 'function test() { var_dump(State::$map); }', 'cannot be used as PHP values'];
        yield 'native static dynamic' => [$state . 'function test(string $name) { var_dump(State::$$name); }', 'require a named property'];
        yield 'native static iteration alias' => [
            $native . '#[Native] class State { public static std::vector<User> $list; }
                #[Native] class Child extends State {}
                function test() { foreach (Child::$list as $item) { State::$list[] = $item; } }',
            'Cannot structurally modify',
        ];
        yield 'native wrong kind' => [$consume . 'function foo() { $a = std::array<User, 2>(); consume($a); }', 'matching Native std container'];
        yield 'native wrong class' => [$consume . '#[Native] class Child extends User {} function foo() { $v = std::vector<Child>(); consume($v); }', 'matching Native std container'];
        yield 'native mixed' => [$consume . 'function foo($value) { consume($value); }', 'matching Native std container'];
        yield 'native wrong key' => [
            $native . 'function consume(std::map<string, User> $m) {}
                function foo() { $m = std::map<int, User>(); consume($m); }',
            'matching Native std container',
        ];
        yield 'native wrong shape' => [
            $native . 'function consume(std::array<User, [2, 3]> $m) {}
                function foo() { $m = std::array<User, [3, 2]>(); consume($m); }',
            'matching Native std container',
        ];
        yield 'native unpack' => [$consume . 'function foo($args) { consume(...$args); }', 'cannot use argument unpacking'];
        yield 'native callable' => [$consume . 'function foo() { $cb = consume(...); }', 'cannot be converted to Zend closures'];
        yield 'native recovery' => [$native . 'function foo($box) { $m = $box->toStdOrderedMap<int, User>(); }', 'cannot be recovered from a Box'];
        yield 'native array import' => [$native . 'function foo(array $values) { $v = std::vector<User>($values); }', 'Native containers cannot be constructed'];
        yield 'native box import' => [$native . 'function foo($box) { $m = std::map<int, User>($box); }', 'Native containers cannot be constructed'];
        foreach ([
            'return $vec', 'global $vec', 'static $vec', 'array_reverse($vec)',
            'func_get_args()', 'func_get_arg(0)', '$f = "consume"; $f($vec)', '$f = "consume"; $f(...$vec)',
        ] as $body) {
            yield 'native escape ' . $body => [$native . 'function foo(std::vector<User> $vec) { ' . $body . '; }', 'cannot cross a PHP/ZendVM value boundary'];
        }
        $mapParameter = 'std::map<string, User> $map';
        yield 'nested call with mismatched contract' => [
            $native . 'function baz(std::map<int, User> $map) {}
                function bar(' . $mapParameter . ') { baz($map); }',
            'matching Native std container',
        ];
        foreach ([
            'toAny' => '$value = $map->toAny()',
            'std::any' => '$value = std::any($map)',
            'list append' => '$list = std::list<any>(); $list[] = $map',
            'dict write' => '$dict = std::dict<string, any>(); $dict["user"] = $map',
            'list initializer' => '$list = std::list<any>([$map])',
            'dict initializer' => '$dict = std::dict<string, any>(["user" => $map])',
        ] as $case => $body) {
            yield 'native map ' . $case => [
                $native . 'function bar(' . $mapParameter . ') { ' . $body . '; }',
                'cannot cross a PHP/ZendVM value boundary',
            ];
        }
        yield 'reference capture' => ['function foo(std::vector<int> $vec): void { $fn = function() use (&$vec) {}; }', 'cannot be captured by reference'];
        yield 'unset native binding' => ['#[Native] class Item {} function foo(std::vector<Item> $vec): void { unset($vec); }', 'bindings cannot be unset'];
        yield 'replace boxed binding' => ['function foo(std::vector<int> $vec, $other): void { $vec = $other; }', 'bindings cannot be replaced'];
        yield 'incompatible override' => ['class A { public function foo(std::vector<int> $vec): void {} } class B extends A { public function foo(std::vector<float> $vec): void {} }', 'must be compatible'];
        yield 'conflicting abstract traits' => ['trait A { abstract public function foo(std::vector<int> $vec): void; } trait B { abstract public function foo(std::vector<float> $vec): void; } abstract class C { use A, B; }', 'incompatible types'];
    }
}
