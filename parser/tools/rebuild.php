<?php declare(strict_types=1);

chdir(dirname(__DIR__));
require 'upstream/grammar/phpyLang.php';

function spliceGrammar(string $source, string $marker, string $replacement): string
{
    if (substr_count($source, $marker) !== 1) {
        throw new RuntimeException("Upstream grammar changed near $marker");
    }
    return str_replace($marker, $replacement, $source);
}

// Keep the PHP 8 grammar intact. Attach new productions only to these entry points.
$grammar = preg_replace_callback('/\n#if (\w+)\n(.*?)\n#endif/s', static fn ($m) => match ($m[1]) {
    'PHP8' => $m[2], 'PHP7' => '',
}, file_get_contents('upstream/grammar/php.y'));
$grammar = spliceGrammar($grammar, "%%\n\nstart:", "%token X_ASYNC X_AWAIT X_STD_GENERIC X_STD_CONVERSION\n%%\n\nstart:");
foreach ([
    'type_expr' => 'tp_generic',
    'type_expr_without_static' => 'tp_generic',
    'callable_variable' => 'tp_conversion',
    'function_call' => 'tp_generic argument_list { $$ = GenericCall[$1, $2]; }',
    'non_empty_statement' => 'tp_statement',
    'expr' => 'X_ASYNC callable_variable { $$ = Async_[$2]; }',
] as $rule => $production) {
    $start = "\n$rule:\n";
    $grammar = spliceGrammar($grammar, $start, $start . "      $production\n    | ");
}
if (!str_ends_with(trim($grammar), '%%')) {
    throw new RuntimeException('Missing grammar terminator');
}
$grammar = substr(trim($grammar), 0, -2) . file_get_contents('grammar/typephp.y') . "\n%%\n";
$template = spliceGrammar(file_get_contents('upstream/grammar/parser.template'), 'namespace PhpParser\Parser;', <<<'CODE'
namespace TypePhp\Syntax;

use TypePhp\Syntax\Node\{Async_, Await_, GenericCall, GenericConversion, GenericType};
CODE);
$yacc = getenv('PHPYACC') ?: 'tools/vendor/bin/phpyacc';
if (!is_file($yacc)) {
    throw new RuntimeException('Run composer install --working-dir=parser/tools first');
}
$dir = sys_get_temp_dir() . '/typephp-grammar-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    file_put_contents("$dir/parser.phpy", preprocessGrammar($grammar));
    file_put_contents("$dir/grammar.template", $template);
    $process = proc_open([PHP_BINARY, $yacc, '-m', "$dir/grammar.template", '-p', 'GeneratedParser',
        "$dir/parser.phpy"], [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0 || !is_file("$dir/parser.php")) {
        throw new RuntimeException('Parser generation failed');
    }
    $out = removeTrailingWhitespace(file_get_contents("$dir/parser.php"));
    token_get_all($out, TOKEN_PARSE);
    file_put_contents('src/GeneratedParser.php', $out);
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
