<?php

use TypePhp\CompilerTest;

final class QueryCallbackTest extends BaseTest
{
    public function testRowQueriesKeepShortCircuitingAndFallback(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Requires the PHP 8.4 array query functions');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/query-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_querymatches\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamicqueries\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(5, substr_count($safe[1], 'accepted = accept(item, &offset)'));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::detail::trimSpan(', $safe[1]);
        self::assertStringContainsString('if (accepted) return php::copyValue(*item)', $safe[1]);
        self::assertStringContainsString('if (accepted) return key ?', $safe[1]);
        self::assertStringContainsString('if (accepted) return true', $safe[1]);
        self::assertStringContainsString('if (!accepted) return false', $safe[1]);
        self::assertStringContainsString('if (!key) return fallback()', $safe[1]);
        self::assertStringContainsString('if (key) return fallback()', $safe[1]);
        self::assertStringNotContainsString('accepted = accept(item, &offset)', $other[1]);
    }
}
