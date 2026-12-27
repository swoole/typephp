<?php

use TypePhp\CompilerTest;

final class MapLabelTest extends BaseTest
{
    public function testOnlyReplayableConcatenationsUseTheMappedStringWriter(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-labels.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_labelmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarylabels\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(5, substr_count($safe[1], 'auto *joined = typephp_try_format('));
        self::assertSame(5, substr_count($safe[1], 'if (!joined) return false; ZVAL_STR(result, joined)'));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::detail::trimSpan(', $safe[1]);
        self::assertStringContainsString('zend_string_tolower(', $safe[1]);
        self::assertStringContainsString('record.returnValueTo(output)', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $ordinary[1]);
    }
}
