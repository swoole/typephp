<?php

namespace TypePhp\Tests;

use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Syntax\AsyncLowering;
use TypePhp\Syntax\Node\Async_;
use TypePhp\Syntax\Node\AsyncBlock;
use TypePhp\Syntax\Node\Await_;
use TypePhp\Syntax\ParserFactory;

final class AsyncSyntaxTest extends TestCase
{
    public function testRawNodesRetainLocationsAndOrdinaryPhpUsesTheSameGrammar(): void
    {
        foreach (['8.4', '8.5'] as $version) {
            $php = PhpVersion::fromString($version);
            $parser = (new ParserFactory())->createForVersion($php);
            $ast = $parser->parse(<<<'CODE'
<?php
$a = async /* launch */ \Example\fetch(1);
async (function () {})();
await /* wait */ $a, $b;
CODE);
            self::assertInstanceOf(Async_::class, $ast[0]->expr->expr);
            self::assertSame(2, $ast[0]->expr->expr->getStartLine());
            self::assertInstanceOf(Async_::class, $ast[1]->expr);
            self::assertInstanceOf(Await_::class, $ast[2]);
            self::assertSame(4, $ast[2]->getStartLine());
            self::assertSame(['a', 'b'], array_column($ast[2]->vars, 'name'));

            $ordinary = <<<'CODE'
<?php
function async($v) { return $v; }
async(function () {});
await($p);
$obj->async($a);
A::await($b);
$x = <<<'TEXT'
async f(); await $x;
TEXT;
// await $p;
CODE;
            $upstream = (new \PhpParser\ParserFactory())->createForVersion($php);
            self::assertEquals($upstream->parse($ordinary), $parser->parse($ordinary));
        }
    }

    public function testBlocksHaveTheirOwnBodyAndLowerToAParameterlessTask(): void
    {
        $code = <<<'CODE'
<?php
async /* detached */ { logEvent(); }
$p = async {
    $child = async { return $value; };
    await $child;
    return $child;
};
await $p;
CODE;
        foreach (['8.4', '8.5'] as $version) {
            $php = PhpVersion::fromString($version);
            $raw = (new ParserFactory())->createForVersion($php)->parse($code);
            self::assertInstanceOf(AsyncBlock::class, $raw[0]->expr);
            $block = $raw[1]->expr->expr;
            self::assertInstanceOf(AsyncBlock::class, $block);
            self::assertSame(3, $block->getStartLine());
            self::assertSame(7, $block->getEndLine());
            self::assertInstanceOf(AsyncBlock::class, $block->stmts[0]->expr->expr);
            self::assertInstanceOf(Await_::class, $block->stmts[1]);

            $ast = (new ParserFactory(true))->createForVersion($php)->parse($code);
            self::assertSame(['runtime'], $ast[0]->getAttribute('typephpAsyncRuntime'));
            foreach ([$ast[0]->expr, $ast[1]->expr->expr] as $start) {
                self::assertSame('async', $start->getAttribute('typephpAsync'));
                self::assertSame('TypePhp\Async\Promise', $start->class->toString());
                self::assertSame('start', $start->name->name);
                $task = $start->args[0]->value;
                self::assertInstanceOf(Expr\Closure::class, $task);
                self::assertTrue($task->getAttribute(AsyncLowering::BLOCK));
                self::assertSame([], $task->params);
                self::assertSame([], $start->args[1]->value->items);
            }
        }
    }

    public function testLaunchCapturesOperandsOnceAndAwaitReassignsEachVariable(): void
    {
        $parser = (new ParserFactory(true))->createForHostVersion();
        $ast = $parser->parse('<?php $p = async $o->{$method}($i++, f()); await $p, $q;');
        self::assertCount(3, $ast);
        self::assertSame(['runtime'], $ast[0]->getAttribute('typephpAsyncRuntime'));
        $start = $ast[0]->expr->expr;
        self::assertSame('TypePhp\Async\Promise', $start->class->toString());
        self::assertSame('start', $start->name->name);
        $task = $start->args[0]->value;
        self::assertTrue($task->static);
        self::assertCount(4, $task->params);
        $values = array_column($start->args[1]->value->items, 'value');
        self::assertSame('o', $values[0]->name);
        self::assertSame('method', $values[1]->name);
        self::assertInstanceOf(Expr\PostInc::class, $values[2]);
        self::assertInstanceOf(Expr\FuncCall::class, $values[3]);
        self::assertInstanceOf(Expr\Variable::class, $task->expr->args[0]->value);
        foreach ([1 => 'p', 2 => 'q'] as $index => $name) {
            $assign = $ast[$index]->expr;
            self::assertSame($name, $assign->var->name);
            self::assertSame('result', $assign->expr->name->name);
            self::assertSame($name, $assign->expr->args[0]->value->name);
        }
        self::assertFalse($parser->parse('<?php async(1);')[0]->hasAttribute('typephpAsyncRuntime'));
    }

    public function testStdFactoriesActivateOnlyTheRequestedComponents(): void
    {
        $parser = (new ParserFactory(true))->createForHostVersion();
        $ast = $parser->parse(<<<'PHP'
<?php
namespace App;
$c = std::chan(1);
$d = \std::CHAN(2);
$l = std::latch(count($urls));
$s = std::socket(AF_INET, SOCK_STREAM);
$router = std::router(':9501');
$other = \std::ROUTER('127.0.0.1:0', []);
PHP);
        self::assertSame(['runtime', 'chan', 'latch', 'socket', 'router'], $ast[0]->getAttribute('typephpAsyncRuntime'));
        foreach (['Channel', 'Channel', 'Latch', 'Socket', 'Router', 'Router'] as $i => $class) {
            $call = $ast[0]->stmts[$i]->expr->expr;
            self::assertSame('TypePhp\\Async\\' . $class, $call->class->toString());
            self::assertSame('create', $call->name->name);
        }
        $ordinary = $parser->parse(<<<'PHP'
<?php
namespace App;
std::int(1);
Vendor\std::chan(2);
Vendor\std::router(':9501');
namespace\std::latch(2);
$o->socket();
socket();
chan();
sync();
PHP);
        self::assertFalse($ordinary[0]->hasAttribute('typephpAsyncRuntime'));
    }

    public static function invalidSyntax(): iterable
    {
        yield ['async $x = f();'];
        yield ['async { return 1;'];
        yield ['$p = async { return 1; } await $p;'];
        yield ['$x = await $p;'];
        yield ['await $p->value;'];
        yield ['await $data[0];'];
        yield ['await $$name;'];
        yield ['async $notACall;'];
        yield ['async f(...);'];
        yield ['async f(&$x);'];
        yield ['$x = async f() . "!";'];
        yield ['$x = async f() ? 1 : 0;'];
        yield ['$obj->p = async f() ?? null;'];
        yield ['$data["p"] = async { return 1; } ?? null;'];
        yield ['if ($p = async f()) {}'];
        yield ['std::chan(...);'];
        yield ['std::router(...);'];
    }

    #[DataProvider('invalidSyntax')]
    public function testInvalidSyntax(string $source): void
    {
        $this->expectException(Error::class);
        (new ParserFactory(true))->createForHostVersion()->parse('<?php ' . $source);
    }
}
