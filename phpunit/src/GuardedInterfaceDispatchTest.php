<?php

final class GuardedInterfaceDispatchTest extends BaseTest
{
    public function testExactClassGuardKeepsTheCachedFallback(): void
    {
        $code = $this->generatedCode();
        foreach (['guardedinterfacecall', 'guardednullablecall', 'guardedpropertycall'] as $function) {
            $body = $this->body($code, $function);
            self::assertStringContainsString('php::matchMethodReceiver(', $body);
            self::assertStringContainsString('php_guardedcounterimpl__countup(', $body);
            self::assertStringContainsString('typephp_call_method_cached(', $body);
            self::assertStringNotContainsString('instanceOf(', $body);
        }
    }

    public function testMultipleTargetsShareOneFallbackAndCheckArguments(): void
    {
        $code = $this->generatedCode();
        $multi = $this->body($code, 'guardedmulticall');
        self::assertSame(2, substr_count($multi, 'php::matchMethodReceiver('));
        self::assertStringNotContainsString('->handlers', $multi);
        self::assertStringContainsString('php_guardedfirstcounter__countup(', $multi);
        self::assertStringContainsString('php_guardedsecondcounter__countup(', $multi);
        self::assertSame(1, substr_count($multi, 'typephp_call_method_cached('));

        $explicit = $this->body($code, 'guardedexplicitcall');
        self::assertStringContainsString('php::callArgument<0>(', $explicit);
        self::assertStringNotContainsString('.values_', $explicit);
        self::assertStringContainsString('.isInt()', $explicit);
        self::assertStringContainsString('php_guardedoptionalimpl__countup(', $explicit);
        self::assertSame(1, substr_count($explicit, 'php::VarList{step}'));
        self::assertStringContainsString('typephp_call_method_cached(', $explicit);

        foreach (['guardednamedcall', 'guardeddefaultcall'] as $function) {
            $body = $this->body($code, $function);
            self::assertStringContainsString('typephp_call_method_cached(', $body);
            self::assertStringNotContainsString('php::matchMethodReceiver(', $body);
        }
    }

    public function testLoopCallSitesUseBoundedDistinctStackSlots(): void
    {
        $body = $this->body($this->generatedCode(), 'guardedloopcalls');
        self::assertSame(4, preg_match_all('/php::(?:Method|Function)CallCacheSlot (\w+)\{\};/', $body, $slots));
        self::assertCount(4, array_unique($slots[1]));
        foreach ($slots[1] as $name) {
            self::assertSame(2, substr_count($body, $name));
        }
        self::assertSame(1, substr_count($body, 'get_method_call_cache('));
    }

    private function generatedCode(): string
    {
        global $translator;
        $this->compile('guarded-interface-dispatch.php');
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-interface-dispatch.php';
        return file_get_contents($translator->getCppFile($file));
    }

    private function body(string $code, string $function): string
    {
        self::assertSame(1, preg_match('/php::Int php_' . $function . '\(.*?\) \{(.*?)\n\}/s', $code, $matches));
        return $matches[1];
    }
}
