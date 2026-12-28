<?php

use TypePhp\CompilerTest;

final class RowArrayPairTest extends BaseTest
{
    public function testRowArrayPairsUseStableInputsAndGuardSilentReads(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-array-pairs.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowpairchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherrowpairs\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertStringContainsString('if (!present) continue;', $safe[1]);
        self::assertStringContainsString('if (present) continue;', $safe[1]);
        self::assertStringContainsString('php::fn::detail::mergeArrayPair(', $safe[1]);
        self::assertStringContainsString('zend_hash_merge(out.array()', $safe[1]);
        self::assertStringContainsString('zend_hash_index_exists(b, pos)', $safe[1]);
        self::assertStringContainsString('!HT_IS_PACKED(a) && !HT_IS_PACKED(b)', $safe[1]);
        self::assertStringContainsString('typephp_fetch_dim(', $safe[1]);
        self::assertStringContainsString('typephp_isset_dim(', $safe[1]);
        self::assertStringContainsString('BP_VAR_IS', $safe[1]);
        self::assertStringContainsString('BP_VAR_R', $safe[1]);
        self::assertStringNotContainsString('if (!present) continue;', $ordinary[1]);
        self::assertSame(1, substr_count($ordinary[1], 'if (present) continue;'));
        // The nonempty default can use a regular field fetch. A dynamic
        // result key must be looked up on the completed difference.
        self::assertStringContainsString('{{php::ArrayDimFetch, php::Var(field)}}', $ordinary[1]);
        self::assertStringNotContainsString('-> bool {', $ordinary[1]);
    }
}
