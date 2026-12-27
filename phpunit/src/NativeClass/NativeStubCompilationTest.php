<?php

namespace TypePhp\Tests\NativeClass;

use PhpParser\Modifiers;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class NativeStubCompilationTest extends \BaseTest
{
    private const STUB = <<<'PHP'
#[Native]
class Counter {
    public int $value = 10;
    public function add(int $delta): int {}
}

#[Native, CxxInclude(["<map>", "<string>", "<vector>", "<map>"])]
class Store {
    #[CxxType("std::map<std::string, std::vector<int>>")]
    public $items = ["0" => [1, 2]];
    #[CxxType(std\string::class)]
    private $label = "a\0b";
    public int $count = 2;
    public function __construct(int $capacity) {}
    public function size(): int {}
    public static function capacity(int $size = 4): int {}
}

#[Native, CxxExtends("lib::Reader<int, 4>")]
class Reader {}
PHP;

    private function translate(string $source, string $stub = self::STUB, bool $childFirst = false): string
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $base = sys_get_temp_dir() . '/typephp-stub-' . bin2hex(random_bytes(8));
        $input = $base . '.php';
        $declaration = $base . '.stub.php';
        try {
            file_put_contents($input, "<?php\n" . $source);
            file_put_contents($declaration, "<?php\n" . $stub);
            $files = $childFirst ? [$input, $declaration] : [$declaration, $input];
            $translator->addFiles($files);
            $translator->discoverNativeClassDeclarations($files);
            foreach ($files as $file) {
                $translator->prepareFile($file);
            }
            $generated = $translator->convertFile($input);
            self::assertNotNull($generated);
            return file_get_contents($generated);
        } finally {
            unlink($input);
            unlink($declaration);
        }
    }

    public function testStaticStubCallUsesExternalAdapterAndNoReceiver(): void
    {
        global $translator;
        $code = $this->translate('function main(): void { echo Store::capacity(); }', childFirst: true);
        $layout = new \ReflectionMethod($translator, 'genNativeObjectDeclarations');
        $header = $layout->invoke($translator, null, $translator->getClassDef('Store'));
        self::assertStringContainsString('static php::Int capacity(', $header);
        self::assertStringContainsString('typephp_cxx_call("php_store::capacity"', $code);
        self::assertStringContainsString('return php_store::capacity(', $code);
        self::assertStringNotContainsString('php::call(', $code);
    }

    public function testExternalObjectContracts(): void
    {
        $code = $this->translate(<<<'PHP'
function probe(?Item $maybe, BoxedItem $box): void {
    $created = new BoxedItem($maybe);
    acceptItem(item: $maybe);
    $box->store($maybe);
    BoxedItem::set($maybe);
    $a = fetchItem();
    $b = $box->read();
    $c = BoxedItem::get();
    $d = optionalItem($maybe);
}
PHP, <<<'PHP'
#[Native] class Item {}
#[Native] function acceptItem(Item $item): void {}
#[Native] function fetchItem(): Item {}
#[Native] function optionalItem(?Item $item): ?Item {}
#[Native, CxxInclude(["<string>"])]
class BoxedItem {
    #[CxxType("std::string")] private $label;
    public function __construct(Item $item) {}
    public function store(Item $item): void {}
    public static function set(Item $item): void {}
    public function read(): Item {}
    public static function get(): Item {}
}
PHP);
        self::assertSame(4, substr_count($code, 'php::nativeRequireObject(maybe, "Item")'));
        self::assertStringContainsString('php::nativeRequireObject(php_fetchitem(), "Item")', $code);
        foreach (['read', 'get'] as $method) {
            self::assertStringContainsString('php::nativeRequireObject(typephp_cxx_call("php_boxeditem::' . $method . '"', $code);
        }
        self::assertStringContainsString('php_optionalitem(maybe)', $code);
        self::assertStringNotContainsString('nativeRequireObject(php_optionalitem(', $code);
    }

    public function testPhpBaseDispatchToExternalOverrideChecksConcreteContract(): void
    {
        global $translator;
        $this->translate(<<<'PHP'
#[Native] class BaseStore {
    public function put(Item $item): bool { return false; }
    public function read(): Item { return new Item(); }
    public function maybe(?Item $item): ?Item { return null; }
}
PHP, <<<'PHP'
#[Native] class Item {}
#[Native] class Special extends BaseStore {
    public function put(Item $item): bool {}
    public function read(): Item {}
    public function maybe(?Item $item): ?Item {}
}
PHP);
        $runtime = new \ReflectionMethod($translator, 'genNativeObjectRuntimeDefinition');
        $code = $runtime->invoke($translator, $translator->getClassDef('Special'));
        self::assertStringContainsString('this->put(php::nativeRequireObject(item, "Item"))', $code);
        self::assertStringContainsString('php::nativeRequireObject(typephp_cxx_call("php_special::read"', $code);
        self::assertStringContainsString('return this->maybe(item);', $code);
        self::assertStringNotContainsString('nativeRequireObject(typephp_cxx_call("php_special::maybe"', $code);
    }

    /** @dataProvider invalidNativeOverrides */
    public function testRejectsIncompatibleNullableOverride(string $parent, string $child, bool $stub): void
    {
        $base = "#[Native] class Item {}\n#[Native] class BaseStore { $parent }";
        $derived = "\n#[Native] class ChildStore extends BaseStore { $child }";
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('must be compatible');
        $this->translate($stub ? 'function main(): void {}' : $derived, $stub ? $base . $derived : $base);
    }

    public static function invalidNativeOverrides(): array
    {
        $cases = [];
        foreach ([false, true] as $stub) {
            $cases[] = ['public function put(?Item $v): void {}', 'public function put(Item $v): void {}', $stub];
            $cases[] = ['public function get(): Item {}', $stub ? 'public function get(): ?Item {}' : 'public function get(): ?Item { return null; }', $stub];
            $cases[] = ['public Item $item;', 'public ?Item $item;', $stub];
            $cases[] = ['public static ?Item $item;', 'public static Item $item;', $stub];
        }
        return $cases;
    }

    public function testNativeContainerParameterRequiresExactStubContract(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Expected a matching Native std container');
        $this->translate(
            'function main(): void { $v = std::array<Item, [3]>(); Store::load($v); }',
            '#[Native] class Item {}
             #[Native] class Store { public static function load(std::array<Item, [2]> $v): void {} }',
        );
    }

    public function testLocalStubStillRequiresAnExplicitParameterType(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No type for items');
        $this->translate('function main(): void {}', '#[Native] function load($items): void {}');
    }

    /** @dataProvider invalidDirectCalls */
    public function testRejectsDynamicNativeCall(string $body, string $error): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($error);
        $this->translate('#[Native] function restricted(int $x): int { return $x; } function main(): void { '
            . $body . ' }');
    }

    public static function invalidDirectCalls(): array
    {
        return [
            ['Store::size();', 'cannot be called statically'],
            ['$m = "capacity"; Store::$m();', 'Dynamic method names'],
            ['$f = Store::capacity(...);', 'cannot be converted to Zend closures'],
            ['$f = restricted(...);', 'cannot be converted to Zend closures'],
            ['$args = [1]; restricted(...$args);', 'requires dynamic dispatch'],
            ['$args = [1]; Store::capacity(...$args);', 'requires dynamic dispatch'],
        ];
    }

    public function testNativeEntryCannotBypassZendStackInitialization(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('main() cannot be #[Native]');
        $this->translate('#[Native] function main(): void {}');
    }

    public function testNamespacedNativeFunctionIsExcludedFromArginfo(): void
    {
        global $translator;
        $code = $this->translate('namespace Math; #[\Native] function add(int $x): int { return $x + 1; }');
        self::assertTrue($translator->isNativeFunctionForStub('Math\add'));
        self::assertStringContainsString('php_math__add(', $code);
        self::assertStringNotContainsString('ZEND_FUNCTION(', $code);
    }

    public function testCxxAttributesAloneImplyNativeAcrossFiles(): void
    {
        global $translator;
        $this->translate('function consume(HeaderOnly $a, Reader $b): void {}', <<<'PHP'
use CxxInclude as Headers;
#[Headers(["<string>"])] class HeaderOnly { public int32 $count = 0; }
#[CxxExtends("lib::Reader")] class Reader {}
PHP, true);
        self::assertTrue($translator->isNativeClassForStub('HeaderOnly'));
        self::assertTrue($translator->isNativeClassForStub('Reader'));
        self::assertFalse($translator->getClassDef('HeaderOnly')->nativeStub->isCxxNative());
        self::assertTrue($translator->getClassDef('Reader')->nativeStub->isCxxNative());
    }

    public function testCxxAttributesStillRequireAStub(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('CxxInclude requires a class in .stub.php');
        $this->translate('#[CxxInclude(["<string>"])] class LocalClass {}', '');
    }

    /** @dataProvider invalidStaticDeclarations */
    public function testInvalidStaticDeclaration(string $source, string $error): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($error);
        $this->translate($source);
    }

    public static function invalidStaticDeclarations(): array
    {
        return [
            ['#[Native] class A { public static function f(): void { echo $this->x; } }', 'Cannot use $this'],
            ['#[Native] class A { public static function __construct() {} }', 'cannot be static'],
            ['#[Native] class A { private static function f(): void {} } function main(): void { A::f(); }', 'not accessible'],
            ['#[Native] class A { public static function f(): void {} } function main(): void { A::missing(); }', 'has no method'],
            ['#[Native] function gen() { yield 1; }', 'Native functions cannot be generators'],
        ];
    }

    public function testMixedStubsUseDistinctLayoutsAndDirectCalls(): void
    {
        global $translator;
        $code = $this->translate('function main(): void { $s = new Store(2); echo $s->size(); }');
        $store = $translator->getClassDef('Store');
        $counter = $translator->getClassDef('Counter');
        $reader = $translator->getClassDef('Reader');
        self::assertSame(0, $counter->flags & Modifiers::FINAL);
        self::assertTrue((bool) ($store->flags & Modifiers::FINAL));
        self::assertTrue((bool) ($reader->flags & Modifiers::FINAL));
        self::assertSame('', $reader->extends);
        self::assertSame(['<map>', '<string>', '<vector>'], $store->nativeStub->headers);
        self::assertStringContainsString('typephp_cxx_call("php_store::__construct"', $code);
        self::assertStringContainsString('typephp_cxx_call("php_store::size"', $code);

        $layout = new \ReflectionMethod($translator, 'genNativeObjectDeclarations');
        $runtime = new \ReflectionMethod($translator, 'genNativeObjectRuntimeDefinition');
        $header = $layout->invoke($translator, null, $store);
        self::assertStringContainsString('class php_store final {', $header);
        self::assertStringContainsString('~php_store() = default;', $header);
        self::assertStringContainsString('std::is_nothrow_destructible_v<php_store>', $header);
        self::assertStringContainsString('php_store(const php_store &) = delete;', $header);
        self::assertStringContainsString('items{{"0", {1, 2}}}', $header);
        self::assertStringContainsString('std::string("a\000b", 3)', $header);
        self::assertStringNotContainsString('__construct(', $header);
        self::assertStringContainsString('final : public lib::Reader<int, 4>', $layout->invoke($translator, null, $reader));
        $gc = $runtime->invoke($translator, $store);
        self::assertStringContainsString('php_store__gc_destroy', $gc);
        self::assertStringNotContainsString('initialize_fields', $gc);
        self::assertStringNotContainsString('php_store::size(', $gc);
        self::assertStringContainsString('inline const php::NativeTypeDescriptor php_counter__type', $runtime->invoke($translator, $counter));
    }

    /** @dataProvider invalidUsage */
    public function testInvalidUsage(string $body, string $message): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($message);
        $this->translate('function main(): void { $s = new Store(2); ' . $body . ' }');
    }

    public static function invalidUsage(): array
    {
        $cases = [];
        foreach (['echo $s->items;', '$s->items = 1;', '$s->items++;', '$s->items += 1;',
            'isset($s->items);', 'unset($s->items);', 'echo $s->items[0];',
            'foreach ($s->items as $v) {}', '$x = &$s->items;'] as $body) {
            $cases[$body] = [$body, 'opaque C++ field cannot be accessed from PHP'];
        }
        $cases['clone'] = ['$copy = clone $s;', 'cannot be cloned'];
        $cases['constructor'] = ['$s->__construct(1);', 'Explicit calls to native object constructors'];
        return $cases;
    }

    /** @dataProvider inheritanceOrders */
    public function testRejectsPhpChild(bool $childFirst): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('cannot extend final class');
        $this->translate('#[Native] class Child extends Reader {}', childFirst: $childFirst);
    }

    public static function inheritanceOrders(): array
    {
        return [[true], [false]];
    }

    public function testRejectsSubclassInStub(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('cannot extend final class');
        $this->translate('function main(): void {}', self::STUB . "\n#[Native] class Child extends Store {}");
    }

    public function testMissingLocalHeaderIsDiagnosedInStub(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Cannot resolve local header');
        $this->translate('function main(): void {}', '#[Native, CxxInclude(["no_such_native_header.h"])] class Bad {}');
    }

    public function testOpaqueDefaultsRespectConstantVisibility(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Limits::HIDDEN');
        $this->translate('function main(): void {}', <<<'PHP'
            #[Native] class Limits { private const HIDDEN = 2; }
            #[Native] class Bad {
                #[CxxType("std::map<int, int>")]
                public $entries = [Limits::HIDDEN => 42];
            }
            PHP);
    }

    public function testNestedConstantIsEvaluatedInItsDeclaringClass(): void
    {
        global $translator;
        $this->translate('function main(): void {}', <<<'PHP'
            #[Native] class Limits {
                private const START = 2;
                public const END = self::START + 2;
            }
            #[Native] class Good {
                #[CxxType("int")]
                private $limit = Limits::END;
            }
            PHP);
        self::assertSame('4', $translator->getClassDef('Good')->getProperty('limit')->default);
    }

    /** @dataProvider invalidStubs */
    public function testInvalidStub(string $declaration, string $message): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($message);
        $this->translate('function main(): void {}', '#[Native] class Bad { ' . $declaration . ' }');
    }

    public static function invalidStubs(): array
    {
        return [
            ['public function f(): int { return 1; }', 'empty bodies'],
            ['public function items(): std::dict<string, Bad> {}', 'Typed PHP arrays cannot hold Native objects'],
            ['public function set(std::list<Bad> $items): void {}', 'Typed PHP arrays cannot hold Native objects'],
            ['#[CxxType("int")] public $class;', 'reserved C++ field'],
            ['#[CxxType("std::array<int, 3>")] public $data = [1];', 'length must match'],
            ['#[CxxType("std::string")] public $data = null;', 'Expected a string default'],
            ['#[CxxType("std::vector<int>")] public $data = 2;', 'Expected an array literal'],
            ['#[CxxType("std::map<::std::string, int>")] public $data = [1 => 3];', 'Map key does not match'],
            ['#[CxxType("std::vector<int>")] public $data = [0 => 1, 2];', 'consecutive integer keys'],
            ['#[CxxType("std::map<std::string, int>")] public $data = ["a" => 1, "a" => 2];', 'duplicate map key'],
            ['#[CxxType("uint8_t")] public $data = 256;', 'out of range'],
            ['#[CxxType("uint8_t")] public $data = 1.5;', 'Invalid scalar default'],
            ['#[CxxType("int")] public $data = 2147483648;', 'out of range'],
            ['#[CxxType("std::string")] public static $data;', 'untyped instance property'],
            ['#[CxxType("std::string")] public string $data;', 'untyped instance property'],
        ];
    }
}
