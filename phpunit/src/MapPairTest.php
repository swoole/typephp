<?php

use TypePhp\CompilerTest;

final class MapPairTest extends BaseTest
{
    public function testPairProjectionBindsBothParametersAndKeepsAnOrdinaryCallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-pairs.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_pairprojections\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarypairs\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(5, substr_count($safe[1], 'project(item, peer, &result)'));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(5, substr_count($safe[1], 'source.array()->nNumOfElements == other.array()->nNumOfElements'));
        self::assertStringContainsString('ZEND_HASH_ELEMENT(right, pos)', $safe[1]);
        self::assertStringContainsString('zend_hash_next_index_insert_new(mapped.array()', $safe[1]);
        self::assertStringContainsString('probeDim(peer, ', $safe[1]);
        self::assertStringContainsString('_capture = peer', $safe[1]);
        self::assertStringNotContainsString('_capture = b', $safe[1]);
        self::assertStringContainsString('return (a < b ? a : b);', $safe[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
