# 字符串与缓冲区

TypePHP 的 `string` 是不可变的字节序列。用 `std::readBuffer($str)` 解析收到的二进制数据，
用 `std::writeBuffer()` 组装要发送的数据。两个方法各自返回固定类型的缓冲区。

| 工厂 | 返回类型 | 初始状态 |
|---|---|---|
| `std::readBuffer(string $str)` | `Std\ReadBuffer` | 共享输入字符串，从第 0 字节开始读 |
| `std::writeBuffer(int $capacity = 0)` | `Std\WriteBuffer` | 预留 `$capacity` 字节，长度和写入位置均为 0 |

已知数据包大小时，可以用 `std::writeBuffer(1024)` 一次预留 1024 字节，避免分段写入时多次扩容。
预留空间不会写入数据。写入量超过初始容量时会自动扩容。容量为负数时抛出 `ValueError`。
如果稍后才知道所需容量，可以调用 `reserve()`。

`std::readBuffer('')` 创建空的读缓冲区。`Std\ReadBuffer` 和 `Std\WriteBuffer` 是 `Std` 命名空间中的内置类，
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

两个类型都不能定位到负位置。`Std\ReadBuffer` 最多定位到末尾。`Std\WriteBuffer` 可以定位到末尾之后，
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

## Std\ReadBuffer

| 方法 | 行为 |
|---|---|
| `readByte(): int` | 读取一个字节，返回 0 到 255 的整数 |
| `readInt(Bin $format): int` | 按整数格式读取 |
| `readBigInt(Bin $format): BigInt` | 精确读取 UInt64、Int128 或 UInt128 |
| `readFloat(Bin $format): float` | 按浮点格式读取 |
| `readBytes(?int $length = null): string` | 精确读取指定字节数，省略或传入 `null` 时读取全部剩余数据 |
| `slice(int $length): Std\ReadBuffer` | 从当前位置取出指定长度的只读视图，父游标前进相同字节数 |
| `remaining(): int` | 返回 `length() - tell()` |
| `eof(): bool` | 游标到达末尾时返回 `true` |

数据不足时抛出 `UnderflowException`，游标不变。读到末尾后，`readBytes()` 和 `readBytes(0)` 返回空字符串。
`readBytes()` 读取整个底层字符串时可共享存储，读取子区间时会复制所选字节。

`slice()` 共享原字符串，不复制字节。子视图的游标从 0 开始，`length()` 为切片长度。
视图可以嵌套，读取和定位均受各自边界限制。长度为负时抛出 `ValueError`，数据不足时抛出
`UnderflowException`，两种情况都不移动父游标。即使只保留很小的视图，整个原字符串也会一直存活。
需要长期保存部分内容时，可用 `toString()` 复制视图内的字节。

```php
$r = std::readBuffer("\x02\xac\x02Z");
$body = $r->slice($r->readInt(Bin::UVarInt));
$id = $body->readInt(Bin::UVarInt); // 300
$tail = $r->readBytes();            // 'Z'
```

## Std\WriteBuffer

| 方法 | 行为 |
|---|---|
| `writeByte(int $value): void` | 写入 0 到 255 的整数 |
| `writeInt(int $value, Bin $format): void` | 按整数格式写入 |
| `writeBigInt(BigInt $value, Bin $format): void` | 按 UInt64、Int128 或 UInt128 写入大整数 |
| `writeFloat(float $value, Bin $format): void` | 按浮点格式写入 |
| `writeBytes(string $data): void` | 写入全部字节，包括内嵌的零字节 |
| `fill(int $value, int $length): void` | 从游标处用同一字节填充指定长度，直接使用 `memset`，无需临时字符串 |
| `capacity(): int` | 返回预留的总字节数 |
| `reserve(int $size): void` | 至少预留指定容量，不改变长度或游标 |
| `clear(): void` | 将长度和游标重置为 0，保留当前容量，包括自动扩容得到的空间 |
| `truncate(int $length): void` | 保留前 `$length` 字节和原容量。游标超过新末尾时移回新末尾 |

`truncate(0)` 等价于 `clear()`。要求的长度为负或超过当前长度时抛出 `ValueError`，内容和游标不变。
追加一条记录前可以保存 `$pos = $w->length()`，追加失败后用 `$w->truncate($pos)` 撤销追加。
已被覆盖的字节无法通过截断恢复。

当读写缓冲区都是类型已知的局部变量，且长度为整数字面量、简单的整型局部变量或省略时，
编译器可将 `$w->writeBytes($r->readBytes($n))` 合并为一次直接传输，避免创建中间字符串。
若读取成功后写入失败，读游标仍已前进。带副作用的长度表达式保留原调用顺序。

连续组装多个数据包时，可以在每次写完后调用 `clear()`，重复使用同一个 `Std\WriteBuffer`。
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

## `Bin`

`Bin` 是全局编译期枚举，与 `std`、`Type` 同级。全局代码直接写 `$r->readInt(Bin::UInt32BE)`。
在命名空间内可导入 `use Bin;`，也可以直接写 `$r->readInt(\Bin::UInt32BE)`。
`src/polyfills.php` 为普通 PHP 和 IDE 提供含 75 个成员的无关联值枚举。
AOT 只接受直接传给数值读写方法的枚举成员，编译后消除格式参数，不向 Zend 注册 `Bin`。
用户代码不能将 `Bin` 用作运行时类型，也不能通过变量传递格式。

定宽格式无后缀时使用本机字节序。`BE` 为大端，`LE` 为小端。跨机器传输时建议显式指定字节序。

| 字节数 | 有符号整数 | 无符号整数 | 浮点数 |
|---|---|---|---|
| 1 | `Int8` | `UInt8` | — |
| 2 | `Int16`、`Int16BE`、`Int16LE` | `UInt16`、`UInt16BE`、`UInt16LE` | `Float16`、`Float16BE`、`Float16LE`、`BFloat16`、`BFloat16BE`、`BFloat16LE` |
| 3 | `Int24`、`Int24BE`、`Int24LE` | `UInt24`、`UInt24BE`、`UInt24LE` | — |
| 4 | `Int32`、`Int32BE`、`Int32LE` | `UInt32`、`UInt32BE`、`UInt32LE` | `Float32`、`Float32BE`、`Float32LE` |
| 6 | `Int48`、`Int48BE`、`Int48LE` | `UInt48`、`UInt48BE`、`UInt48LE` | — |
| 8 | `Int64`、`Int64BE`、`Int64LE` | `UInt64`、`UInt64BE`、`UInt64LE` | `Float64`、`Float64BE`、`Float64LE` |
| 16 | `Int128`、`Int128BE`、`Int128LE` | `UInt128`、`UInt128BE`、`UInt128LE` | — |

24 位和 48 位整数分别读写 3 字节和 6 字节，没有对齐填充。有符号数使用补码，读取时按字段宽度扩展符号位。
`Int24` 范围为 −8,388,608 至 8,388,607，`UInt24` 范围为 0 至 16,777,215。
`Int48` 范围为 −140,737,488,355,328 至 140,737,488,355,327，`UInt48` 范围为 0 至 281,474,976,710,655。
写入越界抛出 `ValueError`，读取不足抛出 `UnderflowException`。两种错误都保留原游标和内容。
后续候选格式和优先级见 [Bin 扩展方案](BIN_ROADMAP.md)。

### 大整数读写

`readBigInt()` 始终返回 `BigInt`，`writeBigInt()` 的值参数必须是 `BigInt`。超出 PHP `int` 范围的字面值请用十进制字符串传给 `std::bigInt()`，避免先转为浮点数而损失精度。

| 格式（均可加 BE 或 LE） | 字节数 | 允许的数值 |
|---|---|---|
| `UInt64` | 8 | 0 至 2⁶⁴ − 1 |
| `Int128` | 16 | −2¹²⁷ 至 2¹²⁷ − 1，使用补码 |
| `UInt128` | 16 | 0 至 2¹²⁸ − 1 |

两种读法都消耗 8 字节。对于 8 个 `ff`，`readInt(Bin::UInt64BE)` 保留位模式并返回 `-1`，`readBigInt(Bin::UInt64BE)` 返回正数 `18446744073709551615`。
`writeInt(-1, Bin::UInt64BE)` 仍写入 8 个 `ff`。大整数方法严格检查范围，无符号格式拒绝负数。
128 位格式只用于大整数方法。格式不匹配时编译失败。写入越界抛出 `ValueError`，读取不足抛出 `UnderflowException`，失败时游标和内容不变。

```php
$w = std::writeBuffer();
$w->writeBigInt(std::bigInt("18446744073709551615"), Bin::UInt64BE);
$w->writeBigInt(std::bigInt("-2"), Bin::Int128LE);
$r = std::readBuffer($w->toString());
echo $r->readBigInt(Bin::UInt64BE)->toString(), "/", $r->readBigInt(Bin::Int128LE)->toString();
// 18446744073709551615/-2
```

### 浮点数

`Float32` 写入时舍入为单精度，读回为 PHP 的双精度 `float`。

`Float16` 使用 IEEE 754 binary16（5 位指数、10 位小数字段）。`BFloat16` 使用 8 位指数、7 位小数字段，范围更大，精度更低。
两者都用 `writeFloat()` 和 `readFloat()`。写入从 PHP 双精度直接舍入到最近的可表示值，恰好在中点时取偶数，溢出得到带符号的无穷。
读取返回 PHP `float`。支持次正规数、正负零、无穷和 NaN，不保留 NaN 的载荷。

### 无符号压缩 BCD

使用 `readInt()`、`writeInt()`。每个字节保存两位十进制数字，高四位存十位，低四位存个位。名称中的数字是位宽，`BCD24` 占 3 字节，可保存 6 位数字。
位数不足时左侧补零。无后缀使用本机字节序，`LE` 只反转字节顺序，字节内的数字顺序不变。
例如 1234 的 `BCD16BE` 是 `12 34`，`BCD16LE` 是 `34 12`。读取为整数后不保留前导零。

| 字节数 | 可存十进制位数 | 格式 |
|---|---|---|
| 1 | 2 | `BCD8` |
| 2 | 4 | `BCD16`、`BCD16BE`、`BCD16LE` |
| 3 | 6 | `BCD24`、`BCD24BE`、`BCD24LE` |
| 4 | 8 | `BCD32`、`BCD32BE`、`BCD32LE` |
| 5 | 10 | `BCD40`、`BCD40BE`、`BCD40LE` |
| 6 | 12 | `BCD48`、`BCD48BE`、`BCD48LE` |
| 7 | 14 | `BCD56`、`BCD56BE`、`BCD56LE` |
| 8 | 16 | `BCD64`、`BCD64BE`、`BCD64LE` |

负数、超出字段容量的整数或含 A～F 的半字节会触发 `ValueError`。数据不足触发 `UnderflowException`。两种错误都保留游标和内容。设备寄存器中混有标志位时，先用 `readByte()` 取出并拆分字段。

```php
$w = std::writeBuffer();
$w->writeInt(20261228183549, Bin::BCD56BE);
$w->writeFloat(1.5, Bin::Float16BE);
$w->writeFloat(1.5, Bin::BFloat16BE);
$w->writeInt(300, Bin::VLQ);
echo bin2hex($w->toString()); // 202612281835493e003fc0822c
```

### 变长整数

变长整数只用于 `readInt()` 和 `writeInt()`，占 1 到 10 字节，不接受字节序后缀。

| 格式 | 编码 | 示例 |
|---|---|---|
| `Bin::UVarInt` | 无符号 LEB128，与 `UInt64` 一样保留全部 64 位 | 300 编码为 `ac 02` |
| `Bin::VarInt` | 有符号整数先经 ZigZag 映射，再按无符号 LEB128 编码 | -123 编码为 `f5 01` |
| `Bin::VLQ` | 无符号，每组 7 位，高位组优先，与 `UInt64` 一样保留全部 64 位 | 300 编码为 `82 2c` |

VLQ 每字节的最高位表示是否继续。写出最短形式，读取最多接受 10 字节。具体协议若规定更短的上限，调用方应另外检查。

数据不完整时抛出 `UnderflowException`，编码超过 64 位时抛出 `ValueError`，读游标均不变。
数值读写方法只用于编译器可确定类型的缓冲区。直接传入枚举成员，写入值使用对应的 `int`、`BigInt` 或 `float`。
编译器为定宽格式生成 C++ 模板调用，为变长整数直接选择编解码函数，无需运行时查找格式。
格式变量、动态调用、未定义的格式和整数与浮点格式混用都会导致编译错误。

## 从旧版 buffer 迁移

使用旧全局类名的代码可在文件顶部添加 `use Std\ReadBuffer;` 和 `use Std\WriteBuffer;`。
反射和类名字符串使用完整名称。`std::readBuffer()` 与 `std::writeBuffer()` 的调用方式不变。

请同步更新 PHPX 并重新构建。原有的 `std::buffer()`、全局 `buffer` 类、下标读写、`read()`、`write()`、`append()` 和 `resize()` 已移除。

- 原来读取 `$buf[$i]` 的地方，先 `$r->seek($i)`，再用 `chr($r->readByte())` 取得单字节字符串。只需整数时直接用 `readByte()`。
- 修改已有字符串时，创建写缓冲区，用 `writeBytes($str)` 写入原数据，再用 `seek($i)` 和 `writeByte(ord('A'))` 覆盖。ASCII 字符 `'A'` 的值为 65，`ord()` 对多字节字符串只读取首字节。
- 追加前可用 `seek(0, SEEK_END)`。要复制源区间，先定位读缓冲区，再调用 `$w->writeBytes($r->readBytes($n))`。
- 在写缓冲区上使用 `std::readBuffer($w->toString())` 即可从头读取当前快照。
