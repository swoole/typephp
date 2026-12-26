<?php

#[Native]
#[CxxInclude([
    "<cstdint>",
    "<map>",
    "<memory>",
    "<string>",
    "<vector>",
    "my_header.h",
])]
#[CxxExtends(my_lib\BufferBase::class)]
class CppNativeClass {
    #[CxxType(std\string::class)]
    public $myString = "hello world";

    #[CxxType(my_lib\Buffer::class)]
    private $buffer;

    #[CxxType(my_lib\TcpSocket::class)]
    protected $socket;

    #[CxxType("std::shared_ptr<my_lib::Buffer>")]
    private $sharedBuffer;

    #[CxxType(my_lib\Widget::class)]
    private $widget = [0, "", 0.0];

    #[CxxType(uint8_t::class)]
    private $myUint8 = 0;

    #[CxxType(int32_t::class)]
    private $myInt = 100;

    #[CxxType("std::vector<std::string>")]
    protected $myVector = ["java", "php", "cpp"];

    #[CxxType("std::map<std::string, std::string>")]
    protected $myMap = ["language" => "php", "runtime" => "typephp"];

    // 未标记 #[CxxType] 的 PHP 类型属性保持普通 Native 字段语义，可由 PHP 读写
    public int $count = 0;
    public string $label = "ready";

    public function __construct(int $a, float $b, string $c) {}
    public function run(int $x): string {}
}
