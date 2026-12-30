<?php

final class IndexedGuardReuseTest extends BaseTest
{
    public function testShareMemberCachesButOnlyFoldInvariantReads(): void
    {
        global $translator;
        $this->compile('indexed-guard-reuse.php');
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/indexed-guard-reuse.php';
        $code = file_get_contents($translator->getCppFile($file));

        // One declaration cache for child and one for data across all four statements.
        self::assertSame(2, substr_count($code, 'php::IntegerPropertyCache '));
        self::assertStringContainsString('.tryStoreIndex(', $code);
        self::assertStringContainsString('.objectLink(', $code);
        self::assertSame(1, substr_count($code, 'typephp_try_repeat_integer('));
    }
}
