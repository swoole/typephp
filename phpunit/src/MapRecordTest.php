<?php

use TypePhp\CompilerTest;

final class MapRecordTest extends BaseTest
{
    public function testRecordConstructionRequiresUniqueLiteralKeysAndPureValues(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-records.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_recordmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherrecords\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(4, substr_count($safe[1], 'record.returnValueTo(output)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(4, substr_count($safe[1], 'zend_hash_next_index_insert_new(record.array()'));
        self::assertSame(5, substr_count($safe[1], 'zend_hash_add_new(record.array()'));
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertMatchesRegularExpression('/zval tmp_var_\d+\{\}; ZVAL_NULL/', $safe[1]);
        self::assertStringContainsString('Undefined array key', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $other[1]);
    }
}
