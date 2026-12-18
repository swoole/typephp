<?php

namespace NativeStorage {
    #[\Native, \NoExport]
    class Registry
    {
        public static std::map<string, Registry> $map;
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
