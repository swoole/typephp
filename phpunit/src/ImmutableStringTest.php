<?php

use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class ImmutableStringTest extends BaseTest
{
    public static function mutations(): iterable
    {
        yield 'inferred' => ['$a = "abc"; $a[0] = "X";'];
        yield 'parameter' => ['$s[1] = "x";'];
        yield 'compound' => ['$s[0] .= "!";'];
        yield 'increment' => ['$s[0]++;'];
        yield 'coalesce' => ['$s[2] ??= "a";'];
        yield 'unset' => ['unset($s[0]);'];
        yield 'reference argument' => ['takeReference($s[0]);'];
        yield 'toRef' => ['$r = $s[0]->toRef();'];
        yield 'reference' => ['$ref =& $s[0];'];
        yield 'nested' => ['$s[0][1] = "x";'];
        yield 'foreach' => ['foreach (["a"] as $s[0]) {}'];
        yield 'list' => ['[$s[0]] = ["a"];'];
        yield 'property' => ['$o = new StringOwner(); $o->s[0] = "x";'];
        yield 'static property' => ['StringOwner::$t[0] = "x";'];
        yield 'buffer snapshot' => ['$b = std::readBuffer("abc"); $a = $b->toString(); $a[0] = "x";'];
    }

    #[DataProvider('mutations')]
    public function testRejectsWrites(string $body): void
    {
        global $translator;
        $file = tempnam(sys_get_temp_dir(), 'immutable-');
        try {
            file_put_contents($file, '<?php final class StringOwner { public string $s; public static string $t; }'
                . 'function takeReference(mixed &$ref): void {}'
                . 'function change(string $s): void {' . $body . '}');
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator->addFiles([$file]);
            $translator->prepareFile($file);
            $this->expectException(TestError::class);
            $this->expectExceptionMessage('strings are immutable');
            $translator->convertFile($file);
        } finally {
            unlink($file);
        }
    }
}
