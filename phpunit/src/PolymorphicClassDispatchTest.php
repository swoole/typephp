<?php

use TypePhp\CompilerTest;

final class PolymorphicClassDispatchTest extends BaseTest
{
    public function testPolymorphicClassIntrospectionAndStaticDispatch(): void
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/polymorphic-dispatch.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        self::assertIsString($code);

        // Exact new object definition get_class() folds to compile-time literal string
        self::assertMatchesRegularExpression(
            '/php_getexactclass\(\) \{.*?tmp_var_\d+ = \(get_str\(\d+\)\);/s',
            $code,
        );

        // Polymorphic get_class() must still invoke the Zend handler for argument
        // validation (TypeError on null) and capture its declared string result.
        $persistentFunctions = (new \ReflectionProperty($compiler, 'persistentFuncMap'))->getValue($compiler);
        $literalStrings = (new \ReflectionProperty($compiler, 'literalStrings'))->getValue($compiler);
        self::assertArrayHasKey('get_class', $persistentFunctions);
        self::assertArrayHasKey('get_class', $literalStrings);
        self::assertMatchesRegularExpression(
            sprintf(
                '/php_getpolymorphicclass\(\) \{.*?tmp_var_\d+ = \(php::callString\(get_persistent_func'
                    . '\(PersistentFuncId\{%d\}, get_str\(%d\)\), php::BuiltinArgs\{\{\}, php::VarList\{animal\}\}\)\);/s',
                $persistentFunctions['get_class'],
                $literalStrings['get_class'],
            ),
            $code,
        );

        // Call the override directly only while the receiver still has the expected class.
        self::assertSame(1, preg_match('/php_callexactstatic\(\) \{(.*?)\n\}/s', $code, $exact));
        self::assertStringContainsString('dog.isObject() && dog.ce() == ', $exact[1]);
        self::assertStringContainsString('? php::Var(php_doganimal__identify(', $exact[1]);
        self::assertStringContainsString(': php::callStaticMethod(dog, ', $exact[1]);

        // Polymorphic static call from global function dispatches dynamically via callStaticMethod
        self::assertSame(1, preg_match('/php_callpolymorphicstatic\(\) \{(.*?)\n\}/s', $code, $polymorphic));
        self::assertStringContainsString('php::callStaticMethod(', $polymorphic[1]);
        self::assertStringNotContainsString('php_doganimal__identify(', $polymorphic[1]);

        // Polymorphic static call from within a class method preserves lexical callable scope
        self::assertMatchesRegularExpression(
            "/php_basescopedcaller__exercise\(.*?php::CallableScope (tmp_var_\d+) = php::getCallableScope\(.*?php::callScoped\(php::concat\(.*?, \\1\)/s",
            $code,
        );
    }
}
