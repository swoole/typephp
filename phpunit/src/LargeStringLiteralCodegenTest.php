<?php

use TypePhp\CompilerBase;
use TypePhp\CompilerTest;
use TypePhp\Generator\StringLiteralGenerator;

/**
 * Locks the codegen carrier for PHP strings above the per-token C/C++ string
 * literal limit.
 *
 * MSVC 19.50 (VS 18) rejects a 16,384-byte literal token with C2026 ("string
 * too big, trailing characters truncated") and accepts 16,383. The limit counts
 * decoded bytes, so escape expansion in the source token is irrelevant. Strings
 * above the bound must be emitted as brace-initialized byte arrays, and strings
 * at or below it must stay ordinary literals. These are generation-only
 * assertions; no native compiler is required.
 */
final class LargeStringLiteralCodegenTest extends BaseTest
{
    private const MAX_LITERAL_BYTES = 16383;

    private string $workDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/typephp-large-literal-' . uniqid('', true);
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->workDir !== '' && is_dir($this->workDir)) {
            $this->removeDirectory($this->workDir);
        }
        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        $entries = array_diff(scandir($dir), ['.', '..']);
        foreach ($entries as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * @return array{string, string, string} Extension, arginfo header and compiled source.
     */
    private function generate(string $name, string $php): array
    {
        global $translator;

        $dir = $this->workDir . '/' . $name;
        mkdir($dir, 0777, true);
        $source = $dir . '/' . $name . '.php';
        file_put_contents($source, $php);

        $compiler = CompilerTest::create($dir);
        $translator = $compiler;
        $compiler->setBuildMode(CompilerBase::BUILD_MODE_EXT);
        $compiler->setTargetName($name);
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $generated = $compiler->convertFile($source);
        self::assertIsString($generated);

        $extension = $compiler->genExtension();
        $arginfoPath = $compiler->getArgInfoHeaderFile($source, false);
        self::assertFileExists($arginfoPath);

        return [file_get_contents($extension), file_get_contents($arginfoPath), file_get_contents($generated)];
    }

    private function constClass(string $class, array $consts, bool $withMethod = true): string
    {
        $php = "<?php\n\nnamespace FixLarge;\n\nfinal class $class\n{\n";
        foreach ($consts as $constName => $value) {
            $php .= "    private const $constName = <<<'TXT'\n" . $value . "\nTXT;\n";
        }
        if ($withMethod) {
            $php .= "\n    public static function size(): int\n    {\n        return 1;\n    }\n";
        }
        return $php . "}\n";
    }

    public function testOverLimitConstantUsesByteArrayCarrier(): void
    {
        $over = str_repeat('A', self::MAX_LITERAL_BYTES + 1);
        [$extension, $arginfo] = $this->generate('over', $this->constClass('Over', ['OVER' => $over]));

        // Value side: the literal-string table entry references an emitted array.
        self::assertStringContainsString('static const char _literal_strings_bytes_', $extension);
        self::assertMatchesRegularExpression(
            '/php::Str\{ZEND_STRL\(_literal_strings_bytes_\d+\), true\}, \/\/ \[\d+\]/',
            $extension,
        );
        self::assertStringNotContainsString($over, $extension);

        // Arginfo side (class constant default): array + sizeof()-based init.
        self::assertStringContainsString('static const char const_OVER_value_str_bytes[] = {', $arginfo);
        self::assertStringContainsString(
            'zend_string_init_interned(const_OVER_value_str_bytes, sizeof(const_OVER_value_str_bytes) - 1, 1)',
            $arginfo,
        );
        self::assertStringNotContainsString('zend_string_init_interned("' . $over . '"', $arginfo);
    }

    public function testExactLimitConstantStaysLiteral(): void
    {
        $exact = str_repeat('A', self::MAX_LITERAL_BYTES);
        [$extension, $arginfo] = $this->generate('exact', $this->constClass('Exact', ['EXACT' => $exact]));

        self::assertStringContainsString('php::Str{ZEND_STRL("' . $exact . '"), true}', $extension);
        self::assertStringContainsString('zend_string_init_interned("' . $exact . '",', $arginfo);
        self::assertStringNotContainsString('_literal_strings_bytes_', $extension);
        self::assertStringNotContainsString('const_EXACT_value_str_bytes', $arginfo);
    }

    public function testEscapeExpansionDoesNotForceByteArrayCarrier(): void
    {
        // 65,532 source characters decode to 16,383 bytes: the decoded length is
        // what counts, so the value must stay a literal.
        $ctrl = str_repeat("\x01", self::MAX_LITERAL_BYTES);
        [$extension, $arginfo] = $this->generate('escaped', $this->constClass('Escaped', ['CTRL' => $ctrl]));

        // escapeString() renders 0x01 as \001: one copy in the table, two in
        // the arginfo initializer (value plus sizeof()).
        self::assertSame(self::MAX_LITERAL_BYTES, substr_count($extension, '\\001'));
        self::assertSame(2 * self::MAX_LITERAL_BYTES, substr_count($arginfo, '\\001'));
        self::assertStringNotContainsString('_literal_strings_bytes_', $extension);
        self::assertStringNotContainsString('const_CTRL_value_str_bytes', $arginfo);
    }

    public function testBinaryPayloadUsesTheSameBytesInEveryContext(): void
    {
        $prefix = str_repeat('A', self::MAX_LITERAL_BYTES);
        $source = '<?php final class Binary { public const DATA = "' . $prefix . '\0\x80\xff";'
            . ' public static function bytes(): string { return self::DATA; } }';
        [$extension, $arginfo] = $this->generate('binary', $source);
        $inline = StringLiteralGenerator::inlineString($prefix . "\0\x80\xff");
        foreach ([$extension, $arginfo, $inline] as $code) {
            self::assertMatchesRegularExpression(
                '/0,\s+static_cast<char>\(128\),\s+static_cast<char>\(255\),\s+0\};/',
                $code,
            );
        }
        self::assertStringContainsString('ZEND_STRL(bytes)', $inline);
    }

    public function testStrictMembershipDoesNotInlineOversizedTokens(): void
    {
        $long = str_repeat('x', self::MAX_LITERAL_BYTES + 1);
        [$extension, , $body] = $this->generate('membership', "<?php\n"
            . "function contains(string \$s): bool { return in_array(\$s, ['a', '$long'], true); }\n");

        self::assertStringNotContainsString($long, $body);
        self::assertStringContainsString('static const char _literal_strings_bytes_', $extension);
    }

    public function testParameterLimitIncludesThePhpExpressionQuotes(): void
    {
        $exact = str_repeat('a', self::MAX_LITERAL_BYTES - 2);
        $over = $exact . 'b';
        [, $arginfo] = $this->generate('defaults', "<?php\n"
            . "function sample(string \$a = '$exact', string \$b = '$over'): void {}\n");

        self::assertStringContainsString("\"'$exact'\"", $arginfo);
        self::assertStringNotContainsString($over, $arginfo);
        self::assertStringContainsString('static const char typephp_default_arginfo_sample_1[]', $arginfo);
        self::assertStringContainsString('IS_STRING, 0, typephp_default_arginfo_sample_1)', $arginfo);
    }

    public function testExposedCommentsUseDeclarationsOutsideInitializers(): void
    {
        $text = str_repeat('C', self::MAX_LITERAL_BYTES + 1);
        $comment = "/** @genstubs-expose-comment-block\n * $text\n */\n";
        [, $arginfo] = $this->generate('comments', "<?php\n$comment"
            . "final class Documented {\n$comment public function read(): void {}\n}\n");

        self::assertStringNotContainsString($text, $arginfo);
        self::assertStringContainsString(
            'class_entry->doc_comment = zend_string_init_interned(class_comment_bytes, sizeof(class_comment_bytes) - 1, 1);',
            $arginfo,
        );
        self::assertMatchesRegularExpression(
            '/static const char (\w+)\[\] = \{[^}]+\};\s+static const zend_function_entry [^{]+\{\s+ZEND_RAW_FENTRY\([^\n]+, \1\)/',
            $arginfo,
        );
    }

    public function testAttributeArgumentNameHasSeparateStorage(): void
    {
        $name = str_repeat('n', self::MAX_LITERAL_BYTES + 1);
        [, $arginfo] = $this->generate('named', "<?php\n"
            . "#[Attribute] final class Label { public function __construct(mixed ...\$args) {} }\n"
            . "#[Label($name: 42)] final class Item {}\n");

        self::assertStringNotContainsString($name, $arginfo);
        self::assertStringNotContainsString('name = static', $arginfo);
        self::assertStringContainsString('static const char attribute_Label_class_Item_0_arg0_name_bytes[]', $arginfo);
        self::assertStringContainsString('->args[0].name = attribute_Label_class_Item_0_arg0_name;', $arginfo);
    }
}
