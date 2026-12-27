<?php

use TypePhp\CompilerTest;

final class RowTypeTest extends BaseTest
{
    public function testOnlyPureCountsAndStablePathsUseTypeProbes(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-types.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_countpredicates\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_ordinarycounts\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(2, substr_count($fast[1], 'intAddOverflow(sum, hits, &result)'));
        foreach (['tryAssignPlainValue(out, last)', 'Z_TYPE_P(subject) >= IS_REFERENCE',
            'php::detail::probeDim(', 'php::fn::is_numeric_value(slot)'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $ordinary[1]);
        }
        self::assertStringContainsString('nextPackedValue(', $fast[1]);
        self::assertSame(1, preg_match('/php_countfieldpairs\([^\n]*\) \{(.*?)\n\}/s', $code, $pairs));
        self::assertSame(1, preg_match('/php_distinctfields\([^\n]*\) \{(.*?)\n\}/s', $code, $different));
        self::assertSame(3, substr_count($pairs[1], 'intAddOverflow(sum, hits, &result)'));
        self::assertSame(3, substr_count($pairs[1], 'const auto *row = subject; const auto *field = '));
        self::assertStringContainsString('zend_array_count(Z_ARRVAL_P(field))', $pairs[1]);
        self::assertStringNotContainsString('intAddOverflow(sum, hits, &result)', $different[1]);
    }
}
