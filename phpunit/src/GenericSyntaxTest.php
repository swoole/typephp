<?php

use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\TestError;
use TypePhp\Generator\LibraryImportStubGenerator;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Syntax\Node\GenericCall;
use TypePhp\Syntax\Node\GenericConversion;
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
function change(std::func<(int &, string, bool&): int> $fn): void {}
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
            $params = $ast[5]->params[0]->type->arguments;
            self::assertSame([true, false, true], array_map(
                static fn($type) => $type->getAttribute('byRef', false), $params,
            ));
        }
    }

    public function testComparisonsKeepTheUpstreamAst(): void
    {
        $source = <<<'PHP'
<?php
f(std::map < A, B > ($x));
f(std::map/**/<A,B>($x));
f(std::map
    <A,B>($x));
f(std::map<A,B> $x);
f(1, std::map<A,B> $x);
f(std::map<3,4>($x));
f(std::map<A + B,C>($x));
f(std::map<A,B + C>($x));
f(std::vector<A,B>($x));
f(std::array<A,[1 + 2]>($x));
f(std::func<A,B>($x));
f((std::map < A), (B > $x));
f(User::map<A,B>($x));
f(App\std::map<A,B>($x));
f(std::other<A,B>($x));
f($obj->map<A,B>($x));
f(factory<A,B>($x));
$a = [std::map<A, B > $x];
$b = std::map<A == B > $x;
$c = std::map<3 and 4 > $x;
$d = std::map<A ? B : C > $x;
$e = std::map <=> $n;
$f = std::map <= $n && std::map >= $n;
$g = std::map << 2 >> 1;
$h = $ok ? std::func<(A) : B > ($x);
$i = $ok ? std::func<(A) : B > $x;
$j = $ok ? $obj->toStdFunc<(A) : B > ($x);
$k = $obj->toStdFunc();
$l = $obj->toStdFunc < $x;
f($obj->toStdMap<A, B> ($x));
f($obj->toStdDict < A, B > ($x));
$m = $obj->toStdVector < $x && $y > 1;
$n = $obj->toStdArray <= 3;
function outer(#[Attr(std::map<A,B> $x)] $x, $y = [1, std::map<A,B> $x]) {
    return f(std::map<A,B> $x);
}
PHP;
        foreach (['8.4', '8.5'] as $version) {
            $target = PhpVersion::fromString($version);
            $expected = (new PhpParser\ParserFactory())->createForVersion($target)->parse($source);
            foreach ([false, true] as $lower) {
                $actual = (new ParserFactory($lower))->createForVersion($target)->parse($source);
                self::assertEquals($expected, $actual);
            }
        }
    }

    public function testAdjacentBuiltinsKeepGenericPriority(): void
    {
        $source = <<<'PHP'
<?php
f(std::map<A,B>($x));
f(\STD::orderedMap< /* key */ string, App\User > ($x));
function read(std::map<string, Item> $items, std::array<int, [2, 3,]> $matrix,
              std::dict<string, array> &$dict, std::func<(int &, string): bool> $test): std::list<int> {}
class Items {
    public static std::map<int, \Item> $byId;
    public function get(#[Attr] std::vector<Item> $items, std::map<int, namespace\Item> $map): std::vector<Item> {}
    public function &list($key, #[Attr([1, 2])] std::map<string, Item> $map) {}
    public function __construct(public readonly std::vector<Item> $items) {}
}
$ok = std::vector<int>($x) >= $n;
$fn = $callbacks['fn']->toStdFunc<(int &, string): bool>();
PHP;
        foreach (['8.4', '8.5'] as $version) {
            $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString($version));
            $ast = $parser->parse($source);
            foreach ([$ast[0], $ast[1]] as $stmt) {
                self::assertCount(1, $stmt->expr->args);
                self::assertInstanceOf(GenericCall::class, $stmt->expr->args[0]->value);
            }
            $members = $ast[3]->stmts;
            foreach ([...$ast[2]->params, ...$members[1]->params, $members[0], $members[2]->params[1],
                $members[3]->params[0]] as $declaration) {
                self::assertInstanceOf(GenericType::class, $declaration->type);
            }
            self::assertInstanceOf(GenericType::class, $ast[2]->returnType);
            self::assertInstanceOf(Expr\BinaryOp\GreaterOrEqual::class, $ast[4]->expr->expr);
            $conversion = $ast[5]->expr->expr;
            self::assertInstanceOf(GenericConversion::class, $conversion);
            self::assertTrue($conversion->generic->arguments[0]->getAttribute('byRef'));
            self::assertSame('bool', $conversion->generic->result->toString());
        }
    }

    public function testConversionTypeArgumentsStayOutOfRuntimeCalls(): void
    {
        $source = <<<'PHP'
<?php
$boxes[0]->toStdArray<int, [2, 3]>();
$boxes[1]->toStdVector<\App\User>();
$boxes[2]->toStdMap<string, int>();
$boxes[3]->toStdOrderedMap<int, string>();
$a->toStdList<bool>();
$a->toStdDict<string, array>();
PHP;
        foreach (['8.4', '8.5'] as $version) {
            $target = PhpVersion::fromString($version);
            $raw = (new ParserFactory())->createForVersion($target)->parse($source);
            $lowered = (new ParserFactory(true))->createForVersion($target)->parse($source);
            foreach (['array', 'vector', 'map', 'orderedmap', 'list', 'dict'] as $i => $kind) {
                self::assertInstanceOf(GenericConversion::class, $raw[$i]->expr);
                self::assertSame($kind, $raw[$i]->expr->generic->name->name);
                $call = $lowered[$i]->expr;
                self::assertSame([], $call->args);
                $key = $i < 4 ? GenericLowering::BOX_CONVERSION : GenericLowering::ARRAY_CONVERSION;
                self::assertSame($kind, $call->getAttribute($key)->args[0]->value->value);
            }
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
            '$obj->toStdFunc <(): void>()', '$obj->toStdFunc<(): int>($x)', '$obj->other<(): int>()',
            '$obj->toStdVector <int>()', '$obj->toStdVector<int>(3)', '$obj->toStdMap<int>()',
            '$obj->toStdArray<int>()', '$obj->toStdArray<int, $length>()', '$obj->toStdList<int, string>()',
            '$obj->toStdDict<int, int>($x)', '$obj->toStdVector<Type::Int>()', '$obj->toStdVector<User::class>()',
            '$obj->toStdOther<int>()', 'User::toStdList<int>()', '$obj?->toStdList<int>()',
            '$obj->toStdVector<(int): int>()', '$obj->toStdFunc<int>()', '$obj->toStdVector<std::list<int>>()',
            'toStdFunc<(): int>()', 'User::toStdFunc<(): int>()', '$obj?->toStdFunc<(): int>()',
            'std::vector <int>()', 'std::array/**/<int, 4>()', 'User::map<int, string>()',
            'std::other<int>()', 'factory<int>()', '$obj->map<int>()',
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
            $method = 'toStd' . ucfirst($kind);
            $arguments = match ($kind) {
                'array' => 'Type::Int, 3',
                'vector', 'list' => 'Type::Int',
                default => 'Type::Str, Type::Int',
            };
            yield "legacy $method" => ["\$v = \$x->{$method}({$arguments});"];
            yield "legacy $kind factory" => ["std::{$kind}(Type::Int);"];
            yield "implicit $kind initializer" => ["std::{$kind}([1]);"];
        }
        yield 'spaced signature' => ['function f(std::func <(int): int> $fn) {}'];
        yield 'spaced type' => ['function f(std::map <int, string> $values) {}'];
        yield 'truncated member' => ['std::'];
        yield 'truncated dimensions' => ['std::array<int, [1,'];
        yield 'truncated signature' => ['function f(std::func<(int &,'];
        yield 'closure parameter' => ['$fn = fn(std::list<int> $x) => 1;'];
        yield 'reference return' => ['function &f(): std::list<int> {}'];
        yield 'callback reference return' => ['function f(std::func<(int): int &> $fn) {}'];
        yield 'nested callback parameter' => ['function f(std::func<(std::list<int>): int> $cb) {}'];
        yield 'nested callback result' => ['class C { public std::func<(): std::map<int, string>> $fn; }'];
        yield 'nested callback' => ['class C { public std::func<(std::func<(): int>): int> $fn; }'];
        yield 'container of callbacks' => ['$v = std::map<int, std::func<(string): int>>();'];
        yield 'container references' => ['function f(std::vector<int &> $items) {}'];
    }

    public function testPhpLibraryStubPreservesTypesAndClassAliases(): void
    {
        $this->withSource(<<<'PHP'
namespace Example;
use Example\User as Item;
class User { public std::func<(int &): void> $action; }
function copyMap(std::map<int, Item> $items): std::map<int, Item> { return $items; }
function callIt(std::func<(Item): int> $fn, Item $item): int { return $fn($item); }
function makeLength(): std::func<(string): int> { return fn($text) => \strlen($text); }
function mutate(std::func<(int &): void> $fn): void { $v = 1; $fn($v); }
PHP, function (CompilerTest $compiler, string $file): void {
            $generator = new LibraryImportStubGenerator(
                (new ReflectionProperty($compiler, 'parser'))->getValue($compiler),
                (new ReflectionProperty($compiler, 'printer'))->getValue($compiler),
            );
            $stub = $generator->generate([$file], []);
            self::assertStringContainsString('StdReturn(', $stub);
            self::assertSame(4, substr_count($stub, 'StdSignature('));
            self::assertStringContainsString('\Closure $action', $stub);
            self::assertStringContainsString("'int&'", $stub);
            self::assertSame(3, substr_count($stub, '\Example\User::class'));
            self::assertNotEmpty((new PhpParser\ParserFactory())->createForHostVersion()->parse($stub));
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $compiler->convertFile($file);
        });
    }

    public function testOnlyUnprovenCallbackWritesNeedSignatureChecks(): void
    {
        $this->withSource(<<<'PHP'
class Holder { public std::func<(int): int> $fn; }
#[Native]
class NativeHolder { public static std::func<(int): int> $fn; }
function assign(Holder $h, std::func<(int): int> $cb, mixed $value, Closure $erased): void {
    $h->fn = fn($n) => $n + 1;
    NativeHolder::$fn = $cb;
    $h->fn = $value;
    NativeHolder::$fn = $erased;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::ClosureSignature '));
            self::assertStringContainsString('typephp_check_callback_property(value, ', $code);
            self::assertStringContainsString('typephp_check_callback_property(erased, ', $code);
            self::assertStringContainsString('typephp_write_checked_callback(', $code);
        });
    }

    public function testNativeSignatureNeverBuildsAZendClosure(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class N { public std::func<(N): N> $fn; }
function apply(N $v): N {
    $v->fn = fn($n) => $n;
    return ($v->fn)($v);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('std::function<php_n *(php_n *)>', $code);
            self::assertStringNotContainsString('ClosureSignature', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testStdJsonEncodeUsesOneTypedEncoderWithoutPublishingLocalStorage(): void
    {
        $this->withSource(<<<'PHP'
function dumpIds(): void {
    $v = std::vector<int>([1]);
    $u = std::vector<int>([2]);
    echo $v->jsonEncode(), $u->jsonEncode();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'void typephp_json_vector_'));
            self::assertSame(2, substr_count($code, 'php::encodeStdJson<typephp_json_vector_'));
            self::assertStringNotContainsString('StdContainerBox', $code);
            self::assertStringNotContainsString('php::toArray(', $code);
        });
    }

    public function testNativeContainerMethodsUseTypedStorage(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Item { public int $id = 0; }
#[Native] function take(std::vector<Item> $items): Item {
    $saved = $items->copy();
    if ($saved->contains($items[0])) {
        return $saved->remove(0);
    }
    return $items->pop();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php::NativeContainerRootFrame<', $code);
            self::assertStringContainsString('saved_ref = items_ref', $code);
            self::assertStringContainsString('php::stdContains<php_item *>', $code);
            self::assertStringContainsString('saved_ref.remove(', $code);
            self::assertStringContainsString('items_ref.pop()', $code);
            self::assertStringNotContainsString('StdContainerBox', $code);
            self::assertStringNotContainsString('toStdContainer', $code);
        });
    }

    public function testNativeMapProjectionUsesCallerStorage(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Entry { public int $value = 0; }
#[Native] function project(std::map<uint16,Entry> $items): std::vector<Entry> {
    return $items->values();
}
#[Native] function one(std::map<uint16,Entry> $items): Entry {
    $saved = $items->values();
    return $saved->last();
}
#[Native] function reuse(std::map<uint16,Entry> $items): Entry {
    $both = $items->values();
    $first = $both->first();
    return $both->last();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('typephp_result = php::stdMapProjection<php::StdVector<php_entry *>, false>', $code);
            self::assertStringContainsString('php::NativeContainerRootFrame<', $code);
            self::assertStringContainsString('php::stdEndpointFused<true, php_entry *>(items_ref', $code);
            self::assertStringContainsString('php::stdEndpoint<true>(both_ref)', $code);
            self::assertStringNotContainsString('saved_ref', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('toStdContainer', $code);
            self::assertStringNotContainsString('StdContainerBox', $code);
        });
    }

    public function testInlineAlgorithmsUseStorageParametersAndPromotedResults(): void
    {
        $this->withSource(<<<'PHP'
function calculate(std::vector<uint16> $v, std::array<float32, 2> $a, std::vector<uint64> $wide): void {
    $values = $v->filter(fn(int $n): bool => $n > 2)->map(fn(int $n): int => $n * 10);
    $v->sort(fn(int $a, int $b): int => $a <=> $b);
    $a->reduce(fn(float $acc, float $x): float => $acc + $x, 0.0);
    $wide->reduce(fn(int $acc, int $n): int => $acc + $n, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertMatchesRegularExpression('/\[\]\(uint16_t \w+\) mutable -> php::Bool/', $code);
            self::assertMatchesRegularExpression('/\[\]\(uint16_t \w+\) mutable -> php::Int/', $code);
            self::assertMatchesRegularExpression('/\[\]\(uint16_t \w+, uint16_t \w+\) mutable -> php::Int/', $code);
            self::assertMatchesRegularExpression('/\[\]\(php::Float acc, float \w+\) mutable -> php::Float/', $code);
            self::assertMatchesRegularExpression('/\[\]\(php::Int acc, uint64_t \w+\) mutable -> php::Int/', $code);
            self::assertStringContainsString('php::Int n = static_cast<php::Int>(', $code);
            self::assertStringContainsString('php::Float x = static_cast<php::Float>(', $code);
            self::assertSame(1, substr_count($code, 'php::stdTransformFused<'));
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringNotContainsString('[](php::Var', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
            self::assertStringNotContainsString('php::toBoolExact(', $code);
            self::assertStringNotContainsString('php::toIntExact(', $code);
        });
    }

    public function testScalarPipelinesHaveOnlyOneTransformAndOneBox(): void
    {
        $this->withSource(<<<'PHP'
function pipelines(std::vector<uint8> $v, std::array<float32, 2> $a, int $scale): void {
    $one = $v->map(fn(uint8 $n): uint8 => $n * 10)
             ->filter(fn(uint8 $n): bool => $n > 220)
             ->filter(fn(int $n): bool => $n % 2 === 0)
             ->map(function(int $n) use ($scale): uint16 { return $n * $scale; });
    $two = $a->map(fn(float32 $n): float32 => $n + 1.0)
             ->map(fn(float32 $n): float => $n + 1.0)
             ->filter(fn(float $n): bool => $n > 0.0);
    $three = $v->filter(fn($n) => $n > 0)->filter(fn($n) => $n < 10);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::stdTransformFused<'));
            self::assertSame(3, substr_count($code, 'php::copyStdContainer('));
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
            self::assertStringContainsString('stdTransformFused<php::StdVector<uint16_t>, uint8_t, false>', $code);
            self::assertStringContainsString('stdTransformFused<php::StdVector<php::Float>, float, true>', $code);
            self::assertStringContainsString('stdTransformFused<php::StdVector<uint8_t>, uint8_t, true>', $code);
            self::assertMatchesRegularExpression('/\(uint8_t \w+\) mutable -> uint8_t/', $code);
            self::assertMatchesRegularExpression('/\(float \w+\) mutable -> float/', $code);
        });
    }

    public function testScalarTerminalsDoNotAllocateIntermediateVectors(): void
    {
        $this->withSource(<<<'PHP'
function totals(std::vector<uint8> $v, std::array<float32, 3> $a, int $seed): void {
    $sum = $v->map(fn(uint8 $n): uint16 => $n * 2)
             ->filter(fn(uint16 $n): bool => $n > 0)
             ->reduce(fn(uint8 $s, uint16 $n): uint8 => $s + $n, $seed);
    $f = $a->map(fn(float32 $n): float32 => $n + 1.0)
           ->reduce(fn(float32 $s, float32 $n): float32 => $s + $n, 0.0);
    $count = $v->filter(fn(uint8 $n): bool => $n < 128)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::stdReduce<'));
            self::assertStringContainsString('php::stdReduce<uint8_t, uint8_t>', $code);
            self::assertStringContainsString('php::stdReduce<float, float>', $code);
            self::assertStringContainsString('php::stdReduce<uint8_t, php::Int>', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('copyStdContainer(', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testScalarMapPipelinesBorrowEntriesAndPreserveKeys(): void
    {
        $this->withSource(<<<'PHP'
function project(std::map<uint16, uint8> $m, std::orderedMap<uint16, uint8> $t): void {
    $a = $t->filter(fn(uint8 $v): bool => $v > 2)->map(fn(uint8 $v): uint16 => $v * 2);
    $b = $t->filter(fn(uint8 $v): bool => $v > 0)->keys();
    $c = $m->values()->map(fn(uint8 $v): uint8 => $v + 1)
           ->reduce(fn(int $s, uint8 $n): int => $s + $n, 0);
    $d = $m->keys()->filter(fn(uint16 $k): bool => $k > 0)->last();
    $e = $t->map(fn(uint8 $v): uint8 => $v + 1)->reduce(fn(uint8 $s, uint8 $n): uint8 => $s + $n, 0);
    $f = $m->filter(fn(uint8 $v): bool => $v > 0)->contains(4);
    $g = $m->keys()->count();
    $h = $m->values()->isEmpty();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdTransformEntries<'));
            self::assertSame(2, substr_count($code, 'php::stdReduceEntries<'));
            self::assertStringContainsString('php::stdEndpointFused<true, uint16_t>', $code);
            self::assertStringContainsString('php::stdIndexOfFused<uint8_t>', $code);
            self::assertMatchesRegularExpression('/\.offsetSet\(\w+\.first, /', $code);
            self::assertSame(2, substr_count($code, 'php::copyStdContainer('));
            self::assertStringNotContainsString('php::stdMapProjection<', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
        });
    }

    public function testMapFusionRespectsRehashOrderAndSideEffects(): void
    {
        $this->withSource(<<<'PHP'
function effect(int $n): int { return $n; }
function project(std::map<int, int> $m, std::orderedMap<int, int> $t): void {
    $a = $m->filter(fn(int $v): bool => $v > 0)->reduce(fn(int $s, int $n): int => $s * 10 + $n, 0);
    $b = $m->filter(fn(int $v): bool => $v > 0)->keys();
    $c = $t->values()->map(fn(int $v): int => effect($v));
    $d = $m->filter(fn(int $v): bool => $v > 0)->keys()->last();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdMapProjection<'));
            self::assertSame(4, substr_count($code, 'php::stdTransform<'));
            self::assertStringContainsString('php::stdEndpointFused<true, php::Int>', $code);
            self::assertStringNotContainsString('php::stdTransformEntries<', $code);
            self::assertStringNotContainsString('php::stdReduceEntries<', $code);
        });
    }

    public function testIndexedReadsFuseBySourcePositionSurvivorOrKey(): void
    {
        $this->withSource(<<<'PHP'
function readAt(std::vector<uint8> $v, std::map<uint16, uint8> $m,
                std::orderedMap<string, int> $t, int $i): void {
    $a = $v->map(fn(uint8 $x): uint16 => $x * 2)[$i];
    $b = $v->slice(-2)[$i + 1];
    $c = $v->filter(fn(uint8 $x): bool => $x % 2 === 0)->slice(1, 3)[$i];
    $d = $m->filter(fn(uint8 $x): bool => $x > 1)[-1];
    $e = $t->map(fn(int $x): int => $x + 10)['user'];
    $f = $t->keys()[$i];
    $g = $m->values()->slice(1)[$i];
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdOffsetGetFused<php::StdLookup::Index,'));
            self::assertSame(3, substr_count($code, 'php::stdOffsetGetFused<php::StdLookup::Sequence,'));
            self::assertSame(2, substr_count($code, 'php::stdOffsetGetFused<php::StdLookup::Key,'));
            self::assertStringNotContainsString('php::copyStdContainer(', $code);
            self::assertStringNotContainsString('php::stdMapProjection<', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
        });
    }

    public function testNativeLookupsKeepPointersAndValidateSlotsBeforeSearching(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 0; public float32 $score = 1.0; }
#[Native] function lookup(std::vector<Row> $v, std::map<uint16, Row> $m,
                        std::orderedMap<string, Row> $tree, Row $fallback, int $i): void {
    $a = $v->map(fn(Row $r): Row => $r)[$i];
    $b = $v->filter(fn(Row $r): bool => $r->id > 0)[$i + 1];
    $c = $m->filter(fn(Row $r): bool => $r->id > 1)[-1];
    $d = $tree->filter(fn(Row $r): bool => $r !== $fallback)->getOrDefault('a', $fallback);
    $e = $v->filter(fn(Row $r): bool => $r->id > 0)->getOrDefault($i, null);
    $f = $m->filter(fn(Row $r): bool => $r === $fallback)->keyExists(1);
    $g = $v->filter(fn(Row $r): bool => true)->keyExists($i);
    $h = $v->map(fn(Row $r): uint8 => $r->id * 10)->getOrDefault($i, 300);
    $j = $v->map(fn(Row $r): float32 => $r->score + 1.0)[$i];
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(9, substr_count($code, 'php::detail::visitFusedEntries('));
            foreach (['Index', 'Sequence', 'Key'] as $mode) {
                self::assertStringContainsString("stdOffsetGetFused<php::StdLookup::$mode, php_row *>", $code);
            }
            foreach (['Sequence', 'Key'] as $mode) {
                self::assertStringContainsString("stdGetOrDefaultFused<php::StdLookup::$mode, php_row *>", $code);
                self::assertStringContainsString("stdKeyExistsFused<php::StdLookup::$mode>", $code);
            }
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Index, uint8_t>', $code);
            self::assertStringContainsString('stdOffsetGetFused<php::StdLookup::Index, float>', $code);
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testNativeLookupElidesMapsWithoutElidingRequiredChecks(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function lookup(std::array<Row, 3> $slots, std::map<string, Row> $m, Row $fallback): void {
    $a = $slots->map(fn(Row $r): int => $r->id)->keyExists(0);
    $b = $slots->slice(1)->getOrDefault(0, $fallback);
    $c = $m->values()[0];
    $d = $m->keys()->keyExists(0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertMatchesRegularExpression('/visitFusedEntries\(slots_ref,.*nativeRequireObject\(.*stdKeyExists\(slots_ref,/s', $code);
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Index, php_row *>', $code);
            self::assertStringContainsString('stdOffsetGetFused<php::StdLookup::Sequence, php_row *>', $code);
            self::assertStringNotContainsString('mutable ->', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
        });
    }

    public function testNativeLookupsKeepEffectfulKeysDefaultsAndCallbacksStaged(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function lookup(std::vector<Row> $v, int $i): void {
    $a = $v->filter(fn(Row $r): bool => true)[$i++];
    $b = $v->filter(fn(Row $r): bool => true)->keyExists(++$i);
    $c = $v->filter(fn(Row $r): bool => true)->getOrDefault(0, new Row());
    $d = $v->map(fn(Row $r): int => ++$r->id)[0];
    $e = $v->map(fn(Row $r): int => $r->id % $i)->getOrDefault(0, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::StdLookup::', $code);
            self::assertStringNotContainsString('php::detail::visitFusedEntries(', $code);
        });
    }

    public function testIndexedReadsKeepEffectsAndDoNotRewriteWrites(): void
    {
        $this->withSource(<<<'PHP'
function readAt(std::vector<int> $v, int $i): void {
    $first = $v->map(fn(int $n): int => $n + 1)[$i++];
    $second = $v->map(fn(int $n): int => 10 % $n)[0];
    $v->map(fn(int $n): int => $n + 1)[0] = 42;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringNotContainsString('php::stdOffsetGetFused<', $code);
            self::assertSame(3, substr_count($code, 'php::copyStdContainer('));
            self::assertStringContainsString('.offsetSet(', $code);
        });
    }

    public function testNativeForeachChecksOnceBeforeStreamingObjectsAndProjections(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 0; public float32 $score = 1.0; }
#[Native] function scan(std::vector<Row> $v, std::orderedMap<uint16, Row> $tree,
                        std::map<string, Row> $m, Row $selected, int $offset): int {
    $sum = 0;
    foreach ($v->filter(fn(Row $r): bool => $r->id > 0)
               ->map(fn(Row $r): Row => $r)->slice($offset, 2) as $i => $row) {
        if ($row === $selected) {
            break;
        }
        $sum += $row->id + $i;
    }
    foreach ($tree->filter(fn(Row $r): bool => $r !== $selected) as $key => $item) {
        $sum += $key + $item->id;
    }
    foreach ($m->values()->map(fn(Row $r): uint8 => $r->id * 10)->slice(0, 1) as $id) {
        $sum += $id;
    }
    foreach ($v->map(fn(Row $r): float32 => $r->score + 1.0) as $score) {
        if ($score > 0.0) {
            return $sum;
        }
    }
    return 0;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
            self::assertMatchesRegularExpression('/visitFusedEntries\(.*nativeRequireObject\(.*\n.*\.filteredWindow\(/s', $code);
            self::assertStringContainsString('php::NativeRootSlot', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testNativeForeachOnlyChecksSlotsPassedToCallbacks(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 0; }
function scan(std::array<Row, 3> $slots, std::map<string, Row> $m): void {
    foreach ($slots->slice(1, 1)->filter(fn(Row $r): bool => true) as $row) {
        break;
    }
    foreach ($slots->slice(0) as $other) {
        break;
    }
    foreach ($m->keys() as $key) {
        break;
    }
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertMatchesRegularExpression('/\.slice\(.*visitFusedEntries\(.*\.firstIterator\(\).*row = /s', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
        });
    }

    public function testNativeForeachRetainsSnapshotsForWritesAndCalls(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row {
    public int $id = 0;
    public function touch(): int { return ++$this->id; }
}
function scan(std::vector<Row> $v, int $divisor): void {
    foreach ($v->filter(fn(Row $r): bool => $r->id > 0) as $a) { ++$a->id; }
    foreach ($v->filter(fn(Row $r): bool => $r->id > 0) as $b) { $b->id = 1; }
    foreach ($v->filter(fn(Row $r): bool => true) as $c) { $c->touch(); }
    foreach ($v->map(fn(Row $r): int => $r->touch()) as $d) { break; }
    foreach ($v->map(fn(Row $r): int => $r->id % $divisor) as $e) { break; }
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::detail::visitFusedEntries(', $code);
            self::assertStringNotContainsString('typephp_write_property_cached(', $code);
            self::assertStringContainsString('php::nativeRequireObject(r,', $code);
        });
    }

    public function testForeachFusesConditionalBoundsOnRowsFieldsAndTemporaryReceivers(): void
    {
        $this->withSource(<<<'PHP'
#[Native]
class Pages {
    public std::vector<int> $items;
    public function values(): std::vector<int> { return std::vector<int>([1, 2, 3]); }
}
function readPage(Pages $p, std::array<int, [2, 3]> $rows, int $i, int $size, bool $tail): int {
    $sum = 0;
    foreach ($rows[$i++]->filter(fn(int $n): bool => $n > $i)
                         ->slice($tail ? -$size : $i, $size) as $x) {
        $sum += $x;
    }
    foreach ($p->items->filter(fn(int $n): bool => $n > 0)
                      ->slice($i, $size > 0 ? $size : 0) as $v) {
        $sum += $v;
    }
    foreach ($p->values()->filter(fn(int $n): bool => $n > 0)
                         ->slice($tail && $size > 0 ? -$size : $i, $size) as $n) {
        return $sum + $n;
    }
    return $sum;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, '.firstIterator()'));
            self::assertSame(3, substr_count($code, '.filteredWindow(0,'));
            self::assertSame(1, substr_count($code, 'i++'));
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
        });
    }

    public function testForeachDoesNotMoveConditionalEffectsBeforeFiltering(): void
    {
        $this->withSource(<<<'PHP'
function choose(std::vector<int> $v): int { $v->clear(); return 1; }
function readPage(std::vector<int> $v, int $offset, int $size, bool $tail): int {
    $sum = 0;
    foreach ($v->filter(fn(int $n): bool => $n > 0)
               ->slice($tail ? choose($v) : $offset, $size) as $n) {
        $sum += $n;
    }
    foreach ($v->filter(fn(int $n): bool => $n > 0)
               ->slice($offset, $tail ? $size++ : $size) as $m) {
        $sum += $m;
    }
    foreach ($v->filter(fn(int $n): bool => $n > 0)
               ->slice(choose($v) > 0 ? 0 : $offset, $size) as $k) {
        $sum += $k;
    }
    return $sum;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::stdSlice<'));
            self::assertStringNotContainsString('.firstIterator()', $code);
        });
    }

    public function testForeachStreamsScalarStagesAndBindsKeysAfterFiltering(): void
    {
        $this->withSource(<<<'PHP'
function scan(std::vector<uint8> $v, std::map<uint8, uint16> $m, std::orderedMap<uint16, uint8> $t): int {
    $sum = 0;
    foreach ($v->filter(fn(uint8 $n): bool => $n % 2 === 0)
               ->slice(1, 4)->map(fn(uint8 $n): uint8 => $n * 10) as $i => $value) {
        if ($i === 1) {
            continue;
        }
        $sum += $value;
    }
    foreach ($m->values()->slice(-2) as $x) {
        $sum += $x;
    }
    foreach ($t->map(fn(uint8 $n): int => $n + 1) as $key => $y) {
        $sum += $key + $y;
    }
    foreach ($v->filter(fn(uint8 $n): bool => $n > 0) as $z) {
        return $sum + $z;
    }
    return $sum;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, '.iterationGuard()'));
            self::assertSame(2, substr_count($code, '.firstIterator()'));
            self::assertSame(1, substr_count($code, '.take(0)'));
            self::assertStringContainsString('.first)', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
            self::assertStringNotContainsString('php::copyStdContainer(', $code);
        });
    }

    public function testForeachStreamsSignedBoundsButKeepsSnapshotsForEffects(): void
    {
        $this->withSource(<<<'PHP'
function scan(std::vector<int> $v, int $offset): void {
    foreach ($v->filter(fn(int $n): bool => $n > 1)->slice($offset) as $a) {
        break;
    }
    foreach ($v->map(fn(int $n): int => 12 % $n) as $b) {
        break;
    }
    foreach ($v->map(fn(int $n): int => $n + 1) as $c) {
        echo $c;
    }
    foreach ($v->filter(fn(int $n): bool => true) as $d) {
        $v->clear();
    }
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::copyStdContainer('));
            self::assertSame(1, substr_count($code, '.filteredWindow(0,'));
            self::assertSame(1, substr_count($code, '.firstIterator()'));
        });
    }

    public function testProjectedSlicesTraverseMapEntriesWithoutBuildingAProjection(): void
    {
        $this->withSource(<<<'PHP'
function pages(std::map<uint8, uint16> $m, std::orderedMap<string, uint8> $t, int $pos): void {
    $keys = $m->keys()->slice($pos, 2);
    $sum = $m->values()->slice(-3)->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    $last = $m->keys()->slice(1, 3)->last();
    $value = $t->values()->slice(1, 2)->getOrDefault(1, 0);
    $name = $t->filter(fn(uint8 $x): bool => $x > 2)->keys()->slice(0, 2)->last();
    $count = $t->keys()->slice(-3, -1)->count();
    $page = $m->values()->filter(fn(uint16 $n): bool => $n > 0)->slice(2, 1)
              ->map(fn(uint16 $n): uint8 => $n * 10);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdSliceRange<0>'));
            self::assertSame(2, substr_count($code, 'php::stdSliceRange<1>'));
            self::assertSame(2, substr_count($code, 'php::stdTransformEntries<'));
            self::assertSame(2, substr_count($code, 'php::copyStdContainer('));
            self::assertStringContainsString('php::stdReduceEntries<php::Int>', $code);
            self::assertStringContainsString('php::stdGetOrDefaultFused<php::StdLookup::Sequence, uint8_t>', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::stdMapProjection<', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
        });
    }

    public function testProjectedSlicesKeepHashRebuildsAndEffectfulBounds(): void
    {
        $this->withSource(<<<'PHP'
function offset(): int { echo 'bound'; return 1; }
function pages(std::map<int, int> $m, std::orderedMap<string, int> $t): void {
    $a = $m->filter(fn(int $x): bool => $x > 0)->values()->slice(1, 2)->contains(1);
    $b = $m->map(fn(int $x): int => $x + 1)->keys()->slice(1, 3)->last();
    $c = $t->filter(fn(int $x): bool => $x > 0)->values()->slice(-2)->count();
    $d = $m->keys()->slice(offset(), 1);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdTransform<'));
            self::assertSame(2, substr_count($code, 'php::stdSliceRange<0>'));
            self::assertSame(1, substr_count($code, '.filteredWindow(0,'));
            self::assertSame(1, substr_count($code, 'php::stdSlice<'));
            self::assertSame(1, substr_count($code, 'php::stdMapProjection<'));
        });
    }

    public function testSlicesUseSourceBoundsAndSeparateSurvivorCounters(): void
    {
        $this->withSource(<<<'PHP'
function pages(std::vector<uint8> $v, std::array<int, 4> $a, int $start, int $limit): void {
    $sum = $v->slice($start, $limit)->reduce(fn(int $s, uint8 $x): int => $s + $x, 0);
    $length = $a->slice(-3)->slice(1, -1)->count();
    $page = $v->filter(fn(uint8 $x): bool => $x > 0)->slice(1, 2)->map(fn(uint8 $x): uint8 => $x * 3);
    $last = $a->filter(fn(int $x): bool => $x > 0)->slice(0, 3)
              ->filter(fn(int $x): bool => $x < 5)->slice(1)->last();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdSliceRange<0>'));
            self::assertSame(1, substr_count($code, 'php::stdSliceRange<1>'));
            self::assertSame(1, substr_count($code, 'php::stdSliceRange<2>'));
            self::assertSame(3, substr_count($code, '.take('));
            self::assertSame(1, substr_count($code, 'php::stdReduceEntries<php::Int>'));
            self::assertSame(1, substr_count($code, 'php::stdTransformFused<'));
            self::assertStringContainsString('php::stdEndpointFused<true, php::Int>', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
        });
    }

    public function testNestedDynamicSlicesReuseThePrefixWithoutBuildingIntermediateVectors(): void
    {
        $this->withSource(<<<'PHP'
function page(std::vector<uint8> $v, int $start, int $limit, int $next): int {
    return $v->filter(fn(uint8 $x): bool => $x > 0)->slice($start * $limit, $limit)
             ->map(fn(uint8 $x): uint16 => $x * 3)->slice($next)
             ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'php::stdSliceRange<2>'));
            self::assertSame(1, substr_count($code, 'php::stdReduceEntries<php::Int>'));
            self::assertSame(2, substr_count($code, '.filteredWindow('));
            self::assertSame(2, substr_count($code, '.take(0)'));
            self::assertSame(1, substr_count($code, '.take(1)'));
            // The filter, map and reducer each capture once, even with two probes.
            self::assertSame(3, substr_count($code, 'mutable ->'));
            self::assertSame(1, substr_count($code, '((start) * (limit))'));
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('copyStdContainer(', $code);
        });
    }

    public function testFilteredTailsFuseOnlyReplayablePrefixes(): void
    {
        $this->withSource(<<<'PHP'
function observe(int $n): int { echo $n; return $n; }
function slices(std::vector<int> $v, int $offset): void {
    $tail = $v->filter(fn(int $x): bool => $x > 0)->slice(-2)->first();
    $fromEnd = $v->filter(fn(int $x): bool => $x > 0)->slice(-$offset)->last();
    $unsafe = $v->filter(fn(int $x): bool => 10 % $x === 0)->slice(-2)->count();
    $variable = $v->filter(fn(int $x): bool => $x > 0)->slice(0, observe($offset))->count();
    $ordered = $v->map(fn(int $x): int => observe($x))->slice(0, 1);
    $dynamic = $v->slice(observe(1))->map(fn(int $x): int => $x + 2);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::stdSlice<'));
            self::assertSame(2, substr_count($code, '.filteredWindow('));
            self::assertSame(2, substr_count($code, 'php::stdEndpointFused<'));
        });
    }

    public function testFusedLookupsDistinguishDirectPositionsSurvivorsAndMapKeys(): void
    {
        $this->withSource(<<<'PHP'
function queries(std::vector<uint8> $v, std::map<uint16, int> $m, int $pos): void {
    $a = $v->slice(-3)->map(fn(uint8 $x): uint16 => $x * 10)->getOrDefault($pos, 0);
    $b = $v->filter(fn(uint8 $x): bool => $x > 1)->slice(1, 3)->keyExists($pos);
    $c = $m->map(fn(int $x): int => $x + 1)->filter(fn(int $x): bool => $x > 1)->getOrDefault($pos, -1);
    $d = $m->keys()->getOrDefault($pos, 0);
    $e = $m->filter(fn(int $x): bool => $x > 1)->keyExists($pos);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Index, uint16_t>', $code);
            self::assertStringContainsString('stdKeyExistsFused<php::StdLookup::Sequence>', $code);
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Key, php::Int>', $code);
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Sequence, uint16_t>', $code);
            self::assertStringContainsString('stdKeyExistsFused<php::StdLookup::Key>', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
            self::assertStringNotContainsString('copyStdContainer(', $code);
        });
    }

    public function testLookupsRetainEagerArgumentsAndRequiredHashRebuilds(): void
    {
        $this->withSource(<<<'PHP'
function effect(): int { echo 'effect'; return 0; }
function queries(std::vector<int> $v, std::map<int, int> $m, int $i): void {
    $a = $v->filter(fn(int $x): bool => $x > 0)->getOrDefault(0, effect());
    $b = $v->map(fn(int $x): int => $x + 1)->keyExists(effect());
    $c = $v->map(fn(int $x): int => effect())->getOrDefault(0, -1);
    $d = $v->map(fn(int $x): int => $x + 1)->getOrDefault($i, ++$i);
    $e = $m->filter(fn(int $x): bool => $x > 0)->values()->getOrDefault(0, -1);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdTransform<'));
            self::assertSame(3, substr_count($code, 'php::stdGetOrDefault<'));
            self::assertSame(1, substr_count($code, 'php::stdKeyExists('));
            self::assertSame(1, substr_count($code, 'stdGetOrDefaultFused<php::StdLookup::Sequence, php::Int>'));
        });
    }

    public function testScalarQueriesSearchThePipelineWithoutBuildingAVector(): void
    {
        $this->withSource(<<<'PHP'
function findValues(std::vector<uint8> $v, std::array<float32, 3> $a, int $needle): void {
    $first = $v->map(fn(uint8 $x): uint16 => $x + 1)->first();
    $last = $a->filter(fn(float32 $x): bool => $x > 0.0)->last();
    $missing = $v->filter(fn(uint8 $x): bool => $x > 2)->isEmpty();
    $contains = $v->map(fn(uint8 $x): uint8 => $x * 2)->contains($needle);
    $index = $v->filter(fn(uint8 $x): bool => $x > 2)
               ->map(fn(uint8 $x): uint16 => $x + 1)->indexOf(42);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php::stdEndpointFused<false, uint16_t>', $code);
            self::assertStringContainsString('php::stdEndpointFused<true, float>', $code);
            self::assertStringContainsString('php::stdEmptyFused(', $code);
            self::assertStringContainsString('php::stdIndexOfFused<uint8_t>', $code);
            self::assertStringContainsString('php::stdIndexOfFused<uint16_t>', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('copyStdContainer(', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testQueriesKeepEffectfulArgumentsAndCallbacksStaged(): void
    {
        $this->withSource(<<<'PHP'
function target(): int { return 3; }
function queries(std::vector<int> $v, std::func<(int): bool> $predicate): void {
    $a = $v->map(fn(int $n): int => $n + 1)->contains(target());
    $b = $v->filter(fn(int $n): bool => $n > 0)->indexOf(target());
    $c = $v->filter($predicate)->first();
    $d = $v->map(fn(int $n): int => target())->last();
    $e = $v->map(fn(int $n): int => target())->isEmpty();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('Fused', $code);
        });
    }

    public function testScalarTerminalsPreserveObservableStageBoundaries(): void
    {
        $this->withSource(<<<'PHP'
function initial(): int { return 1; }
function effect(int $n): int { return $n; }
function totals(std::vector<int> $v, std::func<(int, int): int> $add): void {
    $a = $v->map(fn(int $n): int => $n + 1)->reduce(fn(int $s, int $n): int => $s + $n, initial());
    $b = $v->filter(fn(int $n): bool => $n > 0)->reduce(fn(int $s, int $n): int => effect($n), 0);
    $c = $v->map(fn(int $n): int => $n + 1)->reduce($add, 0);
    $d = $v->map(fn(int $n): int => effect($n))->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::stdTransform<'));
            self::assertSame(3, substr_count($code, 'php::stdReduce<'));
        });
    }

    public function testSizeQueriesAndKeyChecksDiscardUnusedMapsBeforeEmittingClosures(): void
    {
        $this->withSource(<<<'PHP'
function sizes(std::vector<uint8> $v, std::array<float32, 3> $a, std::map<uint8, int> $m, int $factor): void {
    $count = $v->map(fn(uint8 $x): uint16 => $x * $factor)->map(fn(uint16 $x): bool => $x > 0)->count();
    $empty = $a->map(fn(float32 $x): float32 => $x + 1.0)->slice(-2, 1)->isEmpty();
    $part = $v->slice(1)->map(function (uint8 $x): int { return $x + 5; })->slice(0, 2)->count();
    $exists = $m->map(fn(int $x): int => $x + 1)->keyExists(1);
    $keys = $m->map(fn(int $x): int => $x * 3)->keys()->count();
    $values = $m->values()->map(fn(int $x): bool => $x > 5)->isEmpty();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdSliceRange<0>'));
            self::assertStringContainsString('php::stdKeyExists(', $code);
            self::assertStringContainsString('.size()', $code);
            foreach (['mutable ->', 'php::stdTransform', 'php::stdReduce', 'php::stdEmptyFused',
                'php::stdMapProjection', 'php::stdSlice<', 'copyStdContainer('] as $unneeded) {
                self::assertStringNotContainsString($unneeded, $code);
            }
        });
    }

    public function testFilteredWindowKeepsPredicateInputsAndPrunesUnusedMaps(): void
    {
        $this->withSource(<<<'PHP'
function stats(std::vector<uint8> $v, int $offset): void {
    $count = $v->map(fn(uint8 $x): uint16 => $x * 10)
               ->filter(fn(uint16 $x): bool => $x > 255)
               ->map(fn(uint16 $x): bool => $x > 500)
               ->slice($offset, 3)->map(fn(bool $b): int => 1)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'mutable ->'));
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringContainsString('.filteredWindow(0,', $code);
            self::assertStringContainsString('php::stdReduceEntries<php::Int>', $code);
            self::assertStringContainsString('.take(0)', $code);
        });
    }

    public function testUnusedMapsPreserveNativeChecksAndPotentiallyTrappingArithmetic(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function stats(std::vector<int> $v, std::array<Row, 2> $rows, int $divisor): void {
    $a = $v->map(fn(int $n): int => $n + 7)->map(fn(int $n): int => 1 + $n / $divisor)->count();
    $b = $v->map(fn(int $n): bool => ($n % $divisor) === 0)->isEmpty();
    $c = $rows->map(fn(Row $r): int => $r->id)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'mutable ->'));
            self::assertStringContainsString('php::stdReduce<php::Int, php::Int>', $code);
            self::assertStringContainsString('php::stdEmptyFused(', $code);
            self::assertStringContainsString('php::nativeRequireObject(', $code);
        });
    }

    public function testFusionKeepsNativeDivisionAndRemainder(): void
    {
        $this->withSource(<<<'PHP'
function divide(std::vector<int> $v, int $divisor): void {
    $out = $v->map(fn(int $n): int => $n / $divisor)
             ->filter(fn(int $n): bool => 10 % $n === 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'php::stdTransformFused<'));
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringNotContainsString('php::fn::mod(', $code);
        });
    }

    public function testNonFusiblePipelinesStayStaged(): void
    {
        $this->withSource(<<<'PHP'
function other(int $n): int { return $n; }
function pipelines(std::vector<int> $v, std::map<int,int> $m, std::func<(int): int> $op): void {
    $a = $v->filter(fn(int $n): bool => $n > 0)->map(fn(int $n): int => other($n));
    $b = $v->map(fn(int $n): int => $n + 1)->map($op);
    $c = $v->map(fn(int $n): int => $n << 1)->filter(fn(int $n): bool => $n > 0);
    $d = $m->filter(fn(int $n): bool => $n > 0)->map(fn(int $n): int => $n + 1);
    $count = 0;
    $e = $v->filter(function(int $n) use (&$count): bool { $count++; return true; })
           ->map(fn(int $n): int => $n * 2);
    $f = $v->map(fn(int $n): int => $n + 1);
    $g = $f->map(fn(int $n): int => $n * 2);
    $stillUsed = $f->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringNotContainsString('php::stdTransformFused<', $code);
            self::assertSame(12, substr_count($code, 'php::stdTransform<'));
        });
    }

    public function testInlineAlgorithmsWithExplicitStorage(): void
    {
        $this->withSource(<<<'PHP'
function calculate(std::vector<uint8> $v, std::array<float32, 2> $f): void {
    $small = $v->map(fn(uint8 $n): uint8 => $n * 10);
    $small->reduce(fn(uint16 $sum, uint8 $n): uint16 => $sum + $n, 0);
    $rounded = $f->map(fn(float32 $x): float32 => $x + 1.0);
    $wide = $v->map(fn(int $n): int16 => $n * 10);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertMatchesRegularExpression('/\[\]\(uint8_t \w+\) mutable -> uint8_t/', $code);
            self::assertMatchesRegularExpression('/\[\]\(uint16_t \w+, uint8_t \w+\) mutable -> uint16_t/', $code);
            self::assertMatchesRegularExpression('/\[\]\(float \w+\) mutable -> float/', $code);
            self::assertStringContainsString('php::stdReduce<uint8_t, uint16_t>', $code);
            self::assertStringContainsString('php::stdTransform<php::StdVector<int16_t>', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testInlineNativeObjectCaptureAndMixedAccumulator(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Item { public int $id = 0; }
#[Native] function sum(std::vector<Item> $items, Item $selected): int {
    return $items->filter(fn(Item $i): bool => $i === $selected)
                 ->reduce(fn(int $acc, Item $i): int => $acc + $i->id, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('(php_item *i) mutable -> php::Bool', $code);
            self::assertStringContainsString('(php::Int acc, php_item *i) mutable -> php::Int', $code);
            self::assertStringContainsString('php::nativeRequireObject(i,', $code);
            self::assertStringContainsString('php::stdReduceEntries<php::Int>', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringContainsString('php::NativeRootSlot', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('std::function<', $code);
        });
    }

    public function testNativeFieldPipelinesKeepTypedStorageAndRoots(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 0; public float32 $score = 1.0; }
#[Native] function stats(std::vector<Row> $v, std::orderedMap<uint16, Row> $tree, std::map<string, Row> $m): void {
    $a = $v->map(fn(Row $r): uint8 => $r->id * 10)->filter(fn(uint8 $n): bool => $n > 0);
    $b = $v->map(fn(Row $r): float32 => $r->score + 1.0)
           ->reduce(fn(float $s, float32 $n): float => $s + $n, 0.0);
    $c = $tree->filter(fn(Row $r): bool => $r->id > 0)->map(fn(Row $r): Row => $r);
    $d = $m->values()->filter(fn(Row $r): bool => $r->id > 0)
           ->reduce(fn(int $s, Row $r): int => $s + $r->id, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php::stdTransformFused<php::StdVector<uint8_t>, php_row *, true>', $code);
            self::assertStringContainsString('php::stdReduceEntries<php::Float>', $code);
            self::assertStringContainsString('php::stdTransformEntries<php::StdOrderedMap<uint16_t, php_row *>, false, true>', $code);
            self::assertStringContainsString('php::stdReduceEntries<php::Int>', $code);
            self::assertStringContainsString('php::nativeRequireObject(', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringNotContainsString('php::stdMapProjection<', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testNativeQueriesUseTypedSearchAndCheckSlotsBeforeShortCircuiting(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 1; public float32 $score = 1.0; }
#[Native] function queries(std::vector<Row> $v, Row $target, std::array<Row, 3> $slots): void {
    $first = $v->filter(fn(Row $r): bool => $r->id > 0)->first();
    $last = $v->map(fn(Row $r): Row => $r)->filter(fn(Row $r): bool => $r !== $target)->last();
    $empty = $v->filter(fn(Row $r): bool => $r === $target)->isEmpty();
    $found = $v->filter(fn(Row $r): bool => $r->id === 1)->contains($target);
    $pos = $v->filter(fn(Row $r): bool => true)->indexOf($target);
    $id = $slots->slice(0, 1)->map(fn(Row $r): uint8 => $r->id * 10)->first();
    $score = $slots->map(fn(Row $r): float32 => $r->score + 1.0)->last();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(7, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringContainsString('php::stdEndpointFused<false, php_row *>', $code);
            self::assertStringContainsString('php::stdEndpointFused<true, php_row *>', $code);
            self::assertStringContainsString('php::stdEmptyFused(', $code);
            self::assertSame(2, substr_count($code, 'php::stdIndexOfFused<php_row *>'));
            self::assertStringContainsString('php::stdEndpointFused<false, uint8_t>', $code);
            self::assertStringContainsString('php::stdEndpointFused<true, float>', $code);
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
        });
    }

    public function testNativeQueriesOnlyValidateTheInputOfObjectCallbacks(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function queries(std::array<Row, 3> $slots, std::map<string, Row> $m, std::orderedMap<uint16, Row> $tree): void {
    $empty = $slots->map(fn(Row $r): int => $r->id)->isEmpty();
    $hole = $slots->slice(0)->indexOf(null);
    $last = $m->values()->last();
    $key = $tree->keys()->first();
    $pos = $m->values()->filter(fn(Row $r): bool => $r->id > 0)->indexOf($last);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertSame(1, substr_count($code, 'mutable ->'));
            self::assertStringContainsString('php::detail::visitFusedEntries(slots_ref,', $code);
            self::assertStringContainsString('php::detail::visitFusedEntries(m_ref,', $code);
            self::assertStringContainsString('php::stdEndpointFused<false, uint16_t>', $code);
            self::assertStringNotContainsString('php::stdEmptyFused(', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdMapProjection', $code);
        });
    }

    public function testNativeEffectsAndUnsafeShortCircuitQueriesRemainStaged(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row {
    public int $id = 0;
    public function touch(): int { return ++$this->id; }
}
function needle(std::vector<Row> $v): Row { $v->clear(); return new Row(); }
function effects(std::vector<Row> $v, std::array<Row, 2> $slots, int $divisor): void {
    $a = $v->map(fn(Row $r): int => $r->touch())->count();
    $b = $v->map(fn(Row $r): Row => new Row())->count();
    $c = $v->map(fn(Row $r): int => ++$r->id)->count();
    $d = $slots->map(fn(Row $r): int => $r->id % $divisor)->first();
    $e = $slots->filter(fn(Row $r): bool => $r->touch() > 0)->isEmpty();
    $f = $v->filter(fn(Row $r): bool => true)->contains(needle($v));
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(6, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::stdReduce', $code);
            self::assertStringNotContainsString('php::stdIndexOfFused<', $code);
            self::assertStringNotContainsString('php::stdEndpointFused<', $code);
            self::assertStringNotContainsString('php::stdEmptyFused(', $code);
        });
    }

    public function testNativeSlotProofTracksLocalsCopiesAndCheckedParameters(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint16 $id = 0; }
#[Native]
function collect(Row $seed, std::vector<int> $ids): void {
    $v = std::vector<Row>();
    foreach ($ids as $id) {
        $row = new Row();
        $row->id = $id;
        $v->push($row);
    }
    $first = $v->filter(fn(Row $r): bool => $r->id > 0)->first();
    $has = count($v->filter(fn(Row $r): bool => $r->id > 0)) >= 2;
    $seed->id = 7;
    $copy = $seed;
    $a = std::array<Row, 2>();
    $a->fill($seed);
    $seed = null;
    $last = $a->map(fn(Row $r): int => $r->id)->last();
    $index = std::map<int, Row>();
    $index[7] = $copy;
    $found = $index->filter(fn(Row $r): bool => true)->keyExists(7);
    $duplicate = clone $copy;
    $tree = std::orderedMap<int, Row>();
    $tree->insert(1, $duplicate);
    $value = $tree->values()->map(fn(Row $r): int => $r->id)->first();
    $initial = std::vector<Row>([$copy, $duplicate]);
    $id2 = $initial->map(fn(Row $r): int => $r->id)[1];
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php::nativeGcRequireObject(seed,', $code);
            self::assertSame(3, substr_count($code, 'php::stdEndpointFused<'));
            self::assertStringContainsString('php::stdOffsetGetFused<', $code);
            self::assertStringContainsString(') break;', $code);
            self::assertStringNotContainsString('php::detail::visitFusedEntries(', $code);
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
        });
    }

    public function testNativeSlotProofRejectsUncertainBindingsAndLoopBackEdges(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function check(?Row $maybe, Row $arg, bool $flag): void {
    $v = std::vector<Row>();
    $v->push($maybe);
    $one = $v->map(fn(Row $r): int => $r->id)->first();
    $other = std::vector<Row>();
    if ($flag) { $arg = null; }
    $other[] = $arg;
    $two = $other->map(fn(Row $r): int => $r->id)->first();
    $loop = std::vector<Row>();
    $row = new Row();
    while ($flag) {
        $loop->push($row);
        $row = null;
    }
    $three = $loop->map(fn(Row $r): int => $r->id)->first();
    $partial = std::vector<Row>();
    if ($flag) { $candidate = new Row(); }
    $partial->push($candidate);
    $four = $partial->map(fn(Row $r): int => $r->id)->first();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::stdEndpointFused<'));
            self::assertSame(4, substr_count($code, 'php::detail::visitFusedEntries('));
        });
    }

    public function testNativeSlotProofRemovesOnlyRedundantChecks(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function main(): void {
    $rows = std::vector<Row>();
    $rows->reserve(10);
    for ($i = 0; $i < 10; ++$i) { $rows->push(new Row()); }
    $kept = $rows->filter(fn(Row $r): bool => $r->id > 0);
    $first = $kept->first();
    $n = $rows->filter(fn(Row $r): bool => $r->id > 0)->count();
    foreach ($rows->filter(fn(Row $r): bool => $r->id > 0) as $row) { ++$n; }
    $a = std::array<Row, 2>();
    $a[1] = new Row();
    $a[0] = new Row();
    $last = $a->map(fn(Row $r): int => $r->id)->last();
    $v = std::vector<Row>(4);
    $v->fill(new Row());
    $at = $v->filter(fn(Row $r): bool => true)[1];
    $m = std::map<int, Row>();
    $m[5] = new Row();
    $has = $m->filter(fn(Row $r): bool => $r->id > 0)->keyExists(5);
    $tree = std::orderedMap<int, Row>();
    $tree[1] = new Row();
    $id = $tree->values()->map(fn(Row $r): int => $r->id)->first();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::stdEndpointFused<'));
            self::assertStringContainsString('php::stdOffsetGetFused<', $code);
            self::assertStringContainsString('php::stdReduceEntries<php::Int>', $code);
            self::assertStringContainsString('php::stdKeyExistsFused<', $code);
            self::assertStringNotContainsString('php::detail::visitFusedEntries(', $code);
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
        });
    }

    public function testNativeSlotProofForInitializersAndInsertedClones(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
#[Native] class Store { public std::vector<Row> $rows; public Row $item; }
function main(): void {
    $row = new Row();
    $v = std::vector<Row>([new Row(), clone $row]);
    $v->insert(0, new Row());
    $id = $v->map(fn(Row $r): int => $r->id)->first();
    $index = std::orderedMap<int, Row>();
    $index->insert(1, clone $row);
    $last = $index->values()->map(fn(Row $r): int => $r->id)->last();
    $store = new Store();
    $partial = std::vector<Row>([new Row(), $store->item]);
    $missing = $partial->map(fn(Row $r): int => $r->id)->first();
    $store->rows->push(new Row());
    $field = $store->rows->map(fn(Row $r): int => $r->id)->first();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::stdEndpointFused<'));
            self::assertSame(2, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringNotContainsString('visitFusedEntries(v_ref,', $code);
            self::assertStringNotContainsString('visitFusedEntries(index_ref,', $code);
        });
    }

    public function testNativeSlotProofStopsAtEscapesAndUncertainWrites(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function change(std::vector<Row> $v): void { $v[0] = null; }
function check(std::vector<Row> $input, bool $flag, Row $item): void {
    $items = std::vector<Row>();
    $item = null;
    $items->push($item);
    $unknown = $items->map(fn(Row $r): int => $r->id)->first();
    $fromArg = $input->map(fn(Row $r): int => $r->id)->first();
    $a = std::array<Row, 2>();
    $a[0] = new Row();
    $a[0] = new Row();
    if ($flag) { $a[1] = new Row(); }
    $partial = $a->map(fn(Row $r): int => $r->id)->first();
    $v = std::vector<Row>();
    $v[] = new Row();
    $before = $v->map(fn(Row $r): int => $r->id)->first();
    change($v);
    $after = $v->map(fn(Row $r): int => $r->id)->first();
    $loop = std::vector<Row>();
    $loop->push(new Row());
    while ($flag) {
        $again = $loop->map(fn(Row $r): int => $r->id)->first();
        $loop[0] = null;
    }
    $full = $loop->filter(fn(Row $r): bool => $r->id > 0)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(6, substr_count($code, 'php::stdEndpointFused<'));
            self::assertSame(5, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertSame(1, substr_count($code, 'php::nativeRequireObject(r,'));
        });
    }

    public function testTwoConsumersShareTheTypedPipelineAndKeepBothAccumulators(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function totals(std::vector<uint16> $v, std::array<uint8, 3> $a, std::vector<Row> $rows, int $min): void {
    $kept = $v->filter(fn(uint16 $n): bool => $n >= $min);
    $count = $kept->count();
    $sum = $kept->reduce(fn(int $sum, uint16 $n): int => $sum + $n, 0);
    $mapped = $a->map(fn(uint8 $n): uint8 => $n * 3);
    $wrapped = $mapped->reduce(fn(uint8 $s, uint8 $n): uint8 => $s + $n, 250);
    $rounded = $mapped->reduce(fn(float32 $s, uint8 $n): float32 => $s + $n, 0.0);
    $selected = $rows->filter(fn(Row $r): bool => $r->id > 0);
    $total = $selected->reduce(fn(int $s, Row $r): int => $s + $r->id, 0);
    $size = count($selected);
    $page = $v->filter(fn(uint16 $n): bool => $n > 0)->slice(-2);
    $n1 = count($page);
    $s1 = $page->reduce(fn(int $s, uint16 $n): int => $s + $n, 10);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'for ('));
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertSame(1, substr_count($code, '.filteredWindow('));
            self::assertMatchesRegularExpression('/uint8_t \w+ = static_cast<uint8_t>/', $code);
            self::assertMatchesRegularExpression('/float \w+ = static_cast<float>/', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdReduce', $code);
            self::assertStringNotContainsString('php::copyStdContainer', $code);
        });
    }

    public function testTwoConsumersKeepObservableOrDependentIntermediates(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 0; }
function totals(std::vector<int> $v, std::map<int, int> $m, std::vector<Row> $rows, int $d): void {
    $a = $v->filter(fn(int $x): bool => $x > 0);
    $na = count($a);
    $sa = $a->reduce(fn(int $s, int $x): int => $s + $x * $na, 0);
    $b = $v->filter(fn(int $x): bool => $x > 0);
    $nb = $b->count();
    $sb = $b->reduce(fn(int $s, int $x): int => $s + $x, $nb);
    $c = $v->filter(fn(int $x): bool => $x > 0);
    $nc = count($c);
    $sc = $c->reduce(fn(int $s, int $x): int => $s + $x, 0);
    $also = $c->first();
    $map = $m->filter(fn(int $x): bool => $x > 0);
    $nm = $map->count();
    $sm = $map->reduce(fn(int $s, int $x): int => $s + $x, 0);
    $e = $rows->filter(fn(Row $r): bool => true);
    $ne = $e->count();
    $se = $e->reduce(fn(int $s, Row $r): int => $s + ++$r->id, 0);
    $f = $v->filter(fn(int $x): bool => $x > 0);
    $nf = $f->count();
    $sf = $f->reduce(fn(int $s, int $x): int => $s + $x % $d, 0);
    $g = $v->filter(fn(int $x): bool => $x > 0);
    $ng = $g->first();
    $sg = $g->reduce(fn(int $s, int $x): int => $s + $x, 0);
    $h = $v->filter(fn(int $x): bool => $x > 0);
    $nh = $h->count();
    $unrelated = 42;
    $sh = $h->reduce(fn(int $s, int $x): int => $s + $x, 0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(8, substr_count($code, 'php::stdTransform<'));
            self::assertSame(8, substr_count($code, 'php::stdReduce<'));
        });
    }

    public function testAdjacentStdTemporariesReuseTheChainPlanner(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function totals(std::vector<uint8> $v, std::array<int, 3> $a, std::vector<Row> $rows,
                std::orderedMap<uint16, int> $tree, int $offset): int {
    $scaled = $v->map(fn(uint8 $n): uint8 => $n * 10);
    $selected = $scaled->filter(fn(uint8 $n): bool => $n > 200);
    $page = $selected->slice($offset, 2);
    $total = $page->reduce(fn(int $s, uint8 $n): int => $s + $n, 0);
    $rounded = $a->map(fn(int $x): float32 => 16777216.0 + $x);
    $n = count($rounded->filter(fn(float32 $x): bool => $x === 16777216.0));
    $values = $tree->values();
    $kept = $values->filter(fn(int $x): bool => $x > 0);
    $first = $kept[0];
    $matches = $rows->filter(fn(Row $r): bool => $r->id > 0);
    $row = $matches->first();
    $keys = $tree->keys();
    foreach ($keys as $key) { $total += $key; }
    $last = $v->filter(fn(uint8 $n): bool => $n > 0);
    return $last->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdReduce<'));
            self::assertSame(1, substr_count($code, 'php::stdReduceEntries<php::Int>'));
            self::assertSame(1, substr_count($code, 'php::stdSliceRange<1>'));
            self::assertStringContainsString('php::stdOffsetGetFused<php::StdLookup::Sequence', $code);
            self::assertStringContainsString('php::stdEndpointFused<false, php_row *>', $code);
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::copyStdContainer', $code);
        });
    }

    public function testAdjacentStdTemporariesStayMaterializedWhenObservable(): void
    {
        $this->withSource(<<<'PHP'
function traceNumber(int $x): int { echo $x; return $x; }
function seed(std::vector<int> $v): int { $v->clear(); return 1; }
function observe(std::vector<int> $v): void {
    $twice = $v->filter(fn(int $x): bool => $x > 0);
    $n = $twice->count();
    if ($n > 0) { echo $twice->first(); }
    $separate = $v->filter(fn(int $x): bool => $x > 0);
    $v->push(10);
    $next = $separate->count();
    $effects = $v->map(fn(int $x): int => traceNumber($x));
    $first = $effects->first();
    $original = $v->filter(fn(int $x): bool => $x > 0);
    $sum = $original->reduce(fn(int $s, int $x): int => $s + $x, seed($v));
    $escaped = $v->filter(fn(int $x): bool => $x > 0);
    $copy = $escaped;
    $size = $copy->count();
    $unsafe = $v->filter(fn(int $x): bool => $x > 0);
    foreach ($unsafe as $item) { $v->push($item); }
    $calls = 0;
    $captured = $v->filter(function(int $x) use (&$calls): bool { ++$calls; return $x > 0; });
    $found = $captured->first();
}
function dynamicRead(std::vector<int> $v): array {
    $tmp = $v->filter(fn(int $x): bool => $x > 0);
    $size = $tmp->count();
    return compact('size');
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(8, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::stdEndpointFused<', $code);
            self::assertStringNotContainsString('php::stdTransformFused<', $code);
        });
    }

    public function testTernaryCallbacksFuseInTransformsFiltersAndReducers(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 1; }
function query(std::vector<uint8> $v, std::array<int, 3> $a, std::vector<Row> $rows,
               std::orderedMap<uint16, int> $tree, bool $positive, int $cap): void {
    $total = $v->filter(fn(uint8 $n): bool => $positive ? $n > 0 : $n === 0)
               ->map(fn(uint8 $n): uint8 => $n > $cap ? $cap : $n * 10)
               ->reduce(fn(int $s, uint8 $n): int => $n > $s ? $n : $s, 0);
    $n = count($a->map(fn(int $x): float32 => $x === 0 ? 0.0 : 16777216.0 + $x)
                 ->filter(fn(float32 $x): bool => $x === 16777216.0));
    $last = $tree->values()->map(fn(int $n): int => $n ?: 7)
                 ->filter(fn(int $n): bool => $n < 0 ? false : ($positive ? $n > 0 : true))->last();
    $first = $rows->map(fn(Row $r): int => $r->id > $cap ? $cap : $r->id)->first();
    $rem = $a->map(fn(int $x): int => $x === 0 ? 0 : 20 % $x)
             ->reduce(fn(int $s, int $n): int => $s + $n, 0);
    $size = $a->map(fn(int $n): int => $n < 0 ? -$n : $n)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'php::stdReduce<'));
            self::assertSame(2, substr_count($code, 'php::stdEndpointFused<'));
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringContainsString('.size()', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::copyStdContainer', $code);
        });
    }

    public function testTernaryFusionChecksTheConditionAndBothArmsBeforeSkippingWork(): void
    {
        $this->withSource(<<<'PHP'
function traceNumber(int $n): int { echo $n; return $n; }
function unsafe(std::vector<int> $v, int $divisor): void {
    $a = $v->map(fn(int $n): int => traceNumber($n) > 0 ? 1 : 0)->count();
    $b = $v->map(fn(int $n): int => $n === 0 ? traceNumber($n) : $n)->count();
    $c = $v->map(fn(int $n): int => $n ?: traceNumber(7))->first();
    $d = $v->map(fn(int $n): int => $n === 0 ? 0 : $n % $divisor)[0];
    $e = $v->map(fn(int $n): float => $n > 0 ? 1.0 : 0)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(5, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::stdEndpointFused<', $code);
            self::assertStringNotContainsString('php::stdOffsetGetFused<', $code);
            self::assertStringNotContainsString('php::stdReduce', $code);
        });
    }

    public function testStdCountComparisonsStopWithoutMaterializingOrReducing(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function test(std::vector<uint8> $v, std::array<int, 4> $a, std::map<int, int> $m,
              std::vector<Row> $rows): bool {
    $any = $v->filter(fn(uint8 $n): bool => $n > 0)->count() > 0;
    $none = count($a->filter(fn(int $n): bool => $n < 0)) === 0;
    $many = 10 <= count($v->filter(fn(uint8 $n): bool => $n > 0));
    $exact = $m->filter(fn(int $n): bool => $n > 0)->count() === 2;
    $few = $rows->filter(fn(Row $r): bool => $r->id > 0)->count() < 4;
    $size = count($v->map(fn(uint8 $n): uint8 => $n * 3)) > 1;
    $kept = $v->filter(fn(uint8 $n): bool => $n > 8);
    return 3 >= count($kept);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(6, substr_count($code, ') break;'));
            self::assertMatchesRegularExpression('/if\s*\(\+\+\w+ > 0/', $code);
            self::assertMatchesRegularExpression('/if\s*\(\+\+\w+ >= 10/', $code);
            self::assertMatchesRegularExpression('/if\s*\(\+\+\w+ > 2/', $code);
            self::assertMatchesRegularExpression('/if\s*\(\+\+\w+ > 3/', $code);
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringContainsString('.size()', $code);
            self::assertStringNotContainsString('php::stdReduce', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
        });
    }

    public function testStdCountComparisonsPreserveUnsafeAndNonPipelineCalls(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function test(std::vector<int> $v, std::vector<Row> $rows, int $limit, int $d, array $a): void {
    $dynamic = count($v->filter(fn(int $n): bool => $n > 0)) >= $limit;
    $mod = $v->filter(fn(int $n): bool => $n % $d > 0)->count() > 0;
    $fraction = count($v->filter(fn(int $n): bool => $n < 100)) < 1.5;
    $changed = count($rows->map(fn(Row $r): int => ++$r->id)) > 0;
    $other = count($a) === 0;
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringNotContainsString(') break;', $code);
            self::assertSame(3, substr_count($code, 'php::stdReduce<'));
            self::assertStringContainsString('php::stdTransform<', $code);
        });
    }

    public function testBuiltinCountConsumesStdPipelinesWithoutMaterializingTheirResults(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 1; }
function sizes(std::vector<uint16> $v, std::array<int, 3> $a, std::map<string, int> $m,
               std::orderedMap<uint16, int> $tree, std::vector<Row> $rows, int $offset): void {
    $n = count($v->map(fn(uint16 $x): uint8 => $x * 3));
    $k = count($v->map(fn(uint16 $x): uint8 => $x * 3)->filter(fn(uint8 $x): bool => $x < 64));
    $s = count($a->filter(fn(int $x): bool => $x > 0)->slice($offset, 1));
    $h = count($m->values()->filter(fn(int $x): bool => $x > 0));
    $t = count($tree->keys()->filter(fn(uint16 $x): bool => $x < 8));
    $r = count($rows->filter(fn(Row $r): bool => $r->id > 0)->slice(-1));
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, 'php::stdReduce<'));
            self::assertSame(4, substr_count($code, 'php::stdReduceEntries<php::Int>'));
            self::assertSame(2, substr_count($code, 'php::stdSliceRange<1>'));
            self::assertSame(1, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertStringContainsString('.size()', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('php::copyStdContainer', $code);
            self::assertStringNotContainsString('php::fn::count(', $code);
        });
    }

    public function testBuiltinCountKeepsEffectfulTransformsAndStoredResults(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 0; }
function sizes(std::vector<Row> $rows, std::vector<int> $v): void {
    $changed = count($rows->map(fn(Row $r): int => ++$r->id));
    $stored = $v->filter(fn(int $n): bool => $n > 0);
    $n = count($stored);
    $first = $stored->first();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(2, substr_count($code, 'php::stdTransform<'));
            self::assertStringNotContainsString('php::stdReduce', $code);
        });
    }

    public function testNativeFilteredSlicesShareSlotChecksAcrossWindowsAndConsumers(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public uint8 $id = 1; public float32 $score = 1.0; }
function pages(std::vector<Row> $v, std::array<Row, 3> $a, Row $other, int $offset, int $size): void {
    $count = $v->filter(fn(Row $r): bool => $r !== $other)->slice(1, 2)->count();
    $sum = $v->filter(fn(Row $r): bool => $r->id > 0)->slice($offset, $size)
             ->map(fn(Row $r): uint8 => $r->id * 10)
             ->reduce(fn(int $s, uint8 $x): int => $s + $x, 0);
    $last = $a->slice(1)->filter(fn(Row $r): bool => $r->id > 0)->slice(-1)->last();
    $ids = $v->filter(fn(Row $r): bool => $r->id > 0)->slice(-2)
             ->reduce(fn(int $s, Row $r): int => $s + $r->id, 0);
    $at = $v->map(fn(Row $r): float32 => $r->score + 1.0)->slice(1, 2)[0];
    $hit = $v->filter(fn(Row $r): bool => true)->slice(1, 4)->slice(-2)->getOrDefault(1, $other);
    $exists = $a->map(fn(Row $r): int => $r->id)->slice(0, 0)->keyExists(0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(7, substr_count($code, 'php::detail::visitFusedEntries('));
            self::assertSame(6, substr_count($code, 'php::stdSliceRange<1>'));
            self::assertSame(1, substr_count($code, 'php::stdSliceRange<2>'));
            self::assertSame(3, substr_count($code, 'php::stdReduceEntries<php::Int>'));
            self::assertStringContainsString('stdEndpointFused<true, php_row *>', $code);
            self::assertStringContainsString('stdOffsetGetFused<php::StdLookup::Sequence, float>', $code);
            self::assertStringContainsString('stdGetOrDefaultFused<php::StdLookup::Sequence, php_row *>', $code);
            self::assertStringContainsString('stdKeyExistsFused<php::StdLookup::Sequence>', $code);
            self::assertStringNotContainsString('php::nativeRequireObject(r,', $code);
            self::assertStringNotContainsString('php::stdTransform', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
        });
    }

    public function testNativeSlicesKeepEffectfulBoundsAndNonReplayableCallbacksStaged(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function bound(std::vector<Row> $v): int { $v->clear(); return 0; }
function pages(std::vector<Row> $v, int $i): void {
    $a = $v->filter(fn(Row $r): bool => true)->slice(bound($v), 2)->count();
    $b = $v->filter(fn(Row $r): bool => true)->slice(0, ++$i)->count();
    $c = $v->filter(fn(Row $r): bool => $r->id % $i === 0)->slice(-1)->count();
    $d = $v->map(fn(Row $r): int => ++$r->id)->slice(0, 1)->count();
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(4, substr_count($code, 'php::stdTransform<'));
            self::assertSame(4, substr_count($code, 'php::stdSlice<'));
            self::assertStringNotContainsString('php::detail::visitFusedEntries(', $code);
        });
    }

    public function testNativeContainerAlgorithmsKeepTypedResults(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Item { public int $id = 0; }
#[Native] function select(std::vector<Item> $items): std::vector<Item> {
    return $items->filter(fn(Item $i): bool => $i->id > 0)->map(fn(Item $i): Item => $i)->slice(0);
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php::stdTransformFused<php::StdVector<php_item *>, php_item *, true, true>', $code);
            self::assertStringNotContainsString('php::stdTransform<', $code);
            self::assertStringContainsString('typephp_result = php::stdTransformFused<', $code);
            self::assertStringContainsString('php::detail::visitFusedEntries(', $code);
            self::assertStringContainsString('php::stdSliceRange<1>', $code);
            self::assertStringNotContainsString('php::stdSlice<', $code);
            self::assertStringNotContainsString('copyStdContainer', $code);
            self::assertStringNotContainsString('typephp_call_cached(', $code);
            self::assertStringNotContainsString('StdContainerBox', $code);
        });
    }

    public function testNativeContainerResultUsesCallerStorage(): void
    {
        $this->withSource(<<<'PHP'
namespace Items {
    #[\Native] class Item { public int $value = 0; }
    #[\Native] function getItems(): std::vector<Item> {
        $items = std::vector<Item>();
        $items[] = new Item();
        return $items;
    }
    #[\Native] function forward(): std::vector<Item> {
        return getItems();
    }
    #[\Native] function snapshot(std::vector<Item> $borrowed): std::vector<Item> {
        return $borrowed;
    }
    #[\Native] function makeMap(): std::map<int, Item> {
        $map = std::map<int, Item>();
        return $map;
    }
    #[\Native] function makeOrdered(): std::orderedMap<int, Item> {
        $ordered = std::orderedMap<int, Item>();
        return $ordered;
    }
    #[\Native] function makeArray(): std::array<Item, [2]> {
        $pair = std::array<Item, [2]>();
        return $pair;
    }
    #[\Native] function cleanup(): std::vector<Item> {
        $original = std::vector<Item>();
        try {
            return $original;
        } finally {
            $original->clear();
        }
    }
}
namespace {
    use function Items\getItems as fetch;
    function main(): void {
        $items = fetch();
        $items[0]->value++;
    }
}
PHP, function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('void php_items__getitems(php::StdVector<php_items__item *> &typephp_result)', $code);
            self::assertStringContainsString('typephp_result = std::move(items_ref);', $code);
            self::assertStringContainsString('typephp_result = std::move(map_ref);', $code);
            self::assertStringContainsString('typephp_result = std::move(ordered_ref);', $code);
            self::assertStringContainsString('auto &pair_ref = typephp_result;', $code);
            self::assertStringNotContainsString('typephp_result = pair_ref;', $code);
            self::assertStringContainsString('typephp_result = borrowed_ref;', $code);
            self::assertStringContainsString('php_items__getitems(typephp_result);', $code);
            self::assertStringContainsString('php_items__getitems(items_ref)', $code);
            self::assertMatchesRegularExpression('/tmp_var_\d+_ref = original_ref;/', $code);
            self::assertMatchesRegularExpression('/typephp_result = std::move\(tmp_var_\d+_ref\);/', $code);
            self::assertSame(6, substr_count($code, 'php::NativeContainerRootFrame<'));
            self::assertStringNotContainsString('StdContainerBox', $code);
            self::assertStringNotContainsString('toStdContainer', $code);
            self::assertStringNotContainsString('php::Var items', $code);
            self::assertStringNotContainsString('typephp_read_property_cached(', $code);
            self::assertStringNotContainsString('typephp_write_property_cached(', $code);
        });
    }

    public function testNativeVectorReuseRequiresPrivateUnobservedStorage(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function inspect(std::vector<Row> $v): int { return $v->capacity(); }
function example(int $n, Row $row): void {
    for ($i = 0; $i < $n; $i++) {
        $privateRows = std::vector<Row>();
        $privateRows[] = $row;
        echo count($privateRows), $privateRows[0]->id;
        $visible = std::vector<Row>();
        echo $visible->capacity();
        $borrowed = std::vector<Row>();
        echo inspect($borrowed);
        $sized = std::vector<Row>(2);
        $filled = std::vector<Row>([$row]);
        $released = std::vector<Row>();
        unset($released);
        $iterated = std::vector<Row>();
        foreach ($iterated as $entry) { echo $entry->id; }
    }
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(1, substr_count($code, '.reuseEmptyVector()'));
            self::assertStringContainsString('privateRows_ref.reuseEmptyVector()', $code);
            foreach (['visible', 'borrowed', 'released', 'iterated'] as $name) {
                self::assertStringContainsString($name . '_ref.emplace()', $code);
            }
            self::assertStringContainsString('sized_ref.emplace(2)', $code);
            self::assertStringContainsString('filled_ref.replace(', $code);
        });
    }

    public function testOnlyExclusiveFixedArrayResultsUseCallerStorage(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row {}
function inspect(std::array<Row, 2> $v): void {}
#[Native] function make(Row $row): std::array<Row, 2> {
    $direct = std::array<Row, 2>();
    $direct[0] = $row;
    return $direct;
}
#[Native] function borrow(): std::array<Row, 2> {
    $borrowed = std::array<Row, 2>();
    inspect($borrowed);
    return $borrowed;
}
#[Native] function choose(bool $flag): std::array<Row, 2> {
    $choice = std::array<Row, 2>();
    if ($flag) { return std::array<Row, 2>(); }
    return $choice;
}
#[Native] function cleanup(): std::array<Row, 2> {
    $saved = std::array<Row, 2>();
    try { return $saved; } finally { $saved->clear(); }
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('auto &direct_ref = typephp_result;', $code);
            self::assertSame(1, substr_count($code, '_ref = typephp_result;'));
            foreach (['borrowed', 'choice', 'saved'] as $name) {
                self::assertStringContainsString('auto ' . $name . ' = std::make_unique<', $code);
            }
        });
    }

    public function testContainerGuardFactsOnlyMergeContinuingBranches(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row {}
function guarded(bool $b): int {
    if ($b) { $v = std::vector<Row>(); }
    if (!isset($v)) { return 0; }
    return count($v);
}
function joined(bool $b, bool $c): int {
    if ($b) { $x = std::vector<int>(); }
    elseif ($c) { return 0; }
    else { throw new Exception(); }
    return count($x);
}
function uncertain(bool $b, bool $c): int {
    if ($b) { $y = std::vector<int>(); }
    elseif ($c) { echo 1; }
    else { return 0; }
    return count($y);
}
function skip(int $n): void {
    for ($i = 0; $i < $n; $i++) {
        if ($i) { $z = std::vector<Row>(); }
        if (empty($z)) { continue; }
        echo count($z);
    }
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            foreach (['v', 'x', 'z'] as $name) {
                self::assertStringContainsString($name . '_ref.value().size()', $code);
                self::assertStringNotContainsString($name . '_ref.get(', $code);
            }
            self::assertStringContainsString('y_ref.get("y").size()', $code);
        });
    }

    public function testNativeFixedArrayForwardsOnlyUncaughtResults(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row {}
#[Native] function build(Row $row, bool $early): std::array<Row, 2> {
    $pair = std::array<Row, 2>();
    $pair[0] = $row;
    if ($early) { return $pair; }
    $pair[1] = $row;
    return $pair;
}
#[Native] function forward(Row $row, bool $early): std::array<Row, 2> {
    if ($early) { return build($row, true); }
    $result = build($row, false);
    $result[0] = $row;
    return $result;
}
#[Native] function guarded(Row $row, bool $early): std::array<Row, 2> {
    try { return build($row, $early); }
    catch (Exception $e) { return std::array<Row, 2>(); }
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('auto &pair_ref = typephp_result;', $code);
            self::assertStringContainsString('auto &result_ref = typephp_result;', $code);
            self::assertStringContainsString('php_build(typephp_result, ', $code);
            self::assertStringContainsString('php_build(result_ref, ', $code);
            self::assertStringNotContainsString('typephp_result = pair_ref;', $code);
            self::assertStringNotContainsString('typephp_result = result_ref;', $code);
            self::assertSame(1, substr_count($code, 'php::NativeContainerRootFrame<'));
            self::assertMatchesRegularExpression('/php_build\(tmp_var_\d+_ref, /', $code);
        });
    }

    public function testStdGuardsProveOnlyBindingsValidOnEveryPath(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Row { public int $id = 1; }
function guarded(bool $flag): void {
    if ($flag) {
        $rows = std::vector<Row>([new Row()]);
        $ids = std::vector<int>([1]);
    }
    if (!isset($rows, $ids) || count($ids) === 0) { return; }
    for ($i = 0; $i < count($ids); ++$i) { echo $rows[$i]->id; }
    foreach ([1] as $k) { echo count($rows); unset($ids); }
    echo count($rows), count($ids);
}
function elements(bool $flag): void {
    if ($flag) { $map = std::map<int, Row>(); }
    if (isset($map[1]->id) && count($map)) { echo count($map); }
    if (!empty($map[1])) { echo count($map); }
    echo isset($map) ? count($map) : 0;
    echo empty($map) ? 0 : count($map);
    echo count($map);
}
function uncertain(bool $flag): void {
    if ($flag) { $x = std::vector<Row>(); }
    if ($flag || isset($x)) { echo count($x); }
    if (!isset($x) && $flag) { return; }
    echo count($x);
}
function repeated(bool $flag): void {
    if ($flag) { $v = std::vector<Row>(); }
    while (isset($v) && count($v)) { echo count($v); unset($v); }
    echo count($v);
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringNotContainsString('rows_ref.get(', $code);
            self::assertStringContainsString('rows_ref.value().offsetGet(', $code);
            self::assertSame(1, substr_count($code, 'ids_ref.get("ids").size()'));
            self::assertSame(1, substr_count($code, 'map_ref.get("map").size()'));
            self::assertSame(2, substr_count($code, 'x_ref.get("x").size()'));
            self::assertSame(1, substr_count($code, 'v_ref.get("v").size()'));
            self::assertSame(2, substr_count($code, 'v_ref.value().size()'));
        });
    }

    public function testNativeSelectionWritesIntoOneTypedDestination(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Item {}
#[Native] function items(): std::vector<Item> { return std::vector<Item>(); }
#[Native] function choose(bool $b): std::vector<Item> {
    return match ($b) {
        true => items(),
        false => std::vector<Item>([new Item()]),
    };
}
function example(bool $b): void {
    $v = $b ? items() : choose($b);
    echo count($v);
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php_items(typephp_result)', $code);
            self::assertStringContainsString('php_items(v_ref)', $code);
            self::assertStringContainsString('php_choose(v_ref, ', $code);
            self::assertSame(1, substr_count($code, 'php::NativeContainerRootFrame<'));
            self::assertStringNotContainsString('StdContainerBox', $code);
            self::assertStringNotContainsString('toStdContainer', $code);
        });
    }

    public function testNativeResultUsesRootedSlotsOnlyWhenNeeded(): void
    {
        $this->withSource(<<<'PHP'
#[Native] class Item {}
#[Native] function items(): std::vector<Item> { return std::vector<Item>(); }
function example(bool $b): void {
    $direct = items();
    if ($b) {
        $v = items();
        echo count($v);
    }
    echo count($v);
    if (isset($v)) { echo count($v); }
    $v = std::vector<Item>();
    $v = $v->copy();
    unset($v);
    echo count($v);
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('php_items(direct_ref)', $code);
            self::assertSame(1, substr_count($code, 'php::NativeContainerSlot<'));
            self::assertSame(2, substr_count($code, 'v_ref.replace('));
            self::assertSame(2, substr_count($code, 'v_ref.value().size()'));
            self::assertSame(2, substr_count($code, 'v_ref.get("v").size()'));
            self::assertStringContainsString('v_ref.emplace()', $code);
            self::assertStringContainsString('v_ref.reset()', $code);
            self::assertStringNotContainsString('StdContainerBox', $code);
        });
    }

    public function testReturnedContainerBindingStorage(): void
    {
        $this->withSource(<<<'PHP'
function pair(): std::array<int, 2> { return std::array<int, 2>(); }
function example(bool $b): int {
    $plain = pair();
    $plain[0] = 1;
    if ($b) { $conditional = pair(); }
    return count($plain) + count($conditional);
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertStringContainsString('auto &plain_ref = php::toStdContainer<', $code);
            self::assertStringContainsString('conditional_ref.bind(conditional, ', $code);
            self::assertStringContainsString('conditional_ref.get("conditional").size()', $code);
        });
    }

    public function testCheckedBindingOnlyUsesProvenValues(): void
    {
        $this->withSource(<<<'PHP'
function example($box, bool $b): void {
    if ($b) {
        $v = $box->toStdVector<int>();
        echo $v[0];
    }
    if (isset($v)) { echo $v[0]; }
    if (!empty($v)) { echo $v[0]; }
    echo $v[0];
    unset($v);
    echo $v[0];
}
function joined($box, bool $b): void {
    if ($b) { $items = $box->toStdVector<int>(); }
    else { $items = std::vector<int>([1]); }
    echo $items[0];
    if ($b) { unset($items); }
    echo $items[0];
    if (!isset($items)) { $items = std::vector<int>([2]); }
    echo $items[0];
}
PHP, static function (CompilerTest $compiler, string $file): void {
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertSame(3, substr_count($code, 'v_ref.value().offsetGet('));
            self::assertSame(2, substr_count($code, 'v_ref.get("v").offsetGet('));
            self::assertStringContainsString('v_ref.reset(v)', $code);
            self::assertSame(2, substr_count($code, 'items_ref.value().offsetGet('));
            self::assertSame(1, substr_count($code, 'items_ref.get("items").offsetGet('));
        });
    }

    private function withSource(string $source, callable $check): void
    {
        global $translator;
        $file = sys_get_temp_dir() . '/generic-' . bin2hex(random_bytes(12)) . '.php';
        file_put_contents($file, '<?php ' . $source);
        try {
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $check($translator, $file);
        } finally {
            unlink($file);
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
        yield 'native jsonEncode mixed field' => [
            '#[Native] class Item { public mixed $data; } function f(Item $v) { echo $v->jsonEncode(); }',
            'Item::$data -> unsupported value type',
        ];
        yield 'native jsonEncode polymorphic field' => [
            '#[Native] class Base {} #[Native] class Child extends Base {} '
            . '#[Native] class Group { public std::vector<Base> $items; } '
            . 'function f(Group $group) { echo $group->jsonEncode(); }', 'Group::$items -> Base has subclasses',
        ];
        yield 'native jsonEncode arity' => [
            '#[Native] class Item {} function f(Item $v) { echo $v->jsonEncode(0, 1, 2); }', 'expects 0 to 2',
        ];
        yield 'native jsonEncode named arguments' => [
            '#[Native] class Item {} function f(Item $v) { echo $v->jsonEncode(depth: 2); }', 'positional arguments',
        ];
        yield 'jsonEncode dynamic element' => [
            'function f() { $v = std::vector<any>(); echo $v->jsonEncode(); }', 'statically known',
        ];
        yield 'jsonEncode nested mixed property' => [
            'class Item { public mixed $payload; } class Order { public std::vector<Item> $items; } '
            . 'function f() { $v = std::vector<Order>(); echo $v->jsonEncode(); }',
            'Order::$items -> Item::$payload',
        ];
        yield 'jsonEncode dynamic class' => [
            '#[AllowDynamicProperties] class Item {} class Order { public std::map<string, Item> $items; } '
            . 'function f(std::vector<Order> $v) { echo $v->jsonEncode(); }',
            'Order::$items -> Item allows dynamic properties',
        ];
        yield 'jsonEncode polymorphic class' => [
            'class Base {} class Derived extends Base { public int $x; } '
            . 'function f(std::vector<Base> $v) { echo $v->jsonEncode(); }', 'Base has subclasses',
        ];
        yield 'jsonEncode arity' => [
            'function f() { $v = std::vector<int>(); echo $v->jsonEncode(0, 1, 2); }', 'expects 0 to 2',
        ];
        $native = '#[Native] class N { public std::func<(N): N> $cb; } ';
        foreach (['while ($b) { $cb = $n->cb; break; }', 'if ($b) { $cb = $n->cb; }',
            'try { $cb = $n->cb; } catch (Error $e) {}',
            'switch ($b) { case true: $cb = $n->cb; break; }'] as $branch) {
            yield "possibly uninitialized $branch" => [
                $native . 'function f(N $n, bool $b) { ' . $branch . ' $cb($n); }', 'may be uninitialized',
            ];
        }
        yield 'native interface parameter' => [$native . 'interface I { public function f(std::func<(N): N> $cb): void; }', 'Zend class boundary'];
        yield 'native interface result' => [$native . 'interface I { public function f(): std::func<(): N>; }', 'Zend class boundary'];
        yield 'null callback argument' => ['class A {} function f(std::func<(A): A> $fn) { $fn(null); }', 'argument type'];
        yield 'list default' => ['class P { public std::list<int> $v = ["bad"]; }', 'declared element type'];
        yield 'dict default' => ['class P { public static std::dict<string,int> $v = [1 => 1]; }', 'declared key type'];
        foreach (['vector<int>()' => '[] = "23"', 'array<int,2>()' => '[0] = 1.5', 'map<int,A>()' => '[1] = null',
            'orderedMap<string,bool>()' => '["a"] = 1', 'vector<float>()' => '[] = "1.5"'] as $type => $write) {
            yield "strict $type" => ['class A {} function f() { $v = std::' . $type . '; $v' . $write . '; }', 'value must have type'];
        }
        foreach (['$v[1] = 1', '$v[1] += 1', 'unset($v[1])', 'isset($v[1])', 'echo $v[1]'] as $write) {
            yield "strict key $write" => ['function f() { $v = std::map<string,int>(); ' . $write . '; }', 'key must have type'];
        }
        foreach (['list<int>', 'dict<int,int>'] as $kind) {
            yield "unset $kind" => ['function f() { $v = std::' . $kind . '(); unset($v); }', 'bindings cannot be unset'];
        }
        $local = 'function f($raw) { $v = std::vector<int>(); ';
        foreach (['$v = $raw;', '[$v] = $raw;', 'foreach ($raw as $v) {}', 'foreach ($raw as $v => $x) {}'] as $write) {
            yield "replace $write" => [$local . $write . ' }', 'binding'];
        }
        yield 'recovered binding' => ['function f($x) { $v = $x->toStdVector<int>(); $v = 1; }', 'bindings cannot be replaced'];
        yield 'clear argument' => [$local . '$v->clear(1); }', 'takes no arguments'];
        yield 'clear during iteration' => [$local . 'foreach ($v as $x) { $v->clear(); } }', 'structurally modify'];
        foreach (['pop()', 'remove(0)'] as $method) {
            yield "$method during iteration" => [$local . 'foreach ($v as $x) { $v->' . $method . '; } }', 'structurally modify'];
            yield "$method on array" => ['function f(std::array<int,2> $a) { $a->' . $method . '; }', 'requires std::vector'];
        }
        foreach (['count(1)', 'copy(1)', 'keyExists()', 'getOrDefault(1)', 'pop(1)', 'remove()'] as $method) {
            yield "arity $method" => [$local . '$v->' . $method . '; }', 'positional argument'];
        }
        foreach (['push(1)', 'insert(0, 1)', 'resize(3)'] as $method) {
            yield "$method during iteration" => [$local . 'foreach ($v as $x) { $v->' . $method . '; } }', 'structurally modify'];
        }
        foreach (['push()', 'insert(0)', 'resize()', 'first(0)', 'last(1)', 'capacity(2)', 'fill()'] as $method) {
            yield "arity $method" => [$local . '$v->' . $method . '; }', 'positional argument'];
        }
        foreach (['push("v")', 'insert(0, "v")', 'fill("v")'] as $method) {
            yield "wrong value $method" => [$local . '$v->' . $method . '; }', 'value must have type'];
        }
        foreach (['insert("1", 2)', 'resize(2.5)'] as $method) {
            yield "wrong size or index $method" => [$local . '$v->' . $method . '; }', 'key must have type'];
        }
        $map = 'function f(std::map<uint16,float32> $m) { ';
        foreach (['insert(1, 3.5)', 'remove(0)'] as $method) {
            yield "map $method during iteration" => [$map . 'foreach ($m as $x) { $m->' . $method . '; } }', 'structurally modify'];
        }
        yield 'map insert key' => [$map . '$m->insert("key", 2.0); }', 'key must have type'];
        yield 'map insert value' => [$map . '$m->insert(2, "value"); }', 'value must have type'];
        yield 'map remove key' => [$map . '$m->remove(false); }', 'key must have type'];
        yield 'map push' => [$map . '$m->push(10); }', 'requires std::vector'];
        yield 'map first' => [$map . '$m->first(); }', 'requires std::vector'];
        yield 'vector keys' => [$local . '$v->keys(); }', 'requires std::map'];
        yield 'array resize' => ['function f(std::array<int,2> $a) { $a->resize(1); }', 'requires std::vector'];
        yield 'projection key width' => ['function take(std::vector<int16> $v) {} ' . $map . 'take($m->keys()); }', 'matching std container'];
        yield 'projection value width' => ['function take(std::vector<float> $v) {} ' . $map . 'take($m->values()); }', 'matching std container'];
        yield 'native projection cannot escape' => ['#[Native] class Entry {} function f(std::map<int,Entry> $m) { $x = std::any($m->values()); }', 'Native'];
        foreach (['private int', 'public static int', 'public ?int', 'public array'] as $declaration) {
            yield "invalid column $declaration" => [
                'class Row { ' . $declaration . ' $x; } function f(std::vector<Row> $rows) { $rows->column("x"); }',
                'public non-nullable scalar instance property',
            ];
        }
        yield 'transform class mismatch' => [
            'class A {} class B {} function f(std::vector<A> $v) { $v->transform(fn(A $x): B => new B()); }',
            'callback return type must be',
        ];
        yield 'unique objects' => [
            'class Row {} function f(std::vector<Row> $v) { $v->unique(); }', 'requires scalar',
        ];
        foreach (['swapRemove(0)', 'sort()', 'reverse()', 'appendAll($v)', 'transform(fn(int $n): int => $n)',
            'removeIf(fn(int $n): bool => true)'] as $method) {
            yield "$method during iteration" => [$local . 'foreach ($v as $x) { $v->' . $method . '; } }', 'structurally modify'];
        }
        foreach (['slice()', 'slice(1, 2, 3)', 'indexOf()', 'sort(1, 2)', 'filter()', 'swapRemove()'] as $method) {
            yield "arity $method" => [$local . '$v->' . $method . '; }', 'positional argument'];
        }
        foreach (['slice("0")', 'slice(1, 1.5)', 'swapRemove(true)'] as $method) {
            yield "wrong algorithm index $method" => [$local . '$v->' . $method . '; }', 'key must have type'];
        }
        yield 'wrong indexOf needle' => [$local . '$v->indexOf("a"); }', 'value must have type'];
        yield 'vector filter type' => [$local . '$v->filter(fn(string $s): bool => true); }', 'matching std::func'];
        yield 'vector filter predicate' => [$local . '$v->filter(fn(int $n): int => $n); }', 'return type'];
        yield 'vector map unknown' => [$local . '$m = $v->map($raw); }', 'matching std::func'];
        yield 'vector map void' => [$local . '$m = $v->map(function(int $n): void {}); }', 'matching std::func'];
        yield 'vector map by reference' => [$local . '$m = $v->map(function(int &$n): int { return $n; }); }', 'matching std::func'];
        yield 'vector reduce initial' => [$local . '$v->reduce(fn(int $a, int $b): int => $a, ""); }', 'matching std::func'];
        yield 'vector reduce result' => [$local . '$v->reduce(fn(int $a, int $b): string => "", 1); }', 'return type'];
        yield 'sort comparator' => [$local . '$v->sort(fn(int $a, int $b): bool => $a < $b); }', 'return type'];
        yield 'sort arity' => [$local . '$v->sort(fn(int $x): int => $x); }', 'matching std::func'];
        yield 'map cannot reverse' => [$map . '$m->reverse(); }', 'requires std::vector'];
        yield 'array cannot swap remove' => ['function f(std::array<int,3> $a) { $a->swapRemove(0); }', 'requires std::vector'];
        yield 'matrix slicing' => ['function f(std::array<int,[2,2]> $a) { $rows = $a->slice(1); }', 'one-dimensional'];
        yield 'typed map result' => [$local . '$r = $v->map(fn(int $n): string => "x"); $r->push(1); }', 'value must have type'];
        yield 'typed filter result' => ['function take(std::vector<int> $v) {} function f(std::vector<uint16> $v) { take($v->filter(fn(int $x): bool => true)); }', 'matching std container'];
        $bytes = 'function f(std::vector<uint8> $v) { ';
        yield 'inline varint' => ['use varint_types; ' . $bytes . '$v->map(fn(uint8 $n): uint8 => $n); }', 'require native scalar arithmetic'];
        yield 'map fusion key width' => ['function f(std::map<uint16, uint8> $m) { $m->keys()->map(fn(uint8 $k): int => $k); }', 'must match container element storage'];
        yield 'map fusion bad projection arity' => ['function f(std::orderedMap<int, int> $m) { $m->values(1)->count(); }', 'positional argument'];
        yield 'projection slice wrong offset' => ['function f(std::orderedMap<string, int> $m) { $m->keys()->slice("a")->count(); }', 'key must have type'];
        yield 'projection slice wrong width' => ['function f(std::map<uint16, uint8> $m) { $m->keys()->slice(1)->map(fn(uint8 $n): int => $n); }', 'must match container element storage'];
        yield 'fusion slice wrong length' => [$bytes . '$v->slice(0, true)->count(); }', 'key must have type'];
        yield 'indexed map wrong key' => [$bytes . '$x = $v->map(fn(uint8 $n): int => $n)["1"]; }', 'key must have type'];
        yield 'indexed filter wrong width' => [$bytes . '$x = $v->filter(fn(uint16 $n): bool => true)[0]; }',
            'must match container element storage'];
        yield 'foreach by reference' => [$bytes . 'foreach ($v->map(fn(uint8 $n): int => $n) as &$n) {} }', 'Cannot use &'];
        yield 'foreach wrong element width' => [$bytes . 'foreach ($v->filter(fn(uint16 $n): bool => true) as $n) {} }',
            'must match container element storage'];
        yield 'fusion slice missing offset' => [$bytes . '$v->slice()->first(); }', 'positional argument'];
        yield 'fusion wrong lookup index' => [$bytes . '$v->filter(fn(uint8 $x): bool => true)->keyExists("1"); }', 'key must have type'];
        yield 'fusion wrong lookup default' => [$bytes . '$v->map(fn(uint8 $x): bool => true)->getOrDefault(0, 1); }', 'value must have type'];
        yield 'unused map wrong width' => [$bytes . '$v->map(fn(uint16 $x): uint8 => $x + 1)->count(); }', 'must match container element storage'];
        yield 'unused chain wrong type' => [$bytes . '$v->map(fn(uint8 $x): bool => true)->map(fn(int $n): int => 1)->isEmpty(); }', 'matching std::func'];
        yield 'fusion wrong index needle' => [$bytes . '$v->map(fn(uint8 $x): bool => $x > 0)->indexOf("yes"); }', 'value must have type'];
        yield 'fusion wrong query width' => [$bytes . '$v->filter(fn(uint16 $x): bool => true)->first(); }', 'must match container element storage'];
        yield 'fusion reduce element storage' => [$bytes . '$v->map(fn(uint8 $x): uint16 => $x)->reduce(fn(int $s, uint8 $x): int => $s + $x, 0); }', 'must match container element storage'];
        yield 'fusion reduce accumulator' => [$bytes . '$v->filter(fn(uint8 $x): bool => true)->reduce(fn(uint8 $s, uint8 $x): uint16 => $s + $x, 0); }', 'accumulator and return storage'];
        yield 'fusion storage boundary' => [$bytes . '$v->map(fn(uint8 $x): uint16 => $x)->filter(fn(uint8 $x): bool => true); }', 'must match container element storage'];
        yield 'fusion invalid inner predicate' => [$bytes . '$v->filter(fn(uint8 $x): int => $x)->map(fn(int $x): int => $x); }', 'return type'];
        yield 'fusion invalid inner arity' => [$bytes . '$v->filter(fn(uint8 $x): bool => true, 2)->map(fn(int $x): int => $x); }', 'positional argument'];
        yield 'inline signedness' => [$bytes . '$a = $v->map(fn(int8 $x): int => $x); }', 'must match container element storage'];
        yield 'inline width mismatch' => [$bytes . '$v->sort(fn(uint8 $a, uint16 $b): int => $a <=> $b); }', 'must match container element storage'];
        yield 'inline ordinary int' => [$local . '$a = $v->filter(fn(uint8 $x): bool => true); }', 'must match container element storage'];
        yield 'inline composite' => [$bytes . '$a = $v->map(fn(?uint8 $x): int => 1); }', 'nullable or composite'];
        yield 'inline sort result' => [$bytes . '$v->sort(fn(uint8 $a, uint8 $b): int8 => $a <=> $b); }', 'fixed-width return type'];
        yield 'inline accumulator' => [$bytes . '$v->reduce(fn(uint16 $a, uint8 $b): uint8 => $a + $b, 0); }', 'accumulator and return storage'];
        yield 'inline reference' => [$bytes . '$i = 0; $a = $v->map(function(uint8 $n) use (&$i): int { return $n + $i; }); }', 'require direct inlining'];
        yield 'inline this' => ['class C { public int $n = 1; public function f(std::vector<uint8> $v) { $a = $v->map(fn(uint8 $x): int => $x + $this->n); } }', 'require direct inlining'];
        yield 'inline list' => ['function f(std::list<int> $v) { $v->map(fn(int $x): uint8 => $x); }', 'require a C++ Std container'];
        yield 'inline dict' => ['function f(std::dict<string,int> $v) { $v->map(fn(int $x): uint8 => $x); }', 'require a C++ Std container'];
        yield 'inline wrong return' => [$bytes . '$a = $v->map(fn(uint8 $x): uint16 => "bad"); }', 'closure return'];
        yield 'inline unrelated method' => ['function f($obj) { $obj->map(fn(uint8 $x): int => $x); }', 'require a C++ Std container'];
        yield 'inline stored closure' => [$bytes . '$fn = fn(uint8 $x): int => $x; $a = $v->map($fn); }', 'only allowed'];
        yield 'inline typed result' => ['function take(std::vector<int> $v) {} ' . $bytes . 'take($v->map(fn(uint8 $x): uint8 => $x)); }', 'matching std container'];
        yield 'inline thread input' => ['function f() { $t = std::thread(fn(uint8 $x): int => $x, 1); }', 'only allowed'];
        yield 'inline thread output' => ['function f() { $t = std::thread(fn(): float32 => 1.0); }', 'only allowed'];
        yield 'algorithm callable' => ['function f(std::vector<int> $v, callable $cb) { $a = $v->map($cb); }', 'matching std::func'];
        yield 'algorithm invokable' => ['class Inv { public function __invoke(int $x): int { return $x; } } ' . $local . '$a = $v->map(new Inv()); }', 'matching std::func'];
        yield 'wrong contains value' => [$local . '$v->contains("1"); }', 'value must have type'];
        yield 'wrong fallback' => [$local . '$v->getOrDefault(0, "1"); }', 'value must have type'];
        yield 'wrong list fallback' => ['function f(std::list<int> $v) { $v->getOrDefault(0, "a"); }', 'value must have type'];
        yield 'wrong keyExists key' => ['function f(std::map<uint8,int> $v) { $v->keyExists("a"); }', 'key must have type'];
        yield 'wrong remove index' => [$local . '$v->remove("1"); }', 'key must have type'];
        yield 'wrong row shape' => ['function f(std::array<int,[2,3]> $m) { $row = std::array<int,2>(); $m->contains($row); }', 'matching array row'];
        yield 'typed copy' => [$local . '$copy = $v->copy(); $copy[] = "s"; }', 'value must have type'];
        yield 'typed list copy' => ['function f(std::list<int> $v) { $copy = $v->copy(); $copy[] = "s"; }', 'value must have type'];
        $native = '#[Native] class A {} #[Native] class B {} function f(std::vector<A> $items) { ';
        yield 'native sort needs comparator' => [$native . '$items->sort(); }', 'requires a comparator'];
        yield 'native filter wrong class' => [$native . '$items->filter(fn(B $b): bool => true); }', 'parameter class'];
        yield 'native slice cannot escape' => [$native . '$x = std::any($items->slice(0)); }', 'Native'];
        yield 'native map cannot escape' => [$native . '$x = std::any($items->map(fn(A $a): A => $a)); }', 'Native'];
        yield 'wrong native push' => [$native . '$items->push(new B()); }', 'native class'];
        yield 'wrong native fill' => [$native . '$items->fill(new B()); }', 'native class'];
        yield 'wrong native insert' => [$native . '$items->insert(0, new B()); }', 'native class'];
        yield 'wrong native needle' => [$native . '$items->contains(new B()); }', 'native class'];
        yield 'wrong native default' => [$native . '$items->getOrDefault(0, new B()); }', 'native class'];
        yield 'wrong fused native default' => [
            $native . '$b = new B(); $items->filter(fn(A $a): bool => true)->getOrDefault(0, $b); }', 'native class',
        ];
        yield 'native copy cannot escape' => [$native . '$x = std::any($items->copy()); }', 'Native'];
        yield 'foreach dict index' => ['function f(array $raw) { $d = std::dict<string,int>(); foreach ($raw as $d[0]) {} }', 'key must have type'];
        yield 'foreach dict key target' => ['function f(array $raw) { $d = std::dict<int,int>(); foreach ($raw as $d["x"] => $v) {} }', 'key must have type'];
        yield 'foreach typed source' => ['function f(std::list<int> $src) { $d = std::list<string>(); foreach ($src as $d[]) {} }', 'value must have type'];
        yield 'property literal' => ['class A { public std::list<int> $v = []; } function f(A $a) { $a->v = ["a"]; }', 'declared element type'];
        yield 'property unset' => ['class A { public std::list<int> $v = []; } function f(A $a) { unset($a->v); }', 'bindings cannot be unset'];
        foreach (['list<int>' => 'list<string>', 'dict<string,int>' => 'dict<int,int>',
            'vector<int>' => 'vector<float>', 'array<int,2>' => 'array<int,3>'] as $parent => $child) {
            yield "property $parent" => ['class A { public std::' . $parent . ' $v; } class B extends A { public std::' . $child . ' $v; }', 'must be compatible'];
        }
        $takes = 'function take(std::vector<int> $v) {} ';
        foreach (['std::vector<string>()', 'std::array<int,2>()', 'v: std::vector<float>()', '123', 'null', '[]',
            '$s', '$ok ? $s : $raw', 'match ($ok) { true => $raw, false => $s }'] as $expr) {
            yield "argument $expr" => [$takes . 'function f(bool $ok, $raw) { $s = std::vector<string>(); take(' . $expr . '); }', 'matching std container'];
        }
        yield 'wrong return as argument' => [$takes . 'function g(): std::vector<float> { return std::vector<float>(); } function f() { take(g()); }', 'matching std container'];
        yield 'wrong method argument' => ['final class C { public function run(std::vector<int> $v) {} } function f(C $c) { $c->run(std::vector<string>()); }', 'matching std container'];
        yield 'wrong constructor argument' => ['class C { public function __construct(std::vector<int> $v) {} } function f() { new C(std::vector<string>()); }', 'matching std container'];
        yield 'wrong shape' => ['function take(std::array<int,[2,3]> $m) {} function f() { take(std::array<int,[3,2]>()); }', 'matching std container'];
        yield 'wrong class' => ['class A {} class B extends A {} function take(std::map<int,A> $m) {} function f() { take(std::map<int,B>()); }', 'matching std container'];
        yield 'wrong recovery' => [$local . '$r = $v->toStdVector<string>(); }', 'matching std container'];
        yield 'wrong local result' => ['function f() { $fn = function(int $x) { $n = 1; return $n; }; $fn = fn(string $s) => $s; }', 'matching callback'];
        yield 'match type' => ['function f(int $n) { $cb = match ($n) { 0 => fn(int $i) => $i, default => fn(int $j) => $j }; $cb("s"); }', 'argument type'];
        yield 'if type' => ['function f(bool $ok) { if ($ok) $cb = fn(int $i) => $i; else $cb = fn(string $s) => $s; }', 'matching callback'];
        yield 'immediate call' => ['function f() { (fn(int $x) => $x)("str"); }', 'argument type'];
        yield 'manual signature' => ['function f(#[\TypePhp\Internal\StdSignature("int","int")] callable $cb) {}', 'generic syntax'];
        yield 'manual container' => ['function f(#[\TypePhp\Internal\StdContainer("vector", Type::Int)] $v) {}', 'generic syntax'];
        yield 'nested exit' => ['function f(int $v): std::list<int> { switch ($v) { default: while (true) { break 2; } return std::list<int>(); } }', 'All normal paths'];
        yield 'do break' => ['function f(bool $ok): std::list<int> { do { if ($ok) break; return std::list<int>(); } while ($ok); }', 'All normal paths'];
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
        yield 'invalid recovery key' => ['function f($x) { $v = $x->toStdMap<float, int>(); }', 'int or string'];
        yield 'runtime type constant' => ['function f() { echo Type::Int; }', 'compile-time attributes'];
        yield 'imported runtime type constant' => ['namespace App; use Type as T; function f() { echo T::String; }', 'compile-time attributes'];
        yield 'invalid dict key' => ['function f($x) { $v = $x->toStdDict<bool, int>(); }', 'int or string'];
        yield 'mismatched conversion result' => ['function f($x): std::vector<string> { return $x->toStdVector<int>(); }', 'matching'];
        yield 'global box conversion' => ['function f($x) { global $v; $v = $x->toStdVector<int>(); }', 'non-static local'];
        yield 'incompatible box rebind' => ['function f($x) { $v = std::vector<int>(); unset($v); $v = $x->toStdVector<string>(); }', 'matching boxed'];
        yield 'unset during traversal' => ['function f() { $v = std::vector<int>(); foreach ($v as $n) { unset($v); } }', 'during foreach'];
        yield 'unset array during traversal' => ['function f() { $v = std::array<int, 2>(); foreach ($v as $n) { unset($v); } }', 'during foreach'];
        yield 'unset property box' => ['class C { public std::vector<int> $v; } function f(C $c) { unset($c->v); }', 'bindings cannot be unset'];
        $pair = 'function pair(): std::array<int, 2> { return std::array<int, 2>(); } ';
        yield 'different shape on rebind' => [$pair . 'function triple(): std::array<int, 3> { return std::array<int, 3>(); }
            function f(bool $b) { if ($b) { $x = pair(); } else { $x = triple(); } }', 'matching boxed'];
        yield 'rebind during iteration' => [$pair . 'function f() { $x = pair(); foreach ($x as $n) { $x = pair(); } }', 'during foreach'];
        yield 'global result' => [$pair . 'function f() { global $x; $x = pair(); }', 'non-static local'];
        yield 'wrong return' => ['function f(): std::array<int,[2,3]> { return std::array<int,[3,2]>(); }', 'matching'];
        yield 'missing return' => ['function f(bool $v): std::vector<int> { if ($v) { return std::vector<int>(); } }', 'All normal paths'];
        yield 'wrong PHP array' => ['function f(): std::list<int> { return std::dict<int,int>(); }', 'identical'];
        yield 'native escape' => ['#[Native] class Item {} function f(): std::vector<Item> { return std::vector<Item>(); }', 'GC root'];
        $items = '#[Native] class Item {} #[Native] function items(): std::vector<Item> { return std::vector<Item>(); } ';
        yield 'native return element' => [$items . '#[Native] class Child extends Item {}
            #[Native] function f(std::vector<Child> $v): std::vector<Item> { return $v; }', 'matching'];
        yield 'native return dimensions' => [$items . '#[Native] function f(std::array<Item, [2]> $a): std::array<Item, [3]> { return $a; }', 'matching'];
        yield 'native return kind' => [$items . '#[Native] function f(): std::orderedMap<int, Item> { return items(); }', 'matching'];
        yield 'native return mixed' => [$items . '#[Native] function f(mixed $v): std::vector<Item> { return $v; }', 'matching'];
        yield 'native return Zend method' => [$items . 'class Z { function f(): std::vector<Item> { return items(); } }', 'GC root'];
        yield 'native result to mixed' => [$items . 'function f(): mixed { return items(); }', 'typed destination'];
        yield 'native result to any' => [$items . 'function f() { $v = items(); std::any($v); }', 'boundary'];
        yield 'native result direct any' => [$items . 'function f() { std::any(items()); }', 'typed destination'];
        yield 'native result method any' => [$items . 'function f() { $v = items(); $v->toAny(); }', 'boundary'];
        yield 'native result global' => [$items . 'function f() { global $v; $v = items(); }', 'non-static local'];
        yield 'native mismatched ternary' => [$items . 'function f(bool $b) { $v = $b ? items() : std::map<int, Item>(); }', 'matching'];
        yield 'native mismatched match dimensions' => [$items . 'function f(int $n) {
            $v = match ($n) { 0 => std::array<Item, 2>(), default => std::array<Item, 3>() }; }', 'matching'];
        yield 'native nullable selection' => [$items . 'function f(bool $b) { $v = $b ? items() : null; }', 'matching'];
        yield 'native nested mismatch' => [$items . 'function f(bool $b) {
            $v = $b ? items() : match ($b) { true => items(), default => std::vector<int>() }; }', 'matching'];
        yield 'native return selection mismatch' => [$items . '#[Native] function f(bool $b): std::vector<Item> {
            return $b ? items() : std::array<Item, 2>(); }', 'matching'];
        yield 'native alias type mismatch' => [$items . 'function f(std::map<int, Item> $v) {
            $src = items(); $v = $src; }', 'matching Native container local'];
        yield 'alias type mismatch' => ['function f(std::vector<int> $v, std::vector<uint16> $src) {
            $v = $src; }', 'matching boxed Std container local'];
        yield 'row shape mismatch' => ['function f(std::array<int, [2, 3]> $m, std::array<int, 2> $r) {
            $r = $m[0]; }', 'matching boxed Std container local'];
        yield 'row parameter mismatch' => ['function g(std::array<int, 2> $r) {}
            function f(std::array<int, [2, 3]> $m) { g($m[0]); }', 'Expected a matching std container'];
        yield 'native rebind kind' => [$items . 'function f() { $v = items(); $v = std::map<int, Item>(); }', 'matching Native container local'];
        yield 'native rebind class' => [$items . '#[Native] class Child extends Item {}
            function f() { $v = std::vector<Child>(); unset($v); $v = items(); }', 'matching Native container local'];
        yield 'native rebind shape' => [$items . 'function f(bool $b) { if ($b) { $v = std::array<Item, [2, 3]>(); }
            else { $v = std::array<Item, [3, 2]>(); } }', 'matching Native container local'];
        yield 'native rebind key' => [$items . 'function f() { $v = std::map<int, Item>(); $v = std::map<string, Item>(); }', 'matching Native container local'];
        yield 'native rebind during foreach' => [$items . 'function f() { $v = items(); foreach ($v as $item) { $v = items(); } }', 'during foreach'];
        yield 'native unset array during foreach' => [$items . 'function f() { $v = std::array<Item, 2>(); foreach ($v as $item) { unset($v); } }', 'during foreach'];
        yield 'native result missing return' => [$items . '#[Native] function f(bool $b): std::vector<Item> { if ($b) { return items(); } }', 'All normal paths'];
        $native = '#[Native] class N {} ';
        $slot = $native . '#[Native] class H { public std::func<(N): N> $fn; } ';
        yield 'Zend property Native input' => ['class H { public std::func<(N): int> $fn; } ' . $native, 'Zend class boundary'];
        yield 'Zend static Native result' => [$native . 'class H { public static std::func<(): N> $fn; }', 'Zend class boundary'];
        yield 'Zend method Native input' => [$native . 'class H { function f(std::func<(N): int> $cb) {} }', 'Zend class boundary'];
        yield 'Zend method Native result' => [$native . 'class H { function f(): std::func<(): N> { return fn(): N => new N(); } }', 'Zend class boundary'];
        yield 'native erased recovery' => [$native . 'function f(mixed $v) { $cb = $v->toStdFunc<(N): int>(); }', 'cannot recover'];
        yield 'native erased assignment' => [$slot . 'function f(H $h, mixed $v) { $h->fn = $v; }', 'matching callback'];
        yield 'native class mismatch' => [$slot . 'class Z {} function f(H $h) { $h->fn = fn(Z $v): Z => $v; }', 'matching callback'];
        yield 'native return mismatch' => [$slot . 'class Z {} function f(H $h) { $h->fn = fn(N $v): N => new Z(); }', 'return type'];
        yield 'native callback mixed argument' => [$slot . 'function f(H $h, mixed $v) { ($h->fn)($v); }', 'argument type'];
        yield 'native callback property in array' => [$slot . 'function f(H $h) { $a = [$h->fn]; }', 'Zend boundary'];
        yield 'native callback local in array' => [$slot . 'function f(H $h) { $fn = $h->fn; $a = [$fn]; }', 'Zend boundary'];
        yield 'native callback passed to Zend' => [$slot . 'function f(H $h) { $fn = $h->fn; var_dump($fn); }', 'Zend boundary'];
        yield 'native callback stored in mixed' => [$slot . 'function f(H $h, mixed $v) { $fn = $h->fn; $v = $fn; }', 'Zend boundary'];
        yield 'native callback appended to array' => [$slot . 'function f(H $h) { $fn = $h->fn; $v = []; $v[] = $fn; }', 'Zend boundary'];
        yield 'native callback to Zend dynamic property' => [$slot . 'function f(H $h, object $z, string $key) { $z->$key = $h->fn; }', 'Zend boundary'];
        yield 'native callback via mixed' => [$slot . 'function g(mixed $v) {} function f(H $h) { $fn = $h->fn; g($fn); }', 'Zend boundary'];
        yield 'native callback factory via mixed' => [$native . 'function g(): std::func<(): N> { return fn(): N => new N(); } function f(): mixed { return g(); }', 'Zend boundary'];
        yield 'native callback captures native object' => [$slot . 'function f(H $h, N $x) { $h->fn = fn(N $v): N => $x; }', 'by-value captures'];
        $classes = 'class A {} class B {} class H { public std::func<(A): A> $fn; } ';
        yield 'class parameter mismatch' => [$classes . 'function f(H $h) { $h->fn = fn(B $b): A => new A(); }', 'matching callback'];
        yield 'class result mismatch' => [$classes . 'function f(H $h) { $h->fn = fn(A $a): B => new B(); }', 'matching callback'];
        yield 'class argument mismatch' => [$classes . 'function f(H $h) { ($h->fn)(new B()); }', 'argument type'];
        yield 'callback argument' => ['function f(std::func<(int): int> $cb) { $cb("x"); }', 'argument type'];
        $holder = 'class H { public std::func<(int): int> $fn; public static std::func<(int): int> $slot; } ';
        foreach (['zend' => '', 'native' => '#[Native] '] as $model => $prefix) {
            $source = $prefix . $holder . 'function f(H $h) { ';
            yield "$model callback assignment" => [$source . '$h->fn = fn(string $x): int => 1; }', 'matching callback'];
            yield "$model static callback result" => [$source . 'H::$slot = fn(int $n): string => "hi"; }', 'matching callback'];
            yield "$model callback reference mismatch" => [$source . '$h->fn = fn(int &$x): int => $x; }', 'matching callback'];
            yield "$model callback read" => [$source . '$fn = $h->fn; $fn("s"); }', 'argument type'];
            yield "$model callback call" => [$source . '($h->fn)(); }', 'argument count'];
            yield "$model static callback call" => [$source . '(H::$slot)("x"); }', 'argument type'];
            yield "$model callback compound" => [$source . '$h->fn += 1; }', 'std::func'];
            yield "$model callback alias" => [$source . '$alias =& $h->fn; }', 'std::func'];
            yield "$model invalid property" => [$source . '$h->fn = 123; }', 'anonymous Closure'];
        }
        yield 'native computed callback property' => ['#[Native] ' . $holder
            . 'function f(H $h, string $name) { $h->$name = fn(int $n): int => $n; }', 'Dynamic native object property'];
        yield 'callback property inheritance' => [$holder . 'class Child extends H { public std::func<(int): bool> $fn; }', 'compatible'];
        yield 'callback property erasure' => [$holder . 'class Child extends H { public Closure $fn; }', 'compatible'];
        yield 'callback property default' => ['class H { public std::func<(): int> $fn = null; }', 'by assignment'];
        yield 'map callback read' => [$holder . 'function f(std::map<int, H> $map) { ($map[1]->fn)("x"); }', 'argument type'];
        yield 'callback count' => ['function f(std::func<(): void> $cb) { $cb(1); }', 'argument count'];
        yield 'callback mismatch' => ['function f(std::func<(int): int> $cb) {} function g() { f(fn(int $n): string => "x"); }', 'matching callback'];
        yield 'missing reference' => ['function f(std::func<(int &): int> $cb) {} function g() { f(fn(int $n): int => $n); }', 'matching callback'];
        yield 'unexpected reference' => ['function f(std::func<(int): int> $cb) {} function g() { f(fn(int &$n): int => $n); }', 'matching callback'];
        yield 'forwarded reference' => ['function f(std::func<(int &): void> $cb) {} function g(std::func<(int): void> $cb) { f($cb); }', 'matching callback'];
        yield 'named reference' => ['function f(std::func<(int): void> $cb) {} function g(int &$n): void {} function h() { f(g(...)); }', 'matching callback'];
        yield 'literal reference' => ['function f(std::func<(int &): void> $cb) { $cb(1); }', 'writable'];
        yield 'temporary reference' => ['function f(std::func<(int &): void> $cb, int $n) { $cb($n + 1); }', 'writable'];
        yield 'wrong reference type' => ['function f(std::func<(int &): void> $cb, string $s) { $cb($s); }', 'argument type'];
        yield 'object reference' => ['function f(std::func<(object &): void> $cb) {}', 'cannot take a reference'];
        foreach (['Stream', 'Box', 'User', 'bigint', 'decimal', 'void'] as $type) {
            yield "$type reference" => ['function f(std::func<(' . $type . ' &): void> $cb) {}', 'Unsupported std::func type'];
        }
        yield 'object to mixed reference' => ['function f(std::func<(mixed &): void> $cb, object $v) { $cb($v); }', 'cannot take a reference'];
        yield 'stream to mixed reference' => ['function f(std::func<(mixed &): void> $cb) { $v = fopen(__FILE__, "r"); $cb($v); }', 'cannot take a reference'];
        yield 'object property to mixed reference' => ['class C { public object $item; } function f(std::func<(mixed &): void> $cb, C $v) { $cb($v->item); }', 'cannot take a reference'];
        yield 'box property to mixed reference' => ['class C { public std::vector<int> $items; } function f(std::func<(mixed &): void> $cb, C $v) { $cb($v->items); }', 'Std containers cannot be passed by reference'];
        yield 'async reference callback' => ['function f(std::func<(int &): void> $cb, int $v) { async $cb($v); }', 'async does not support reference arguments'];
        yield 'container to mixed reference' => ['function f(std::func<(mixed &): void> $cb) { $v = std::vector<int>(); $cb($v); }', 'cannot be passed by reference'];
        yield 'typed array reference' => ['function f(std::func<(array &): void> $cb) { $v = std::list<int>(); $cb($v); }', 'Typed arrays'];
        yield 'readonly reference' => ['class C { public readonly int $v; } function f(std::func<(int &): void> $cb, C $v) { $cb($v->v); }', 'readonly'];
        yield 'explicit reference' => ['function f(std::func<(mixed): void> $cb, int $x) { $cb(std::ref($x)); }', 'explicit reference'];
        yield 'named function' => ['function f(std::func<(int): int> $cb) {} function g(int $x): int {return $x;} function h() { f(g(...)); }', 'matching callback'];
        yield 'local count' => ['function f() { $fn = function(int $a, string $b) {}; $fn = function(int $a) {}; }', 'matching callback'];
        yield 'parameter reassignment' => ['function f(std::func<(int): int> $fn) { $fn = fn(string $s) => 42; }', 'matching callback'];
        yield 'local reference' => ['function f() { $fn = function(int &$a) {}; $fn = function(int $b) {}; }', 'matching callback'];
        yield 'local return' => ['function f() { $fn = fn(int $a) => $a; $fn = fn(int $x) => (string) $x; }', 'matching callback'];
        yield 'local call' => ['function f() { $fn = fn(int $a) => $a; $fn("bad"); }', 'argument type'];
        yield 'return signature' => ['function f(): std::func<(int): int> { return fn(string $s) => 3; }', 'matching callback'];
        yield 'missing callback return' => ['function f(bool $ok): std::func<(): int> { if ($ok) return fn() => 1; }', 'All normal paths'];
        yield 'implicit dynamic' => ['function f(std::func<(int): int> $cb) {} function g() { $x = fn($n) => $n; f($x); }', 'matching callback'];
        yield 'partial return' => ['function f(std::func<(int): int> $cb) {} function g() { f(function ($n) { if ($n) return 1; }); }', 'matching callback'];
        yield 'mixed results' => ['function f(std::func<(int): int> $cb) {} function g() { f(function ($n) { if ($n) return 1; return "x"; }); }', 'matching callback'];
        yield 'known conversion' => ['function f() { $fn = fn(int $a) => $a; $g = $fn->toStdFunc<(string): int>(); }', 'matching callback'];
        yield 'non closure conversion' => ['function f() { $x = 123; $fn = $x->toStdFunc<(): void>(); }', 'anonymous Closure'];
        yield 'object ref conversion' => ['function f($x) { $fn = $x->toStdFunc<(object &): void>(); }', 'cannot take a reference'];
        yield 'returned call' => ['function f(): std::func<(int): int> {return fn($n) => $n;} function g() { f()("x"); }', 'argument type'];
        yield 'converted call' => ['function f($x) { $x->toStdFunc<(int): int>()("x"); }', 'argument type'];
        yield 'callback unset' => ['function f() { $cb = fn() => 4; unset($cb); }', 'Cannot unset'];
        yield 'captured signature' => ['function f() { $fn = fn(int $v) => $v; $wrapper = fn() => $fn("bad"); $wrapper(); }', 'argument type'];
        yield 'aliased callback' => ['function f() { $fn = fn() => 1; $alias =& $fn; }', 'std::func'];
        yield 'foreach target' => ['function f(array $a) { $fn = fn() => 1; foreach ($a as $fn) {} }', 'std::func'];
        yield 'ternary mismatch' => ['function f(bool $ok) { $fn = $ok ? fn(int $v) => $v : fn(string $s) => $s; }', 'matching callback'];
        yield 'erased signature' => ['function f(std::func<(): int> $cb) {} function g() { $arr = [fn() => 1]; f($arr[0]); }', 'matching callback'];
        yield 'callback variable to named' => ['function f() { $fn = fn(int $n) => $n; $fn = abs(...); }', 'matching callback'];
        yield 'conversion from named' => ['function f() { $fn = abs(...)->toStdFunc<(int): int>(); }', 'anonymous Closure'];
        yield 'illegal void return' => ['function f() { $fn = function (): void { return 42; }; }', 'void'];
        yield 'illegal void arrow' => ['function f() { $fn = fn(): void => 42; }', 'void'];
        yield 'bare return' => ['function f() { $fn = function (): mixed { return; }; }', 'return'];
        yield 'loop break' => ['function f() { $fn = function (int $n): int { while (true) { if ($n) break; return 1; } }; }', 'return'];
        yield 'switch break' => ['function f() { $fn = function (int $n): int { switch ($n) { case 0: break; default: return 1; } }; }', 'return'];
        yield 'declared mismatch' => ['function f() { $fn = fn(int $v): int => "bad"; }', 'closure return'];
        yield 'incomplete result' => ['function f() { $fn = function (int $x): int { if ($x) return $x; }; }', 'return'];
        yield 'object not closure' => ['function f() { $x = new stdClass(); $cb = $x->toStdFunc<(): void>(); }', 'anonymous Closure'];
        yield 'dynamic' => ['function f(std::func<(): void> $cb) {} function g($cb) { f($cb); }', 'matching callback'];
    }
}
