# 字符串与缓冲区

TypePHP 的 `string` 是不可变的字节序列。用 `std::readBuffer($str)` 解析收到的二进制数据，
用 `std::writeBuffer()` 组装要发送的数据。两个方法各自返回固定类型的缓冲区。

| 工厂 | 返回类型 | 初始状态 |
|---|---|---|
| `std::readBuffer(string $str)` | `ReadBuffer` | 共享输入字符串，从第 0 字节开始读 |
| `std::writeBuffer(int $capacity = 0)` | `WriteBuffer` | 预留 `$capacity` 字节，长度和写入位置均为 0 |

已知数据包大小时，可以用 `std::writeBuffer(1024)` 一次预留 1024 字节，避免分段写入时多次扩容。
预留空间不会写入数据。写入量超过初始容量时会自动扩容。容量为负数时抛出 `ValueError`。
如果稍后才知道所需容量，可以调用 `reserve()`。

`std::readBuffer('')` 创建空的读缓冲区。`ReadBuffer` 和 `WriteBuffer` 是全局内置类，
可用于参数、返回值和属性。它们依赖 Zend 运行时，Nano 和 WASI 不提供这些接口。

## 组装和解析协议包

下面的消息以 4 字节大端整数记录后续数据长度，接着是 2 字节命令、1 字节版本、4 字节小端浮点数和正文。
写完正文后，回到开头覆盖长度字段，后面的内容保持不变。

```php
<?php
function encode(int $command, float $value, string $body): string
{
    $w = std::writeBuffer(11 + strlen($body));
    $w->fill(0, 4);
    $w->writeInt($command, Bin::UInt16BE);
    $w->writeByte(1);
    $w->writeFloat($value, Bin::Float32LE);
    $w->writeBytes($body);
    $w->rewind();
    $w->writeInt($w->length() - 4, Bin::UInt32BE);
    return $w->toString();
}

function main(): void
{
    $r = std::readBuffer(encode(1001, 1.5, 'OK'));
    $length = $r->readInt(Bin::UInt32BE);
    if ($length < 7 || $length !== $r->remaining()) {
        throw new ValueError('Invalid packet length');
    }
    $command = $r->readInt(Bin::UInt16BE);
    $version = $r->readByte();
    $value = $r->readFloat(Bin::Float32LE);
    $body = $r->readBytes();
    echo $command, '/', $version, '/', $value, '/', $body; // 1001/1/1.5/OK
}
```

## 游标与快照

所有位置和长度都以字节为单位。读写成功后，游标向前移动实际传输的字节数。
读操作不会删除数据。写操作覆盖当前位置的内容，越过末尾时自动扩容。

| 两种缓冲区共有的方法 | 行为 |
|---|---|
| `length(): int` | 返回有效数据的总长度 |
| `tell(): int` | 返回当前游标位置 |
| `seek(int $offset, int $whence = SEEK_SET): void` | 相对开头、当前位置（`SEEK_CUR`）或末尾（`SEEK_END`）移动 |
| `rewind(): void` | 回到开头，等价于 `seek(0)` |
| `toString(): string` | 返回全部内容的不可变快照，不移动游标。也可使用 `(string) $buf` |

两个类型都不能定位到负位置。`ReadBuffer` 最多定位到末尾。`WriteBuffer` 可以定位到末尾之后，
仅移动游标不会分配空间。下一次非空写入会将空隙补零。

```php
$w = std::writeBuffer();
$w->seek(1024);            // tell() 为 1024，length() 和 capacity() 仍为 0
$w->writeByte(65);         // 1024 个零字节，后接 'A'
$w->seek(-1, SEEK_END);
$w->writeByte(ord('B'));   // 覆盖最后一个字节，长度仍为 1025
```

赋值和传参共享对象及游标。`clone` 复制当前游标，之后各自移动。克隆、从字符串创建读缓冲区和
`toString()` 共享底层字符串。写缓冲区在修改共享数据前会分离存储，已有快照保持不变。

## ReadBuffer

| 方法 | 行为 |
|---|---|
| `readByte(): int` | 读取一个字节，返回 0 到 255 的整数 |
| `readInt($format): int` | 按整数格式读取 |
| `readFloat($format): float` | 按浮点格式读取 |
| `readBytes(?int $length = null): string` | 精确读取指定字节数，省略或传入 `null` 时读取全部剩余数据 |
| `remaining(): int` | 返回 `length() - tell()` |
| `eof(): bool` | 游标到达末尾时返回 `true` |

数据不足时抛出 `UnderflowException`，游标不变。读到末尾后，`readBytes()` 和 `readBytes(0)` 返回空字符串。
读取整个输入时可共享字符串，读取子区间会复制所选字节。

## WriteBuffer

| 方法 | 行为 |
|---|---|
| `writeByte(int $value): void` | 写入 0 到 255 的整数 |
| `writeInt(int $value, $format): void` | 按整数格式写入 |
| `writeFloat(float $value, $format): void` | 按浮点格式写入 |
| `writeBytes(string $data): void` | 写入全部字节，包括内嵌的零字节 |
| `fill(int $value, int $length): void` | 从游标处用同一字节填充指定长度，直接使用 `memset`，无需临时字符串 |
| `capacity(): int` | 返回预留的总字节数 |
| `reserve(int $size): void` | 至少预留指定容量，不改变长度或游标 |
| `clear(): void` | 将长度和游标重置为 0，保留当前容量，包括自动扩容得到的空间 |

连续组装多个数据包时，可以在每次写完后调用 `clear()`，重复使用同一个 `WriteBuffer`。
独占底层存储时，`clear()` 直接复用原内存。如果快照、读缓冲区或克隆仍共享这块内存，
`clear()` 会通过写时复制（COW）分配同容量的空存储，跳过旧数据的复制。已有快照和克隆保持不变。

```php
$w = std::writeBuffer(4096);
$w->writeBytes('first');
$packet = $w->toString();
$w->clear();              // length() 和 tell() 为 0，capacity() 仍为 4096
$w->writeBytes('second'); // $packet 仍为 'first'
```

定位参数无效、长度为负或整数超出格式范围时抛出 `ValueError`，游标和内容保持不变。

## Bin

`Bin` 是编译期格式常量的限定名。它不会注册到 Zend，不能用作类型、赋给变量或调用 `cases()`。例如用 `$r->readInt(Bin::UInt32BE)` 读取 4 字节无符号大端整数。

无后缀使用本机字节序。`BE` 为大端，`LE` 为小端。跨机器传输时建议显式指定字节序。

| 字节数 | 有符号整数 | 无符号整数 | 浮点数 |
|---|---|---|---|
| 1 | `Int8` | `UInt8` | — |
| 2 | `Int16`、`Int16BE`、`Int16LE` | `UInt16`、`UInt16BE`、`UInt16LE` | — |
| 4 | `Int32`、`Int32BE`、`Int32LE` | `UInt32`、`UInt32BE`、`UInt32LE` | `Float32`、`Float32BE`、`Float32LE` |
| 8 | `Int64`、`Int64BE`、`Int64LE` | `UInt64`、`UInt64BE`、`UInt64LE` | `Float64`、`Float64BE`、`Float64LE` |

PHP 的 `int` 是有符号 64 位整数。`UInt64` 系列保留全部 64 位，最高位为 1 时读回负数。
例如写入 `-1` 表示 8 个 `0xff` 字节。`Float32` 写入时舍入为单精度，读回为 PHP 的双精度 `float`。

四个数值读写方法只用于编译器可确定类型的缓冲区。直接传入格式常量，写入值使用对应的整数或浮点数。
编译器将格式转换为 C++ 模板参数，生成的调用不查找枚举对象，也不在运行时选择宽度和字节序。
格式变量、动态调用、未定义的格式和整数与浮点格式混用都会导致编译错误。

## 从旧版 buffer 迁移

请同步更新 PHPX 并重新构建。原有的 `std::buffer()`、全局 `buffer` 类、下标读写、`read()`、`write()`、`append()` 和 `resize()` 已移除。

- 原来读取 `$buf[$i]` 的地方，先 `$r->seek($i)`，再用 `chr($r->readByte())` 取得单字节字符串。只需整数时直接用 `readByte()`。
- 修改已有字符串时，创建写缓冲区，用 `writeBytes($str)` 写入原数据，再用 `seek($i)` 和 `writeByte(ord('A'))` 覆盖。ASCII 字符 `'A'` 的值为 65，`ord()` 对多字节字符串只读取首字节。
- 追加前可用 `seek(0, SEEK_END)`。要复制源区间，先定位读缓冲区，再调用 `$w->writeBytes($r->readBytes($n))`。
- 在写缓冲区上使用 `std::readBuffer($w->toString())` 即可从头读取当前快照。
