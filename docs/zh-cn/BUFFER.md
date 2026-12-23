# 字符串与缓冲区

TypePHP 的 `string` 是不可变的值。可以读取任意一个字节，也可以给变量重新赋值。
要修改一段二进制数据，先用 `std::buffer()` 创建缓冲区，写完后调用 `toString()` 取得字符串。

```php
function main(): void
{
    $str = 'hello world';
    $buf = std::buffer($str);
    $buf[4] = '_';
    $buf->write(6, 'TypePHP', 4);

    echo $str, "\n";             // hello world
    echo $buf->toString(), "\n"; // hell_ Typed
}
```

缓冲区按字节工作，能保存任意二进制内容，包括零字节。多字节字符可能占据多个位置。

## 创建缓冲区

```php
$body = std::buffer();            // 初始长度为 0
$body->reserve(4096);             // 预留空间，长度仍为 0
$body->append('hello');
$body->append("!\0");
echo $body->length();             // 7
echo $body->read(1, 3);           // ell
```

工厂的签名为 `std::buffer(string $str = ''): buffer`。它返回全局内置类 `\buffer` 的实例。
在命名空间内也可以直接用 `buffer` 声明参数、返回值和属性。对象可以放入 PHP 数组、传入
ZendVM，也可存入 `mixed` 变量。这个类型依赖 Zend 运行时，Nano 和 WASI 目标不提供此工厂。

## 写入数据

```php
$buf = std::buffer('abcdef');
$buf->write(1, 'XYZ', 2);   // aXYdef
$buf->write(4, '123');      // aXYd123
$buf->write(8, '!');        // aXYd123\0!
```

`write()` 从指定位置开始覆盖，后面的字节不会向右移动。第一个参数必须是非负整数。
第三个参数是从源字符串开头取出的字节数，省略或传入 `null` 时使用全部数据。
长度为 0 时不写入，也不会扩容。负偏移、负长度、长度超过源数据大小会抛出 `ValueError`，
原有数据保持不变。写入位置超过末尾时，中间补零。

下标赋值只接受恰好一个字节的字符串。下标支持负数，`$buf[-1]` 表示已有数据的最后
一个字节。禁止对单个字节取引用或使用 `unset()`。需要追加数据时使用 `append()`。

## 组装协议包

```php
function packet(int $command, string $body): string
{
    $buf = std::buffer();
    $buf->reserve(6 + strlen($body));
    $buf->resize(4);                       // 预留四字节长度字段
    $buf->append(pack('n', $command));
    $buf->append($body);
    $buf->write(0, pack('N', $buf->length() - 4));
    return $buf->toString();
}
```

## 值、别名和快照

```php
$buf = std::buffer('abc');
$alias = $buf;
$copy = clone $buf;
$snapshot = $buf->toString();
$alias[0] = 'X';

echo $buf->toString();   // Xbc
echo $copy->toString();  // abc
echo $snapshot;          // abc
```

赋值和传参共享同一个缓冲区对象。需要独立编辑时使用 `clone`。从字符串创建缓冲区、
克隆以及获取字符串快照都共享底层的 `zend_string`。写入时若还有其他持有者，缓冲区会
分离存储，确保之前的字符串及其作为数组键时的哈希值保持不变。

字符串变量可以使用 `.=`，也可以通过 `string &$s` 替换整个值。直接写入 `$s[$i]`、
复合赋值、自增、删除或对字节取引用均不允许。编译器能确认是字符串时直接报错，
通过动态变量写入字符串时抛出 `Error`。

## 方法一览

| 方法 | 作用 |
|---|---|
| `length(): int` | 返回有效字节数 |
| `capacity(): int` | 返回预留的总字节数 |
| `reserve(int $size): void` | 至少预留指定容量，保留原数据和长度 |
| `resize(int $size): void` | 截断或扩展到指定长度，新增区域填零 |
| `clear(): void` | 清空内容，独占时保留容量 |
| `append(string $data): void` | 追加全部字节 |
| `write(int $offset, string $data, ?int $length = null): void` | 从非负偏移处覆盖数据 |
| `read(int $offset, int $length): string` | 读取完整的指定范围，偏移和长度必须非负，越界抛出 `ValueError` |
| `toString(): string` | 取得当前内容的不可变快照，也可使用 `(string) $buf` |
