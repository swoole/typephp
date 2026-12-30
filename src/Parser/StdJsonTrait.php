<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Entity\PropertyDef;
use TypePhp\Type;

/** Generate one externally linked encoder per concrete type in the project namespace. */
trait StdJsonTrait
{
    /** Only the roots are cached. Revisit nested fields even for unchanged callers. */
    protected array $stdJsonRoots = [];
    /** @var array<string, array{signature:string,body:string}> */
    protected array $stdJsonFunctions = [];

    private function parseStdJsonEncode(Expr\MethodCall $call, array $info): string
    {
        $info = $this->stdResultContract($info);
        return $this->withStdMethodReceiver($call, $info, function (string $name) use ($call, $info): string {
            return $this->emitStdJsonCall($call, $info, $this->stdMethodReceiverRef($call, $name));
        });
    }

    private function hasImplicitNativeJsonEncode(string $class): bool
    {
        return $class !== '' && $this->hasClass($class) && $this->getClass($class)->nativeObject
            && $this->findNativeObjectMethod($class, 'jsonEncode') === null;
    }

    private function parseNativeJsonEncode(Expr\MethodCall $call, string $class, string $object): string
    {
        if (($error = $this->stdMethodArgumentError($call, 'jsonencode')) !== null) {
            $this->fatalError($call, $error);
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        $receiver = '&' . $this->getNativeObjectReceiver($object);
        // Check and root the original receiver before an argument can rebind it.
        if ($call->args && $object !== 'this_') {
            $tmp = $this->addObjectTmpVar($class);
            $this->materializeStatementTemporary($tmp, $receiver);
            $receiver = $tmp;
        }
        return $this->emitStdJsonCall($call, ['kind' => 'native_object', 'class' => $class], $receiver);
    }

    private function emitStdJsonCall(Expr\MethodCall $call, array $info, string $receiver): string
    {
        $function = $this->stdJsonRoot($info, $call);
        $this->stdJsonRoots[$this->file][$function] = $info;
        $arguments = [$receiver];
        foreach ($call->args as $arg) {
            $value = $this->parseOrderedOperand($arg->value, false, true);
            $arguments[] = "php::toInt($value)";
        }
        return "php::encodeStdJson<$function>(" . implode(', ', $arguments) . ')';
    }

    protected function stdJsonRoot(array $info, ?Node $site): string
    {
        return $info['kind'] === 'native_object'
            ? $this->stdJsonValue(Type::OBJECT, $info['class'], $site, '')
            : $this->stdJsonContainer($info, $site);
    }

    private function stdJsonSignature(string $name, string $type): string
    {
        return "void $name(php::StdJsonWriter &writer, const $type &value)";
    }

    private function stdJsonContainer(array $info, ?Node $site, string $path = ''): string
    {
        $id = $this->registerStdType($this->getStdTypeKey($info));
        $name = 'typephp_json_' . $info['kind'] . '_' . $id;
        if (isset($this->stdJsonFunctions[$name])) {
            return $name;
        }
        // Declare before descending. A Node may own a vector of Node.
        $signature = $this->stdJsonSignature($name, $info['decl']);
        $this->stdJsonFunctions[$name] = ['signature' => $signature, 'body' => ''];
        if ($info['kind'] === 'array' && count($info['dimensions']) > 1) {
            $child = $this->stdJsonContainer($this->getNestedStdArrayInfo($info, 1), $site, $path);
        } else {
            $child = $this->stdJsonValue($info['type'], $info['class'] ?? '', $site, $path);
        }
        $width = $this->stdJsonItemBytes($info);
        $emit = $child === '' ? '' : ", $child";
        $this->stdJsonFunctions[$name]['body'] = "    writer.container<$width$emit>(value);\n";
        return $name;
    }

    /** Minimum bytes for a typical compact item including a comma, without inspecting values. */
    private function stdJsonItemBytes(array $info): int
    {
        $width = match ($info['type']) {
            Type::BOOL => 5, // true,
            Type::STR, Type::OBJECT => 3, // "", or {},
            default => 2, // 0,
        };
        // A nested array of N elements adds brackets and one fewer comma.
        foreach (array_slice($info['sizes'] ?? [], 0, -1) as $size) {
            $width = (int) min(1048576, max(3, 2 + $size * $width));
        }
        return $width;
    }

    private function stdJsonUnsupported(?Node $site, string $detail): never
    {
        $message = 'jsonEncode() requires a statically known structure, ' . $detail;
        if ($site !== null) {
            $this->fatalError($site, $message);
        }
        $this->error($message);
    }

    private function stdJsonValue(string $type, string $class, ?Node $site, string $path): string
    {
        if (in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true)) {
            return '';
        }
        if ($type !== Type::OBJECT || $class === '' || !$this->hasClass($class)) {
            $this->stdJsonUnsupported($site, $path . 'unsupported value type ' . ($class ?: $type));
        }
        $def = $this->getClass($class);
        $name = 'typephp_json_object_' . $this->getNativeObjectCppName($def);
        if (isset($this->stdJsonFunctions[$name])) {
            return $name;
        }
        $native = $def->nativeObject;
        if ($def->enum || $def->nativeStub !== null || $def->inheritedFromInternalClass || $def->isAbstract()) {
            $this->stdJsonUnsupported($site, $path . "unsupported class $class");
        }
        foreach ($this->getClassImplementedInterfaces($def) as $interface) {
            if (strcasecmp(ltrim($interface, '\\'), 'JsonSerializable') === 0) {
                $this->stdJsonUnsupported($site, $path . "$class implements JsonSerializable");
            }
        }
        foreach ($this->symbols->classes() as $candidate) {
            if ($candidate->extends !== '' && $this->isSameClassName($candidate->extends, $class)) {
                $this->stdJsonUnsupported($site, $path . "$class has subclasses");
            }
        }
        $signature = $native
            ? "void $name(php::StdJsonWriter &writer, const " . $this->getNativeObjectCppName($def) . " *value)"
            : $this->stdJsonSignature($name, Type::OBJECT);
        $this->stdJsonFunctions[$name] = ['signature' => $signature, 'body' => ''];
        $properties = [];
        for ($current = $def; ; $current = $this->getClass($current->extends)) {
            if ($current->allowsDynamicProperties) {
                $this->stdJsonUnsupported($site, $path . "$class allows dynamic properties");
            }
            $properties = array_replace($current->properties, $properties);
            if (!$current->extends) {
                break;
            }
            if (!$this->hasClass($current->extends)) {
                $this->stdJsonUnsupported($site, $path . "unknown base class of $class");
            }
        }
        $body = $native ? "    auto *object = value;\n"
            : '    auto *object = writer.checkedObject(value, ' . $this->getClassEntryPtr($class) . ");\n";
        $body .= "    writer.object(object, [&]([[maybe_unused]] bool &first) {\n";
        foreach ($properties as $property) {
            if ($property->isStatic() || !$property->isPublic()) {
                continue;
            }
            $body .= $this->stdJsonField($property, $class, $native, $site, $path);
        }
        $this->stdJsonFunctions[$name]['body'] = $body . "    });\n";
        return $name;
    }

    private function stdJsonField(PropertyDef $field, string $class, bool $native, ?Node $site, string $path): string
    {
        $path .= $class . '::$' . $field->name . ' -> ';
        if ($field->getter !== null || $field->virtual || $field->cxxType !== null) {
            $this->stdJsonUnsupported($site, $path . 'unsupported property');
        }
        $container = $field->stdContainer;
        $type = $field->type;
        $valueClass = $field->class;
        // Zend represents ?T and T|null as a Variant even when T is unambiguous.
        if (!$native && $type === Type::VAR && count($field->typeCheck) === 2) {
            [$a, $b] = $field->typeCheck;
            $inner = $a['kind'] === 'isNull' ? $b : ($b['kind'] === 'isNull' ? $a : null);
            $type = match ($inner['kind'] ?? '') {
                'isInt' => Type::INT,
                'isFloat' => Type::FLOAT,
                'isString' => Type::STR,
                'isBool' => Type::BOOL,
                'instanceof' => Type::OBJECT,
                default => $type,
            };
            $valueClass = $inner['class'] ?? '';
        }
        $child = $container !== null ? $this->stdJsonContainer($container, $site, $path)
            : $this->stdJsonValue($type, $valueClass, $site, $path);
        $key = $this->getLiteralString($field->name);
        $body = "        if (!writer.active()) return;\n";
        if ($native) {
            $access = 'object->' . $this->getNativeObjectPropertyCppName($field);
            $body .= "        writer.field(first, $key);\n";
            return $body . ($child === '' ? "        writer.write($access);\n" : "        $child(writer, $access);\n");
        }
        $offset = $this->getPropertyOffset($class, $field->name);
        $body .= "        if (auto *slot = writer.property(object, $offset, first, $key)) {\n";
        if ($container !== null) {
            $id = $this->addStdTypeId($container)['typeId'];
            $body .= "            php::Var owner(slot);\n"
                . "            $child(writer, php::toStdContainer<{$container['decl']}>(owner, $id));\n";
        } elseif ($child !== '') {
            $body .= "            $child(writer, php::Object(slot));\n";
        } else {
            $body .= "            writer.propertyScalar(slot);\n";
        }
        return $body . "        }\n";
    }

    protected function stdJsonDeclarations(string $file): string
    {
        if (empty($this->stdJsonRoots[$file])) {
            return '';
        }
        $code = "#include <typephp_std_json.h>\nnamespace " . $this->getProjectNamespace() . " {\n";
        foreach ($this->stdJsonRoots[$file] as $info) {
            $name = $this->stdJsonRoot($info, null);
            $code .= $this->stdJsonFunctions[$name]['signature'] . ";\n";
        }
        return $code . "}\n";
    }
}
