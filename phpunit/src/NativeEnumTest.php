<?php

use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class NativeEnumTest extends BaseTest
{
    /** @dataProvider invalidPrograms */
    public function testBoundaryChecks(string $body, string $declarations = ''): void
    {
        $source = '<?php #[Native] enum E: int { case A = 0; } #[Native] enum F: int { case A = 0; } '
            . $declarations . ' function main(): void { ' . $body . ' }';
        $this->expectException(TestError::class);
        $this->translate(['bad.php' => $source]);
    }

    public static function invalidPrograms(): iterable
    {
        yield 'enum object default' => ['', 'class C { public object $value = E::A; }'];
        yield 'direct cast' => ['$v = (int) E::A;'];
        yield 'cast array' => ['$v = (array) E::A;'];
        yield 'static local' => ['static $v = E::A;'];
        yield 'echo' => ['echo E::A;'];
        yield 'is object' => ['is_object(E::A);'];
        yield 'attribute' => ['', '#[Example(E::A)] class C {}'];
        yield 'boxed variable' => ['$v = std::any(E::A);'];
        yield 'different container' => ['$v = std::vector<E>(); $v[] = F::A;'];
        yield 'container property' => ['', 'class C { public std::vector<E> $items; }'];
        yield 'anonymous class property' => ['$v = new class { public E $state; };'];
        yield 'different types' => ['$v = E::A; $v = F::A;'];
        yield 'different arguments' => ['take(F::A);', 'function take(E $value): void {}'];
        yield 'different enum default' => ['', 'function take(E $value = F::A): void {}'];
        yield 'different enum switch' => ['switch (E::A) { case F::A: break; }'];
        yield 'duplicate enum switch label' => ['switch (E::A) { case E::A: break; case E::A: break; }'];
        yield 'variadic arguments' => ['take(E::A);', 'function take(mixed ...$values): void {}'];
        yield 'Zend constructor' => ['', 'class Z { public function __construct(E $value) {} }'];
        yield 'Zend method result into PHP array' => ['$obj = new Z(); $v = [$obj->result()];', 'class Z { public function result(): E { return E::A; } }'];
        yield 'dynamic method argument' => ['$obj = new Z(); $fn = "run"; $obj->$fn(E::A);', 'class Z { public function run(mixed $v): void {} }'];
        yield 'generator yield' => ['', 'function generate(): Generator { yield E::A; }'];
        yield 'array from cases' => ['$v = E::cases(); $data = [$v];'];
        yield 'cases change enum after unset' => ['$v = E::cases(); unset($v); $v = F::cases();'];
        yield 'cases replace different vector' => ['$v = std::vector<int>(); $v = E::cases();'];
        yield 'cases mixed selection' => ['$v = match (1) { 1 => E::cases(), default => F::cases() };'];
        yield 'cases rebind during foreach' => ['$v = E::cases(); foreach ($v as $e) { $v = E::cases(); }'];
        yield 'cases global' => ['global $v; $v = E::cases();'];
        yield 'cases assignment expression' => ['echo count($v = E::cases());'];
        yield 'static enum container on Zend class' => ['', 'class Z { public static std::map<int, E> $values; }'];
        yield 'mixed argument' => ['take(E::A);', 'function take(mixed $value): void {}'];
        yield 'interface argument' => ['take(E::A);', 'function take(UnitEnum $value): void {}'];
        yield 'mixed return' => ['', 'function leak(): mixed { return E::A; }'];
        yield 'array' => ['$arr = [E::A];'];
        yield 'array append' => ['$arr = []; $arr[] = E::A;'];
        yield 'key' => ['$arr = [E::A => 1];'];
        yield 'property' => ['', 'class C { public E $value; }'];
        yield 'property default' => ['', 'class C { public mixed $value = E::A; }'];
        yield 'constant' => ['', 'class C { const VALUE = E::A; }'];
        yield 'global constant' => ['', 'const VALUE = E::A;'];
        yield 'mixed default' => ['', 'function take(mixed $value = E::A): void {}'];
        yield 'builtin' => ['var_dump(E::A);'];
        yield 'optimized builtin' => ['strlen(E::A);'];
        yield 'dynamic' => ['$fn = "var_dump"; $fn(E::A);'];
        yield 'capture' => ['$v = E::A; $arr = [function () use ($v): int { return $v->value; }];'];
        yield 'clone' => ['clone E::A;'];
        yield 'new' => ['$v = new E();'];
        yield 'wrong backing' => ['E::from("0");'];
        yield 'immutable' => ['$e = E::A; $e->value = 1;'];
        yield 'mixed match' => ['$a = match (1) { 1 => E::A, default => F::A };'];
        yield 'element into Zend' => ['$v = std::vector<E>(); $v[] = E::A; var_dump($v[0]);'];
        yield 'container' => ['$v = std::vector<E>(); $arr = [$v];'];
        yield 'typed array' => ['$v = std::list<E>();'];
        yield 'cases' => ['var_dump(E::cases());'];
        yield 'anonymous class body' => ['$v = new class { public function read() { return E::A; } };'];
        yield 'assign nested array' => ['$arr = ["k" => [E::A]];'];
        yield 'array default' => ['', 'class C { public array $v = [E::A]; }'];
        yield 'dynamic method' => ['$e = E::A; $method = "foo"; $e->$method();'];
        yield 'dynamic factory' => ['$fn = E::from(...);'];
        yield 'reference return' => ['', 'function &getE(): E { return E::A; }'];
        yield 'reference param' => ['', 'function take(E &$e): void {}'];
        yield 'nullable assignment to nonnullable field' => ['$obj = new BoxE(); $obj->a = null;', '#[Native] class BoxE { public E $a; }'];
        yield 'enum property on Zend class' => ['', 'class Z { public static ?E $a; }'];
        yield 'reflection' => ['$ref = new ReflectionClass(E::class);'];
        yield 'global' => ['global $e; $e = E::A;'];
        yield 'reference' => ['$v = E::A; $a =& $v;'];
        yield 'callable' => ['$v = take(...);', 'function take(E $e): void {}'];
        yield 'dynamic name' => ['$name = "A"; $v = E::{$name};'];
    }

    public function testRebindableCasesAreUntracedNativeVectors(): void
    {
        $code = $this->translate(['cases.php' => <<<'PHP'
            <?php
            #[Native] enum Mode { case On; case Off; }
            function check(bool $bind): void {
                if ($bind) { $v = Mode::cases(); }
                $v = Mode::cases();
                unset($v);
            }
            PHP]);
        self::assertMatchesRegularExpression('/NativeContainerSlot<php::StdVector<[^>]+>, false, true> v_ref;/', $code);
        self::assertStringNotContainsString('NativeContainerRootFrame<', $code);
        self::assertStringNotContainsString('StdContainerBox<', $code);
        self::assertStringContainsString('v_ref.reset()', $code);
    }

    public function testMatchFallbacksAreInsideEnumSwitches(): void
    {
        $code = $this->translate(['match.php' => <<<'PHP'
            <?php
            #[Native]
            enum Mode {
                case Normal;
                case Fast;
                case Slow;

                public function label(): string {
                    return match ($this) {
                        default => 'D',
                        self::Fast => 'F',
                        self::Slow => 'S',
                    };
                }

                public function partial(): int {
                    return match ($this) { self::Fast => 1 };
                }
            }
            PHP]);

        preg_match_all('/^([ \t]*)switch \(this_\) \{\R(.*?)^\1\}/ms', $code, $switches);
        self::assertCount(2, $switches[2]);
        foreach ($switches[2] as $body) {
            self::assertSame(1, substr_count($body, 'default:'));
        }
        self::assertStringNotContainsString('UnhandledMatchError', $switches[2][0]);
        self::assertStringContainsString('UnhandledMatchError', $switches[2][1]);
    }

    public function testCrossFileNativeSignature(): void
    {
        $code = $this->translate([
            'use.php' => '<?php namespace App; use Model\\Code as C; function read(C $v): string { return $v->name; }'
                . ' function run(): string { $s = C::Ok; return read($s); }',
            'type.php' => '<?php namespace Model; #[\\Native] enum Code { case Ok; }',
        ]);
        self::assertStringContainsString('typephp_enum_', $code);
        foreach (['php::getEnumCase(', 'php::NativeRootSlot', 'zend_register_internal_enum(', 'php::nativeGcRequireObject('] as $symbol) {
            self::assertStringNotContainsString($symbol, $code);
        }
    }

    private function translate(array $sources): string
    {
        global $translator;
        $root = sys_get_temp_dir() . '/typephp-native-enum-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $files = [];
            foreach ($sources as $name => $code) {
                $files[] = $file = $root . '/' . $name;
                file_put_contents($file, $code);
            }
            $translator = CompilerTest::create($root);
            $translator->addFiles($files);
            $translator->discoverNativeClassDeclarations($files);
            foreach ($files as $file) {
                $translator->prepareFile($file);
            }
            $cpp = '';
            foreach ($files as $file) {
                $cpp .= file_get_contents($translator->convertFile($file));
            }
            return $cpp;
        } finally {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
}
