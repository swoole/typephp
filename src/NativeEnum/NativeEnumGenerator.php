<?php

namespace TypePhp\NativeEnum;

use TypePhp\Entity\ClassDef;
use TypePhp\Type;

/** Declarations are shared by all translation units. Literal indices belong to the defining file. */
trait NativeEnumGenerator
{
    protected function genNativeEnumDeclarations(): string
    {
        $code = '';
        foreach ($this->nativeEnumDeclarations as $class) {
            $enum = $this->getClassDef($class);
            if (!$enum?->nativeEnum) {
                continue;
            }
            $type = $this->nativeEnumType($enum);
            $count = count($enum->enumCases);
            $width = $count <= 255 ? 8 : ($count <= 65535 ? 16 : 32);
            $code .= "enum class $type : uint{$width}_t {" . PHP_EOL;
            foreach (array_keys($enum->enumCases) as $index => $case) {
                $code .= '    k' . bin2hex($case) . ' = ' . ($index + 1) . ',' . PHP_EOL;
            }
            $code .= '};' . PHP_EOL;
            $code .= "namespace php { inline bool toBool(::$type item) noexcept { return item != ::$type{}; } }" . PHP_EOL;
            $message = $this->genCharPtr("Expected a non-null Native enum $class", true);
            $code .= "inline $type {$type}_require($type item) {" . PHP_EOL
                . "    if (UNEXPECTED(item == $type{})) php::throwException(zend_ce_type_error, $message);" . PHP_EOL
                . "    return item;" . PHP_EOL . '}' . PHP_EOL;
            $code .= "php::Str {$type}_name($type);" . PHP_EOL;
            if ($enum->enumBackingType) {
                $value = $enum->enumBackingType === 'int' ? Type::INT : Type::STR;
                $input = $enum->enumBackingType === 'int' ? Type::INT : 'const php::Str &';
                $code .= "$value {$type}_value($type);" . PHP_EOL
                    . "$type {$type}_find($input, bool);" . PHP_EOL
                    . "$type {$type}_checked(const php::Var &, bool);" . PHP_EOL;
            }
        }
        return $code;
    }

    protected function genNativeEnumDefinition(ClassDef $enum): string
    {
        $class = $enum->getNamespacedName(false);
        $type = $this->nativeEnumType($enum);
        $integer = $enum->enumBackingType === 'int';
        $code = '';
        foreach ($enum->enumBackingType ? ['name', 'value'] : ['name'] as $field) {
            $result = $field === 'value' && $integer ? Type::INT : Type::STR;
            $code .= "$result {$type}_{$field}($type item) {" . PHP_EOL . '    switch (item) {' . PHP_EOL;
            foreach ($enum->enumCases as $case => $backing) {
                $literal = $field === 'name' ? $case : $backing;
                $cppLiteral = is_int($literal) ? $this->genIntegerLiteral($literal) : $this->getLiteralString($literal);
                $code .= '    case ' . $this->nativeEnumCase($class, $case) . ": return $cppLiteral;" . PHP_EOL;
            }
            $code .= '    default: php::throwError("Cannot read Native enum property on null"); return {};' . PHP_EOL
                . '    }' . PHP_EOL . '}' . PHP_EOL;
        }
        if (!$enum->enumBackingType) {
            return $code;
        }
        $input = $integer ? Type::INT : 'const php::Str &';
        $code .= "$type {$type}_find($input value, bool required) {" . PHP_EOL;
        if ($integer) {
            $code .= '    switch (value) {' . PHP_EOL;
        }
        foreach ($enum->enumCases as $case => $backing) {
            $condition = $integer ? 'case ' . $this->genIntegerLiteral($backing) . ':'
                : 'if (php::sameString(value, ' . $this->getLiteralString($backing) . '))';
            $code .= "    $condition return " . $this->nativeEnumCase($class, $case) . ';' . PHP_EOL;
        }
        if ($integer) {
            $code .= '    }' . PHP_EOL;
        }
        $message = $this->genCharPtr("Invalid backing value for enum $class", true);
        $code .= "    if (required) php::throwException(zend_ce_value_error, $message);" . PHP_EOL
            . '    return {};' . PHP_EOL . '}' . PHP_EOL;
        $check = $integer ? 'isInt' : 'isString';
        $convert = $integer ? 'toInt' : 'toString';
        $message = $this->genCharPtr("Expected $enum->enumBackingType for enum $class", true);
        return $code . "$type {$type}_checked(const php::Var &value, bool required) {" . PHP_EOL
            . "    if (!value.$check()) php::throwException(zend_ce_type_error, $message);" . PHP_EOL
            . "    return {$type}_find(value.$convert(), required);" . PHP_EOL . '}' . PHP_EOL;
    }
}
