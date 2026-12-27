<?php

namespace TypePhp\Tests\NativeClass;

use PhpParser\Modifiers;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Exception\CompileTimeAttributeError;
use TypePhp\NativeClass\NativeStubDeclaration;
use TypePhp\Transform\NativeClassAttributeLowering;

final class NativeStubDeclarationTest extends TestCase
{
    /** @return list<Class_> */
    private function parse(string $source, bool $lower = true): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        if ($lower) {
            $traverser->addVisitor(new NativeClassAttributeLowering());
        }
        return (new NodeFinder())->findInstanceOf($traverser->traverse($nodes), Class_::class);
    }

    private function analyze(Class_ $class): NativeStubDeclaration
    {
        $result = NativeStubDeclaration::analyze($class, true);
        self::assertNotNull($result);
        return $result;
    }

    public function testDiscoveryAndPreprocessingAgreeOnResolvedNames(): void
    {
        [$native, $ordinary, $unrelated] = $this->parse(<<<'PHP'
            <?php
            namespace App;
            use CxxExtends as Base;
            #[Base(Lib\Reader::class)] class Reader {}
            #[\Native, CxxExtends(Lib\Reader::class)] class LocalAttribute {}
            class Regular {}
            PHP, false);
        $discovered = $this->analyze($native);
        self::assertSame('App::Lib::Reader', $discovered->cppBase);
        NativeClassAttributeLowering::lower($native);
        self::assertEquals($discovered, $this->analyze($native));
        self::assertFalse($this->analyze($ordinary)->isCxxNative());
        self::assertNull(NativeStubDeclaration::analyze($native, false));
        self::assertNull(NativeStubDeclaration::analyze($unrelated, true));
    }

    public function testClassifiesEachStubIndependently(): void
    {
        [$ordinary, $base, $field, $both] = $this->parse(<<<'PHP'
            <?php
            namespace App;
            use my_lib\BufferBase as Base;
            #[\CxxInclude(["lib.h"])] class Counter extends ParentCounter {}
            #[\Native, \CxxExtends(Base::class)] class Reader {}
            #[\Native] class Buffer { #[\CxxType(\std\string::class)] private $data; }
            #[\Native, \CxxExtends("lib::Reader<std::pair<int, int>, 4>")]
            final class Wrapped { #[\CxxType("int")] private $data; }
            PHP);

        self::assertTrue(NativeClassAttributeLowering::isNative($ordinary));
        $normal = $this->analyze($ordinary);
        self::assertFalse($normal->isCxxNative());
        self::assertSame($ordinary->flags, $normal->flags);
        $baseOnly = $this->analyze($base);
        $fieldOnly = $this->analyze($field);
        $combined = $this->analyze($both);
        self::assertSame('my_lib::BufferBase', $baseOnly->cppBase);
        self::assertNull($base->extends);
        self::assertFalse($base->isFinal());
        self::assertFalse($baseOnly->hasOpaqueFields);
        self::assertNull($fieldOnly->cppBase);
        self::assertSame('lib::Reader<std::pair<int, int>, 4>', $combined->cppBase);
        foreach ([$baseOnly, $fieldOnly, $combined] as $declaration) {
            self::assertTrue($declaration->isCxxNative());
            self::assertSame(Modifiers::FINAL, $declaration->flags);
        }
    }

    public function testReferenceStubUsesBothFeatures(): void
    {
        [$class] = $this->parse(file_get_contents(TYPEPHP_ROOT_PATH . '/examples/native/cpp-class.stub.php'));
        self::assertTrue(NativeClassAttributeLowering::isNative($class));
        self::assertFalse($class->isFinal());
        $declaration = $this->analyze($class);
        self::assertSame('my_lib::BufferBase', $declaration->cppBase);
        self::assertTrue($declaration->hasOpaqueFields);
        self::assertSame(Modifiers::FINAL, $declaration->flags);
    }

    #[DataProvider('invalidDeclarations')]
    public function testRejectsInvalidDeclarations(string $declaration, string $attribute): void
    {
        [$class] = $this->parse('<?php #[Native] ' . $declaration);
        try {
            $this->analyze($class);
            self::fail('Expected a declaration diagnostic');
        } catch (CompileTimeAttributeError $error) {
            self::assertSame($attribute, $error->attribute);
        }
    }

    public static function invalidDeclarations(): iterable
    {
        foreach (['', '""', '[]', 'A::class, B::class', 'self::class', '"A, B"', '"A<int>, B<int>"',
            '"A<B<int>"', '"private A"', '"virtual Base"', 'type: A::class'] as $argument) {
            yield $argument => ["#[CxxExtends($argument)] class Box {}", 'CxxExtends'];
        }
        yield 'duplicate' => ['#[CxxExtends(A::class), CxxExtends(B::class)] class Box {}', 'CxxExtends'];
        foreach (['abstract class Box {}', 'class Box extends ParentBox {}', 'class Box implements I {}',
            'class Box { use T; }', 'class Box { function __clone() {} }'] as $body) {
            yield $body => ['#[CxxExtends(Base::class)] ' . $body, 'Native'];
        }
        yield 'typed field' => ['class Box { #[CxxType("int")] public int $field; }', 'CxxType'];
        yield 'static field' => ['class Box { #[CxxType("int")] public static $field; }', 'CxxType'];
    }
}
