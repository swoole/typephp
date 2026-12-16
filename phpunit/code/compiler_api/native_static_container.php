<?php

namespace NativeStorage {
    #[\Native, \NoExport]
    class Registry
    {
        #[\StdMap(\Type::String, Registry::class)]
        public static $map;
    }

    #[\Native, \NoExport]
    class Child extends Registry
    {
    }

    #[\NoExport]
    function insert(Registry $value): void
    {
        Child::$map['child'] = $value;
    }
}

namespace {
    function main(): void
    {
    }
}
