# Bin 二进制编码扩展方案

`Bin` 是全局编译期枚举。每个成员描述单个值如何编码成字节。编译器根据字面量选择 C++ 模板或专用函数，随后消除格式参数。普通 PHP 和 IDE 使用 `src/polyfills.php` 中的纯枚举。AOT 不向 Zend 注册 `Bin`。

## 第一批已实现

在原有 28 个成员上增加 12 个，合计 40 个。API 和边界规则见[缓冲区](BUFFER.md)。

| 字节 | 有符号 | 无符号 | 用途 |
|---|---|---|---|
| 3 | `Int24`、`Int24LE`、`Int24BE` | `UInt24`、`UInt24LE`、`UInt24BE` | [MySQL 包长](https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_packets.html)、[TLS 握手长度](https://www.rfc-editor.org/rfc/rfc8446.html#section-4)、[线性音频](https://www.rfc-editor.org/rfc/rfc3190.html) |
| 6 | `Int48`、`Int48LE`、`Int48BE` | `UInt48`、`UInt48LE`、`UInt48BE` | [UUIDv7 毫秒时间戳](https://www.rfc-editor.org/rfc/rfc9562.html#section-5.7)、[DTLS 1.2 序列号](https://www.rfc-editor.org/rfc/rfc6347.html#section-4.1) |

无后缀表示本机字节序。网络协议应显式指定 `BE` 或 `LE`。例如 MySQL 的[定长整数采用小端序](https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_integers.html)，包头的 3 字节长度与消息体之间还有 1 字节序号。

```php
$length = $r->readInt(Bin::UInt24LE);
$sequence = $r->readByte();
$payload = $r->slice($length);
```

单个读写操作在输入不足或写入越界时保留游标和内容。上例的三次操作各自推进游标，最后一步失败不会自动回滚前两步。

## 第二批已实现

新增 29 个成员，共 69 个。所有格式仍使用现有的数值读写方法。具体规则见[缓冲区](BUFFER.md)。

- `Float16`、`BFloat16` 各有本机序、`BE`、`LE` 三种格式。使用 `readFloat()` 和 `writeFloat()`，支持次正规数、无穷、NaN 和负零，写入时就近舍入、中点取偶。
- `VLQ` 每组 7 位，高位组优先，最多表示 64 位。300 编码为 `82 2c`，原有的 `UVarInt` 编码为 `ac 02`。
- 物联网设备的无符号压缩 BCD 字段使用 `readInt()`、`writeInt()`。从 `BCD8` 到 `BCD64` 每 8 位一种宽度，除 `BCD8` 外都提供本机序、`BE`、`LE`，共 22 种。日期时间 20261228183549 可用 `Bin::BCD56BE` 写为 7 字节。保留对非法半字节的检查，不支持符号位和标志位混排。

## 第三批已实现

`readBigInt()` 和 `writeBigInt()` 复用 `UInt64` 系列，并新增 `Int128`、`UInt128` 及其 `BE`、`LE` 变体，共 75 个枚举成员。
大整数方法保留无符号 64 位的完整数值范围。原有 `readInt()` 和 `writeInt()` 继续按 64 位位模式处理 `UInt64`。

## 后续候选与使用频率评估

以下均未实现。优先考虑 TypePHP 用户在 Socket、文件和序列化代码中直接处理的字段，其次考虑现有 API 的替代成本、编码规则是否统一。协议的流行程度不能直接代表应用代码手写编解码的频率。

初次抽样覆盖仓库中 635 个受 Git 跟踪的 PHP 和 PHPT 文件（`examples` 229 个、`benchmark` 238 个、`tests/project` 168 个）。按候选名称和常见读写组合检索，样本不足以估算实际项目使用率。下表按协议覆盖面和应用场景估计顺序，未使用生产遥测。以后可按独立项目数复核，同一个项目的重复调用只计一次，排除生成代码、测试和基准。

| 顺序 | 候选 | 预估需求和依据 | 设计约束 |
|---|---|---|---|
| 1 | `SLEB128` | 中。[WebAssembly 有符号整数](https://webassembly.github.io/spec/core/binary/values.html) | 与现有 ZigZag 加 ULEB128 的 `VarInt` 分开。`-1` 分别编码为 `7f` 和 `01`，需检查溢出及截断 |
| 2 | `QuicInt` | 专项。[QUIC](https://www.rfc-editor.org/rfc/rfc9000.html#section-16) 和 [HTTP/3 帧](https://www.rfc-editor.org/rfc/rfc9114.html#section-7.1) 使用，通常由传输库处理 | 首两位选 1、2、4、8 字节，最多 62 位。写出最短形式，读取按字段规则检查 |
| 3 | 40、56 位整数 | 低。待实际协议样本出现 | 可复用 3、6 字节字段的实现。补齐两种宽度会增加 12 个成员 |

定点数需要确定比例和舍入规则，超过 128 位的整数留待后续讨论。

### 暂缓的长度前缀提案

```php
// 仅为候选 API
$w->writeString("hello", Bin::UInt16BE);  // 00 05 68 65 6c 6c 6f
$text = $r->readString(Bin::UInt16BE);
```

仅接受无符号定宽格式或 `UVarInt`。前缀不计入正文长度。写入先验证长度可表示，再一次性预留前缀和正文。读取先检查前缀、调用方长度上限和剩余字节，全部成功后再提交游标。保留 `readBytes()`、`writeBytes()` 处理裸字节，已有明确长度时可用 `slice()` 共享数据。

### 暂时保留在独立 API 中

- MySQL 长度编码整数、CompactSize 等协议专属格式先由协议库实现，遇到跨项目复用再评估。
- Hex、Base64、Base64Url、Base32、Base58、ASCII 和 UTF 系列涉及文本与字节转换，可单独评估 `std::encode()`、`std::decode()`。
- JSON、MessagePack、Protobuf、CBOR 等完整序列化协议，压缩、校验、摘要及 UUID、地址、时间戳等复合语义交给专用库。它们的单个数值字段可以直接使用 `Bin`。
