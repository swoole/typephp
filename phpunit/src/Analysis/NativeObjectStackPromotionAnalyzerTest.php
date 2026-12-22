<?php

namespace TypePhp\Tests\Analysis;

use PhpParser\Node;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\NativeObjectStackPromotionAnalyzer;

final class NativeObjectStackPromotionAnalyzerTest extends TestCase
{
    private function analyze(string $body, array $unsafeMethods = []): array
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(
            "<?php function test(): void {\n{$body}\n}",
        );
        self::assertNotNull($ast);
        $function = $ast[0];
        self::assertInstanceOf(Node\Stmt\Function_::class, $function);

        $analyzer = new NativeObjectStackPromotionAnalyzer(
            static fn (Node\Expr\New_ $new): ?string => $new->class instanceof Node\Name
                ? $new->class->toString()
                : null,
            static fn (string $class): bool => str_starts_with($class, 'Native'),
            static fn (string $_class, string $method): bool => !in_array($method, $unsafeMethods, true),
        );
        return $analyzer->analyze($function->stmts);
    }

    public function testPromotesPropertyAndSafeMethodReceiver(): void
    {
        $result = $this->analyze(<<<'PHP'
$point = new NativePoint();
$point->x = 21;
echo $point->x * 2;
$point->touch();
PHP);

        self::assertSame(['point'], array_keys($result));
        self::assertSame('NativePoint', $result['point']['class']);
    }

    public function testRejectsAliasReturnArgumentAndUnsafeMethod(): void
    {
        self::assertSame([], $this->analyze('$value = new NativeValue(); $alias = $value;'));
        self::assertSame([], $this->analyze('$value = new NativeValue(); consume($value);'));
        self::assertSame([], $this->analyze('$value = new NativeValue(); return $value;'));
        self::assertSame([], $this->analyze(
            '$value = new NativeValue(); $value->publish();',
            ['publish'],
        ));
    }

    public function testRejectsUnusedOrReassignedAllocation(): void
    {
        self::assertSame([], $this->analyze('for ($i = 0; $i < 2; $i++) { $value = new NativeValue(); }'));
        self::assertSame([], $this->analyze('$value = new NativeValue(); $value = null;'));
    }

    public function testRepeatedReceiversAreLocalToTheirDefiningStatementList(): void
    {
        $result = $this->analyze(<<<'PHP'
foreach ($rows as $row) {
    $outer = new NativeRow($row);
    if ($row) {
        $inner = new NativeCell();
        while ($next) {
            $inner->value += $outer->read();
        }
    }
}
PHP);
        self::assertSame(['outer', 'inner'], array_keys($result));
        self::assertTrue($result['outer']['repeated']);
        self::assertTrue($result['inner']['repeated']);
    }

    public function testRejectsCrossIterationAndEscapingReceivers(): void
    {
        foreach ([
            'while ($run) { echo $x->id; $x = new NativeX(); }',
            'while ($run) { $x = new NativeX($x->read()); }',
            'do { $x = new NativeX(); } while ($x->again());',
            'for (; $run; $x->step()) { $x = new NativeX(); }',
            'while ($run) { if ($ok) { $x = new NativeX(); } echo $x->id; }',
            'while ($run) { try { $x = new NativeX(); } catch (Error $e) { echo $x->id; } }',
            'while ($run) { try { $x = new NativeX(); } finally { echo $x->id; } }',
            'while ($run) { $x = new NativeX(); break; } echo $x->id;',
            'while ($run) { $x = new NativeX(); $y = $x; echo $x->id; }',
            'while ($run) { $x = new NativeX(); $cb = fn() => $x->read(); }',
            'while ($run) { $x = new NativeX(); $cb = $x->read(...); }',
            'while ($run) { $x = new NativeX(); $x->publish(); }',
            'while ($run) { $x = new NativeX(); $x = null; echo $x->id; }',
            'while ($run) { $x = new NativeX(); unset($x); echo $x->id; }',
            'while ($run) { $x = new NativeX(); $storage[] = $x; }',
            'while ($run) { $x = new NativeX(); goto end; end: echo $x->id; }',
        ] as $body) {
            self::assertSame([], $this->analyze($body, ['publish']), $body);
        }
    }

    public function testRejectsPropertyAddressEscape(): void
    {
        self::assertSame([], $this->analyze('$value = new NativeValue(); consume($value->field);'));
        self::assertSame([], $this->analyze('$value = new NativeValue(); $ref =& $value->field;'));
    }
}
