<?php

use TypePhp\CompilerTest;

final class MapChoiceTest extends BaseTest
{
    public function testMappedConditionsUseLazyBranchesAndKeepTheCallbackOnGuardFailure(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-choices.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_conditionalmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarychoices\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(6, substr_count($safe[1], 'project(item, &result)'));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(3, substr_count($safe[1], 'ZVAL_BOOL(result, match)'));
        self::assertSame(1, substr_count($safe[1], '_capture = limit'));
        self::assertStringContainsString('if (match) { const zval *field = php::detail::probeDim(', $safe[1]);
        self::assertStringContainsString('if (match) { bool match;', $safe[1]);
        self::assertStringContainsString('record.returnValueTo(output)', $safe[1]);
        self::assertStringNotContainsString('return -1;', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $ordinary[1]);
    }
}
