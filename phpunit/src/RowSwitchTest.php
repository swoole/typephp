<?php

use TypePhp\CompilerTest;

final class RowSwitchTest extends BaseTest
{
    public function testIndexedDispatchRequiresLiteralLabelsAndStableSubjects(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-switches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_switchrows\([^\n]*\) \{(.*?)\n\}/s', $code, $rows));
        self::assertSame(1, preg_match('/php_switchvalues\([^\n]*\) \{(.*?)\n\}/s', $code, $values));
        self::assertSame(1, preg_match('/php_switchdynamic\([^\n]*\) \{(.*?)\n\}/s', $code, $dynamic));
        self::assertStringContainsString('php::detail::probeDim(', $rows[1]);
        self::assertStringContainsString('zend_string_equals_literal(Z_STR_P(subject), "admin")', $rows[1]);
        self::assertStringContainsString('case 3:', $rows[1]);
        self::assertStringContainsString('case 2:', $values[1]);
        foreach (['switch (', 'is_numeric_string(', 'typephp_detail::compareValues<false>'] as $fragment) {
            self::assertStringContainsString($fragment, $rows[1]);
            self::assertStringContainsString($fragment, $values[1]);
            self::assertStringNotContainsString($fragment, $dynamic[1]);
        }
        self::assertStringContainsString('php::equals(', $dynamic[1]);
    }
}
