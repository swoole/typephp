<?php

use TypePhp\CompilerTest;

final class LocalValueLoweringTest extends BaseTest
{
    private function compileFixture(string $fixture): string
    {
        global $translator;
        $contents = file_get_contents(TYPEPHP_ROOT_PATH . '/tests/compiler/' . $fixture . '.phpt');
        $source = explode('--EXPECT--', explode('--FILE--', $contents, 2)[1], 2)[0];
        $directory = TYPEPHP_ROOT_PATH . '/tmp/local-values-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $file = $directory . '/fixture.php';
        file_put_contents($file, trim($source));
        try {
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator->addFiles([$file]);
            $translator->prepareFile($file);
            return file_get_contents($translator->convertFile($file));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testRecursiveSelfCallsRequireAnUnobservableBinding(): void
    {
        $code = $this->compileFixture('closure/recursive-local');
        self::assertSame(2, substr_count($code, 'TypePhpRecursiveClosure{'));
        self::assertStringContainsString('auto fold = TypePhpRecursiveClosure{', $code);
        self::assertStringContainsString('auto visit = TypePhpRecursiveClosure{', $code);
        self::assertStringContainsString('php::newCompiledClosure(', $code);
    }

    public function testIntegerComparisonRequiresAProvenOperand(): void
    {
        $code = $this->compileFixture('operator/local-integer-comparisons');
        self::assertStringContainsString('php::sameInteger(value, n)', $code);
        self::assertStringContainsString('(n == 12L)', $code);
        self::assertStringContainsString('php::equals(text, n)', $code);
    }

    public function testCoalescingProbesKeepOrdinaryFallback(): void
    {
        $code = $this->compileFixture('array/coalesce-integer-chain');
        self::assertStringContainsString('typephp_coalesce_dims(', $code);
        self::assertSame(3, substr_count($code, 'return typephp_probe_integer_dim('));
        self::assertStringContainsString('issetStringKey(', $code);
    }

    public function testCastsUseGuardedPropertyReads(): void
    {
        $code = $this->compileFixture('object_property/cast-integer-read');
        self::assertStringContainsString('typephp_object_array(record)', $code);
        self::assertStringContainsString('php::IntegerPropertyCache ', $code);
    }
}
