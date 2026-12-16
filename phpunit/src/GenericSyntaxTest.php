<?php

use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\TestError;
use TypePhp\Generator\LibraryImportStubGenerator;
use TypePhp\Syntax\Node\GenericCall;
use TypePhp\Syntax\Node\GenericType;
use TypePhp\Syntax\ParserFactory;

final class GenericSyntaxTest extends BaseTest
{
    public function testDialectPositionsAndPhpOperators(): void
    {
        foreach (['8.4', '8.5'] as $version) {
            $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString($version));
            $source = <<<'PHP'
<?php
function apply(std::func<(string): int> $fn): std::list<int> {
    return std::list<int>([$fn("ok")]);
}
$grid = \std::array<int, [3, 4]>();
$s = (string) $n;
$b = std::map < 3 && CONST_A > 1;
$c = 1 << 2 >> 1;
PHP;
            $ast = $parser->parse($source);
            $signature = $ast[0]->params[0]->type;
            self::assertInstanceOf(GenericType::class, $signature);
            self::assertSame('string', $signature->arguments[0]->toString());
            self::assertSame('int', $signature->result->toString());
            self::assertInstanceOf(GenericCall::class, $ast[0]->stmts[0]->expr);
            $grid = $ast[1]->expr->expr;
            self::assertSame(5, $grid->getStartLine());
            self::assertSame('\std::array<int, [3, 4]>()', substr($source, $grid->getStartFilePos(),
                $grid->getEndFilePos() - $grid->getStartFilePos() + 1));
            self::assertInstanceOf(Expr\Cast\String_::class, $ast[2]->expr->expr);
            self::assertInstanceOf(Expr\BinaryOp\BooleanAnd::class, $ast[3]->expr->expr);
            self::assertInstanceOf(Expr\BinaryOp\ShiftRight::class, $ast[4]->expr->expr);
        }
    }

    #[DataProvider('invalidSyntax')]
    public function testInvalidSyntax(string $statement): void
    {
        $this->expectException(Error::class);
        (new ParserFactory(true))->createForHostVersion()->parse('<?php ' . $statement);
    }

    public static function invalidSyntax(): iterable
    {
        foreach ([
            'std::array<int>()', 'std::array<int, [0 => 2]>()', 'std::vector<"int">()',
            'std::list<int, string>()', 'std::dict<int, string, bool>()', 'std::orderedMap<int>()',
            'std::array<int, 3, 4>()', 'std::array<int, []>()', 'std::array<int, [$n, 4]>()',
            'std::array<int, [2 + 1, 4]>()', 'std::array<int, -1>()', 'std::vector<int, string>()',
            'std::map<int>()', 'std::dict<string, 3>()', 'std::list<int>(...$args)',
            'std::vector<std::list<int>>()', 'std::array<std::array<int, 4>, 3>()',
            'std::func<(int): int>()', 'std::vector<int>(1, 2)',
        ] as $expr) {
            yield $expr => ['$v = ' . $expr . ';'];
        }
        foreach (['array', 'vector', 'map', 'orderedMap', 'list', 'dict'] as $kind) {
            yield "legacy $kind factory" => ["std::{$kind}(Type::Int);"];
            yield "implicit $kind initializer" => ["std::{$kind}([1]);"];
        }
        yield 'closure parameter' => ['$fn = fn(std::list<int> $x) => 1;'];
        yield 'reference return' => ['function &f(): std::list<int> {}'];
    }

    public function testPhpLibraryStubPreservesTypesAndClassAliases(): void
    {
        $this->withSource(<<<'PHP'
namespace Example;
use Example\User as Item;
class User {}
function copyMap(std::map<int, Item> $items): std::map<int, Item> { return $items; }
function callIt(std::func<(string): int> $fn): int { return $fn('hi'); }
PHP, function (CompilerTest $compiler, string $file): void {
            $generator = new LibraryImportStubGenerator(
                (new ReflectionProperty($compiler, 'parser'))->getValue($compiler),
                (new ReflectionProperty($compiler, 'printer'))->getValue($compiler),
            );
            $stub = $generator->generate([$file], []);
            self::assertStringContainsString('StdReturn(', $stub);
            self::assertStringContainsString('StdSignature(', $stub);
            self::assertSame(2, substr_count($stub, '\Example\User::class'));
            self::assertNotEmpty((new PhpParser\ParserFactory())->createForHostVersion()->parse($stub));
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $compiler->convertFile($file);
        });
    }

    private function withSource(string $source, callable $check): void
    {
        global $translator;
        $directory = sys_get_temp_dir() . '/generic-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/generic.php';
        file_put_contents($file, '<?php ' . $source);
        try {
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $check($translator, $file);
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    #[DataProvider('invalidPrograms')]
    public function testRejectsIncompatibleContracts(string $source, string $expected): void
    {
        try {
            $this->withSource($source, static function (CompilerTest $compiler, string $file): void {
                $compiler->addFiles([$file]);
                $compiler->prepareFile($file);
                $compiler->convertFile($file);
            });
            self::fail('Incompatible contract was accepted');
        } catch (TestError|SyntaxError $error) {
            self::assertStringContainsString($expected, $error->getMessage());
        }
    }

    public static function invalidPrograms(): iterable
    {
        yield 'shape' => ['function f() { $a = std::array<int,[2,3]>([[1,2],[3,4]]); }', 'declared dimensions'];
        yield 'overflow' => ['function f() { $a = std::array<int,[9223372036854775807,2]>(); }', 'too large'];
        yield 'key type' => ['function f() { $a = std::map<string,int>([3 => 4]); }', 'initializer keys'];
        yield 'dict key' => ['function f() { $a = std::dict<string,int>([3]); }', 'explicit key'];
        yield 'list value' => ['function f() { $a = std::list<int>(["a"]); }', 'declared element type'];
        yield 'vector value' => ['function f() { $a = std::vector<int>([1, 2.5]); }', 'declared element type'];
        foreach (['Array', 'Vector', 'Map', 'OrderedMap', 'List', 'Dict'] as $kind) {
            yield "legacy $kind parameter" => ['function f(#[Std' . $kind . '] $x) {}', 'has been removed'];
            yield "legacy $kind property" => ['class C { #[Std' . $kind . '] public $x; }', 'has been removed'];
        }
        yield 'legacy attribute alias' => ['use StdVector as V; function f(#[V] $x) {}', 'has been removed'];
        yield 'unpacked box type' => ['function f($x, $args) { $v = $x->toStdVector(...$args); }', 'positional type arguments'];
        yield 'named box type' => ['function f($x) { $v = $x->toStdMap(key: Type::Str, value: Type::Int); }', 'positional type arguments'];
        yield 'wrong return' => ['function f(): std::array<int,[2,3]> { return std::array<int,[3,2]>(); }', 'matching'];
        yield 'missing return' => ['function f(bool $v): std::vector<int> { if ($v) { return std::vector<int>(); } }', 'All normal paths'];
        yield 'wrong PHP array' => ['function f(): std::list<int> { return std::dict<int,int>(); }', 'identical'];
        yield 'native escape' => ['#[Native] class Item {} function f(): std::vector<Item> { return std::vector<Item>(); }', 'GC root'];
        yield 'callback argument' => ['function f(std::func<(int): int> $cb) { $cb("x"); }', 'argument type'];
        yield 'callback count' => ['function f(std::func<(): void> $cb) { $cb(1); }', 'argument count'];
        yield 'callback mismatch' => ['function f(std::func<(int): int> $cb) {} function g() { f(fn(int $n): string => "x"); }', 'matching callback'];
        yield 'dynamic' => ['function f(std::func<(): void> $cb) {} function g($cb) { f($cb); }', 'matching callback'];
    }
}
