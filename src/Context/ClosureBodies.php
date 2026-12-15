<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Context;

/**
 * One local C++ type per closure tree. Its static methods are siblings even
 * when the PHP declarations are nested. Signatures and captures stay at the
 * original creation sites, so the type itself needs no runtime state.
 */
final class ClosureBodies
{
    private string $name;
    /** @var list<string> */
    private array $methods = [];

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public function add(string $returnType, bool $contextRequired, string $body): string
    {
        $method = 'invoke_' . count($this->methods);
        $parameters = '[[maybe_unused]] zend_execute_data *execute_data';
        if ($contextRequired) {
            $parameters .= ', [[maybe_unused]] php::Object &this_, [[maybe_unused]] php::CompiledClosureCaptures &vars_';
        }
        // Keep PHP locals in their own scope, even for names like $execute_data.
        $this->methods[] = 'static ' . $returnType . ' ' . $method . '(' . $parameters . ') {' . PHP_EOL
            . '{' . PHP_EOL . $body . PHP_EOL . '}' . PHP_EOL . '}' . PHP_EOL;
        return $this->name . '::' . $method;
    }

    public function render(): string
    {
        return 'struct ' . $this->name . ' {' . PHP_EOL . implode('', $this->methods) . '};' . PHP_EOL;
    }
}
