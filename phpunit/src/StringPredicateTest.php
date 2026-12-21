<?php

use TypePhp\CompilerTest;

final class StringPredicateTest extends BaseTest
{
    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::Array php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testComparisonsConsumeOnlySafeStringOperations(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/string-predicates.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        $literal = $this->body($code, 'literaltests');
        $method = $this->body($code, 'methodtests');
        $original = $this->body($code, 'originaltests');
        $shadow = $this->body($code, 'predicateshadow__tests');
        foreach (['typephp_substr_equals', 'typephp_trim_equals', 'typephp_case_equals', 'InsensitivePositionZero'] as $op) {
            self::assertStringContainsString($op, $literal);
            self::assertStringContainsString($op, $method);
            self::assertStringNotContainsString($op, $original);
            self::assertStringNotContainsString($op, $shadow);
        }
        self::assertSame(2, substr_count($literal, 'typephp_substr_equals('));
        self::assertSame(2, substr_count($literal, 'typephp_case_equals('));
        self::assertStringContainsString('InsensitivePositionFalse', $literal);
        self::assertStringNotContainsString('InsensitivePositionFalse', $original);
    }
}
