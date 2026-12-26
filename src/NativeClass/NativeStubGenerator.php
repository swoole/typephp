<?php

namespace TypePhp\NativeClass;

use TypePhp\Entity\ClassDef;
use TypePhp\Entity\PropertyDef;

/** Generate the ABI shared by TypePHP translation units and external C++ implementations. */
trait NativeStubGenerator
{
    private function cxxLifetimeDeclarations(string $name): string
    {
        // Let the compiler infer the exception specification from every base and
        // member. An explicit noexcept would mask a throwing base destructor.
        return "    ~$name() = default;" . PHP_EOL
            . "    $name(const $name &) = delete;" . PHP_EOL
            . "    $name($name &&) = delete;" . PHP_EOL
            . "    $name &operator=(const $name &) = delete;" . PHP_EOL
            . "    $name &operator=($name &&) = delete;" . PHP_EOL;
    }

    private function cxxFieldDeclaration(ClassDef $class, PropertyDef $property): string
    {
        $type = $property->cxxType ?? $this->getNativeObjectPropertyType($property);
        $name = $property->cxxType !== null
            ? $property->name : $this->getNativeObjectPropertyCppName($property, $class);
        $initializer = $property->default;
        if ($initializer !== null) {
            $initializer = str_starts_with($initializer, '{') ? $initializer : ' = ' . $initializer;
        } elseif ($property->cxxType === null || NativeStubInitializer::isScalarType($type)) {
            $initializer = '{}';
        }
        return "    $type $name" . $initializer . ';' . PHP_EOL;
    }

    private function cxxLayoutChecks(ClassDef $class, string $name): string
    {
        $code = "static_assert(!std::is_abstract_v<$name>);" . PHP_EOL
            . "static_assert(std::is_nothrow_destructible_v<$name>, "
            . '"Native base and member destructors must be noexcept");' . PHP_EOL;
        foreach ($class->properties as $field) {
            if ($field->cxxType !== null) {
                $code .= "static_assert(typephp_cxx_field<decltype($name::{$field->name})>, "
                    . '"Invalid opaque field ' . $field->name . '");' . PHP_EOL;
            }
        }
        return $code;
    }

    protected function externalNativeCall(ClassDef $class, string $call, string $method): string
    {
        if ($class->nativeStub === null) {
            return $call;
        }
        $context = $this->getNativeObjectCppName($class) . '::' . $method;
        return 'typephp_cxx_call("' . $context . '", [&]() -> decltype(auto) { return ' . $call . '; })';
    }

    protected function nativeStubExceptionAdapter(): string
    {
        return <<<'CPP'
#ifndef TYPEPHP_NATIVE_STUB_ABI
#define TYPEPHP_NATIVE_STUB_ABI
#ifdef PHPX_NO_EXCEPTION
#error Native stubs require C++ exception support
#endif
#include <exception>
#include <new>
#include <type_traits>
extern "C" {
#include <ext/spl/spl_exceptions.h>
}

template<class T>
inline constexpr bool typephp_cxx_field = std::is_object_v<T> && !std::is_const_v<T>
    && !std::is_base_of_v<php::Variant, T> && !std::is_same_v<std::remove_cv_t<T>, zval>
    && !std::is_pointer_v<T> && !std::is_member_pointer_v<T> && std::is_nothrow_destructible_v<T>;

template<class F>
inline decltype(auto) typephp_cxx_call(const char *site, F &&call) {
    try {
        return call();
    } catch (zend_object *) {
        throw;
    } catch (const std::bad_alloc &) {
        zend_error_noreturn(E_ERROR, "Out of memory in %s", site);
    } catch (const std::exception &e) {
        php::throwException(spl_ce_RuntimeException, e.what());
        throw;
    } catch (...) {
        zend_error_noreturn(E_ERROR, "Unknown C++ exception in %s at %s:%d", site,
                            zend_get_executed_filename(), zend_get_executed_lineno());
    }
}
#endif

CPP;
    }
}
