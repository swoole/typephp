<?php

use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class MapCallbackTest extends BaseTest
{
    private function compileFixture(string $name): string
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/' . $name;
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        return file_get_contents($translator->convertFile($file));
    }

    public function testAProjectionMustStillCheckTheCallbackReturnType(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Cannot assign string to closure return value of type `int`');
        $this->compileFixture('map-callback-invalid-return.php');
    }

    public function testOnlyProvenSingleArrayProjectionsBypassTheCallback(): void
    {
        $code = $this->compileFixture('map-callbacks.php');
        self::assertSame(1, preg_match('/php_projectrows\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamicmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(4, substr_count($safe[1], 'project(item, &result)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('ZVAL_COPY(result, field)', $safe[1]);
        self::assertStringContainsString('ZVAL_STR(result, php_trim(', $safe[1]);
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertStringContainsString('ZVAL_LONG(result, Z_STRLEN_P(field))', $safe[1]);
        self::assertStringContainsString('zend_hash_index_add_new(mapped.array()', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $other[1]);
    }
}
