<?php
/**
 * This file is part of TypePHP.
 *
 * Generates C++ helpers for defaults that require runtime initialization.
 */

namespace TypePhp\Generator;

use TypePhp\Type;

use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\ArrayInitPlan;
use TypePhp\Entity\FunctionDef;

trait DefaultArgumentGenerator
{
    protected function getDefaultArgumentType(ArgInfo $argInfo): string
    {
        if ($this->isNativeEnum($class = $argInfo->declaredClass ?: $argInfo->class)) {
            return $this->nativeEnumType($class);
        }
        $type = $argInfo->type;
        if ($type === Type::STREAM || $type === Type::BOX) {
            return Type::VAR;
        }
        return $type;
    }

    protected function getDefaultArgumentHelperType(ArgInfo $argInfo): string
    {
        return $argInfo->variadic ? Type::ARRAY : $this->getDefaultArgumentType($argInfo);
    }

    protected function getDefaultArgumentHelperName(string $nativeName, int $argumentIndex): string
    {
        return self::PREFIX . $nativeName . '_arg_' . $argumentIndex . '_default_value';
    }

    protected function genDefaultArgumentExpr(string $nativeName, int $argumentIndex): string
    {
        return $this->getDefaultArgumentHelperName($nativeName, $argumentIndex) . '()';
    }

    protected function wrapArrayInitPlan(ArrayInitPlan $plan, string $body): string
    {
        return "do {\n" . $plan->init . $body . $plan->clean . "} while (0);\n";
    }

    /** @param array<string, FunctionDef> $functions */
    protected function genDefaultArgumentHelperDeclarations(array $functions): string
    {
        $code = '';
        foreach ($functions as $nativeName => $func) {
            foreach ($func->argInfoList as $argumentIndex => $argInfo) {
                if (!$this->shouldGenerateDefaultArgumentHelper($argInfo)) {
                    continue;
                }

                $type = $this->getDefaultArgumentHelperType($argInfo);
                $helper = $this->getDefaultArgumentHelperName($nativeName, $argumentIndex);
                $code .= $this->getFunctionDeclarationPrefix($func) . $type . ' ' . $helper . '();' . PHP_EOL;
            }
        }

        return $code ? $code . PHP_EOL : '';
    }

    protected function genDefaultArgumentHelperDefinitions(): string
    {
        $code = '';
        foreach ($this->symbols->functions() as $nativeName => $func) {
            if ($this->isImportedFunction($func)) {
                continue;
            }
            // A literal default needs no source header, so the definition
            // cannot rely on the declaration to supply library visibility.
            $prefix = $this->isBuildModeLib() && $func->exported ? 'TYPEPHP_SYMBOL_EXPORT ' : '';
            foreach ($func->argInfoList as $argumentIndex => $argInfo) {
                if (!$this->shouldGenerateDefaultArgumentHelper($argInfo)) {
                    continue;
                }

                $type = $this->getDefaultArgumentHelperType($argInfo);
                $helper = $this->getDefaultArgumentHelperName($nativeName, $argumentIndex);
                $code .= $prefix . $type . ' ' . $helper . "() {\n";

                $plan = $argInfo->arrayInitPlan;
                if ($plan && $plan->requiresRuntimeInit()) {
                    $code .= $plan->init;
                    if ($plan->clean) {
                        $code .= $type . ' retval = ' . $plan->expr . ';' . PHP_EOL;
                        $code .= $plan->clean;
                        $code .= 'return retval;' . PHP_EOL;
                    } else {
                        $code .= 'return ' . $plan->expr . ';' . PHP_EOL;
                    }
                } else {
                    $default = $this->convertDefaultArgumentValue($type, $argInfo);
                    $code .= 'return ' . $default . ';' . PHP_EOL;
                }

                $code .= '}' . PHP_EOL . PHP_EOL;
            }
        }

        return $code;
    }

    private function convertDefaultArgumentValue(string $type, ArgInfo $argInfo): string
    {
        $value = $argInfo->default;
        if ($this->isNativeEnum($class = $argInfo->declaredClass ?: $argInfo->class)) {
            return $argInfo->defaultExpr && $this->isNullExpr($argInfo->defaultExpr)
                ? $this->nativeNull($class) : $value;
        }
        if ($type === Type::OBJECT && $argInfo->nullable
            && $argInfo->defaultExpr !== null && $this->isNullExpr($argInfo->defaultExpr)) {
            return 'php::Object{}';
        }
        if ($argInfo->defaultType === $type) {
            return $value;
        }
        // The conversion is selected exclusively from AST lowering metadata.
        $fromType = $argInfo->defaultType ?? '';
        return match ($type) {
            Type::INT => $this->convertIntExpr($value, $fromType),
            Type::FLOAT => $this->convertFloatExpr($value, $fromType),
            Type::BOOL => $this->convertBoolExpr($value, $fromType),
            Type::STR => 'php::toString(' . $value . ')',
            Type::ARRAY => 'php::toArray(' . $value . ')',
            Type::OBJECT => $argInfo->nullable
                ? $this->convertNullableObjectExpr($value)
                : 'php::toObject(' . $value . ')',
            default => $value,
        };
    }

    private function shouldGenerateDefaultArgumentHelper(ArgInfo $argInfo): bool
    {
        if ($argInfo->variadic) {
            return true;
        }

        return $argInfo->hasDefaultValue();
    }
}
