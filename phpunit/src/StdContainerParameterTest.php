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
        self::assertStringContainsString('StdVector(', $code);
        self::assertStringContainsString('StdArray(', $code);
        self::assertStringContainsString('StdMap(', $code);
        self::assertStringContainsString('StdOrderedMap(', $code);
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
        } catch (TestError|\TypePhp\Exception\SyntaxError $error) {
            self::assertStringContainsString($message, $error->getMessage());
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public static function invalidDeclarations(): iterable
    {
        yield 'mixed conflict' => ['function foo(#[StdVector(Type::Int)] mixed $vec): void {}', 'a PHP type cannot also be declared'];
        yield 'array conflict' => ['function foo(#[StdMap(Type::Int, Type::Int)] array $vec): void {}', 'a PHP type cannot also be declared'];
        yield 'duplicate' => ['function foo(#[StdVector(Type::Int), StdVector(Type::Int)] $vec): void {}', 'cannot be repeated'];
        yield 'two containers' => ['function foo(#[StdVector(Type::Int), StdMap(Type::Int, Type::Int)] $vec): void {}', 'cannot be applied to the same declaration'];
        yield 'missing type' => ['function foo(#[StdVector] $vec): void {}', 'expects 1 type argument'];
        yield 'vector size' => ['function foo(#[StdVector(Type::Int, 3)] $vec): void {}', 'expects 1 type argument'];
        yield 'array missing dimensions' => ['function foo(#[StdArray(Type::Int)] $value): void {}', 'expects an element type'];
        yield 'array empty dimensions' => ['function foo(#[StdArray(Type::Int, [])] $value): void {}', 'dimensions cannot be empty'];
        yield 'array dynamic dimensions' => ['function foo(#[StdArray(Type::Int, SIZE)] $value): void {}', 'expects an integer size'];
        yield 'array keyed dimensions' => ['function foo(#[StdArray(Type::Int, [0 => 2])] $value): void {}', 'positional array'];
        yield 'array negative dimension' => ['function foo(#[StdArray(Type::Int, [-1])] $value): void {}', 'integer literals'];
        yield 'map missing value' => ['function foo(#[StdMap(Type::Int)] $vec): void {}', 'expects 2 type argument'];
        yield 'invalid key' => ['function foo(#[StdMap(Type::Float, Type::Int)] $vec): void {}', 'key only supports Type::Int or Type::String'];
        yield 'literal argument' => ['function foo(#[StdVector("int")] $vec): void {}', 'expects a Type constant'];
        yield 'named argument' => ['function foo(#[StdVector(valueType: Type::Int)] $vec): void {}', 'requires positional type arguments'];
        yield 'reference' => ['function foo(#[StdVector(Type::Int)] &$vec): void {}', 'does not support reference'];
        yield 'variadic' => ['function foo(#[StdVector(Type::Int)] ...$vec): void {}', 'does not support reference'];
        yield 'default' => ['function foo(#[StdVector(Type::Int)] $vec = null): void {}', 'does not support reference'];
        yield 'closure' => ['$fn = function(#[StdVector(Type::Int)] $vec) {};', 'named function or method parameters'];
        yield 'arrow' => ['$fn = fn(#[StdVector(Type::Int)] $vec) => 1;', 'named function or method parameters'];
        yield 'wrong target' => ['#[StdVector(Type::Int)] function foo(): void {}', 'can only be applied'];
        yield 'generator' => ['function foo(#[StdVector(Type::Int)] $vec) { yield 1; }', 'not supported on generators'];
        $native = '#[Native] class User {} ';
        $consume = $native . 'function consume(#[StdVector(User::class)] $vec): void {} ';
        yield 'native box' => [$native . 'function foo(#[StdVector(User::class)] box $vec): void {}', 'cannot be declared as box'];
        yield 'native property' => [$native . 'class State { #[StdArray(User::class, 2)] public $items; }', 'cannot hold Native objects'];
        $state = $native . '#[Native] class State { #[StdMap(Type::String, User::class)] public static $map; } ';
        yield 'native instance container' => [$native . '#[Native] class State { #[StdVector(User::class)] public $items; }', 'cannot hold Native objects'];
        yield 'native static box' => [$native . '#[Native] class State { #[StdVector(User::class)] public static box $items; }', 'cannot be declared as box'];
        yield 'native static default' => [$native . '#[Native] class State { #[StdVector(User::class)] public static $items = null; }', 'cannot declare defaults'];
        yield 'native static private' => [
            $native . '#[Native] class State { #[StdVector(User::class)] private static $items; }
                function test() { State::$items[] = new User(); }', 'Cannot access private property',
        ];
        yield 'native static wrong contract' => [
            $state . 'function consume(#[StdMap(Type::Int, User::class)] $map) {}
                function test() { consume(State::$map); }', 'matching Native std container',
        ];
        yield 'native static override' => [
            $state . '#[Native] class Child extends State { #[StdMap(Type::Int, User::class)] public static $map; }',
            'must be compatible',
        ];
        yield 'native static replace' => [$state . 'function test() { State::$map = []; }', 'cannot be replaced'];
        yield 'native static escape' => [$state . 'function test() { var_dump(State::$map); }', 'cannot be used as PHP values'];
        yield 'native static dynamic' => [$state . 'function test(string $name) { var_dump(State::$$name); }', 'require a named property'];
        yield 'native static iteration alias' => [
            $native . '#[Native] class State { #[StdVector(User::class)] public static $list; }
                #[Native] class Child extends State {}
                function test() { foreach (Child::$list as $item) { State::$list[] = $item; } }',
            'Cannot structurally modify',
        ];
        yield 'native wrong kind' => [$consume . 'function foo() { $a = std::array(User::class, 2); consume($a); }', 'matching Native std container'];
        yield 'native wrong class' => [$consume . '#[Native] class Child extends User {} function foo() { $v = std::vector(Child::class); consume($v); }', 'matching Native std container'];
        yield 'native mixed' => [$consume . 'function foo($value) { consume($value); }', 'matching Native std container'];
        yield 'native wrong key' => [
            $native . 'function consume(#[StdMap(Type::String, User::class)] $m) {}
                function foo() { $m = std::map(Type::Int, User::class); consume($m); }',
            'matching Native std container',
        ];
        yield 'native wrong shape' => [
            $native . 'function consume(#[StdArray(User::class, [2, 3])] $m) {}
                function foo() { $m = std::array(std::array(User::class, 2), 3); consume($m); }',
            'matching Native std container',
        ];
        yield 'native unpack' => [$consume . 'function foo($args) { consume(...$args); }', 'cannot use argument unpacking'];
        yield 'native callable' => [$consume . 'function foo() { $cb = consume(...); }', 'cannot be converted to Zend closures'];
        yield 'native recovery' => [$native . 'function foo($box) { $m = $box->toStdOrderedMap(Type::Int, User::class); }', 'cannot be recovered from a Box'];
        foreach ([
            'return $vec', 'global $vec', 'static $vec', 'array_reverse($vec)',
            'func_get_args()', 'func_get_arg(0)', '$f = "consume"; $f($vec)', '$f = "consume"; $f(...$vec)',
        ] as $body) {
            yield 'native escape ' . $body => [$native . 'function foo(#[StdVector(User::class)] $vec) { ' . $body . '; }', 'cannot cross a PHP/ZendVM value boundary'];
        }
        $mapParameter = '#[StdMap(Type::String, User::class)] $map';
        yield 'nested call with mismatched contract' => [
            $native . 'function baz(#[StdMap(Type::Int, User::class)] $map) {}
                function bar(' . $mapParameter . ') { baz($map); }',
            'matching Native std container',
        ];
        foreach ([
            'toAny' => '$value = $map->toAny()',
            'std::any' => '$value = std::any($map)',
            'StdList append' => '$list = std::list(Type::Any); $list[] = $map',
            'StdDict write' => '$dict = std::dict(Type::String, Type::Any); $dict["user"] = $map',
            'StdList initializer' => '$list = std::list([$map])',
            'StdDict initializer' => '$dict = std::dict(["user" => $map])',
        ] as $case => $body) {
            yield 'native map ' . $case => [
                $native . 'function bar(' . $mapParameter . ') { ' . $body . '; }',
                'cannot cross a PHP/ZendVM value boundary',
            ];
        }
        yield 'reference capture' => ['function foo(#[StdVector(Type::Int)] $vec): void { $fn = function() use (&$vec) {}; }', 'cannot be captured by reference'];
        yield 'unset binding' => ['function foo(#[StdVector(Type::Int)] $vec): void { unset($vec); }', 'bindings cannot be unset'];
        yield 'replace boxed binding' => ['function foo(#[StdVector(Type::Int)] $vec, $other): void { $vec = $other; }', 'bindings cannot be replaced'];
        yield 'incompatible override' => ['class A { public function foo(#[StdVector(Type::Int)] $vec): void {} } class B extends A { public function foo(#[StdVector(Type::Float)] $vec): void {} }', 'must be compatible'];
        yield 'conflicting abstract traits' => ['trait A { abstract public function foo(#[StdVector(Type::Int)] $vec): void; } trait B { abstract public function foo(#[StdVector(Type::Float)] $vec): void; } abstract class C { use A, B; }', 'incompatible types'];
    }
}
