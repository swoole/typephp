# AOT 编译器通用方法（Universal Methods）使用教程

通用方法让你在数值、字符串、数组和流上使用 `$value->method()` 语法。编译器根据接收者的静态类型选择运算符、PHP 函数或 C++ 方法。

> ⚠️ **编译器强依赖**：当前 TypePHP 编译器对 `toArray`、`toInt`、`toFloat` 等关键词方法是强依赖，只有依靠这些方法才能建立类型系统，因此它们由编译器内置，**其类型契约无法在 PHP 代码层被更改**。典型例子：编译器看到 `toArray()` 就知道表达式一定是 `php::Array` 类型。
>
> 由 TypePHP 编译的 class 仍可自行实现 `toInt`、`toFloat`、`toString`、`toBool`、`toArray`，但声明必须是 `public`、非 static、无参数，且返回类型与关键词完全一致（不可为 nullable、不可按引用返回），否则编译报错（interface、trait 同样适用）。当接收者的静态类（或其父类/接口）声明了此类方法时，调用按普通方法处理，优先于内置转换；`toString()` 的顺序为 `toString()`、`__toString()`、默认转换。`mixed`/`any`/`object` 接收者会在运行时检查：对象调用其同名方法（并校验签名，不符则抛出 Error），其他值（含 `null`）仍直接走默认转换。其余关键词方法（`toAny`、`toRef`、`toObject`、`instanceOf`、`toStdList`、`toStdDict`、`toStream`、`toBigInt`、`toBigFloat`、`toDecimal`）仍为保留名：普通 class 不可声明（Native class 的显式转换方法不受影响）。

## 目录

1. [什么是通用方法](#1-什么是通用方法)
2. [设计原理](#2-设计原理)
3. [支持的类型一览](#3-支持的类型一览)
4. [Int 整型方法](#4-int-整型方法)
5. [Float 浮点型方法](#5-float-浮点型方法)
6. [Bool 布尔型方法](#6-bool-布尔型方法)
7. [String 字符串方法](#7-string-字符串方法)
8. [Array 数组方法](#8-array-数组方法)
9. [Stream 流方法](#9-stream-流方法)
10. [Big* 高精度类型方法](#10-big-高精度类型方法)
11. [方法链式调用](#11-方法链式调用)
12. [可变方法 vs 不可变方法](#12-可变方法-vs-不可变方法)
13. [Var 类型的方法查找](#13-var-类型的方法查找)
14. [类型扩展方法](#14-类型扩展方法)
15. [关键词扩展方法](#15-关键词扩展方法)
16. [完整示例](#16-完整示例)

## 1. 什么是通用方法

```php
// 字符串上直接调用方法
$s = "hello world";
echo $s->length();          // → strlen($s) → 11
echo $s->upper();           // → strtoupper($s) → "HELLO WORLD"
echo $s->substr(0, 5);      // → substr($s, 0, 5) → "hello"

// 数组上直接调用方法
$arr = [1, 3, 5, 7, 9];
echo $arr->count();         // → count($arr) → 5
echo $arr->contains(3);     // → in_array(3, $arr) → true
$arr->push(11);             // → array_push($arr, 11)

// 整数上直接调用方法
$a = 100;
$a = $a->add(50);           // 150
echo $a->toString();        // → "150"

// 高精度类型上直接调用方法
$big = std::bigInt("12345678901234567890");
echo $big->mul(2)->toString();  // → "24691357802469135780"
```

部分通用方法严格检查返回值。`base64Decode()`、`mbDetectEncoding()`、`mbConvertEncoding()`、`jsonEncode()` 以及流的 `read()`、`write()`、`getLine()` 等方法在底层函数返回 `false` 时抛出 `TypeError`。`jsonDecodeToObject()` 也要求解码结果为对象。流的 `enableCrypto()` 可能返回 `true`、`false` 或 `0`，请用严格比较区分。

---

## 2. 设计原理

### 2.1 编译期消解

每个通用方法调用在编译时经过以下步骤：

1. **类型推断**：编译器推断调用者（receiver）的类型（Int / Float / String / Array / Stream / BigInt / Decimal / BigFloat / Var）
2. **方法查找**：在该类型的方法表中查找方法定义
3. **参数校验**：检查参数个数是否在 `min_args` ~ `max_args` 范围内
4. **代码生成**：根据 handler 类型生成对应的 C/C++ 调用代码

与 PHP 一致，方法名不区分大小写：`$x->TOARRAY()` 就是关键词方法 `toArray()`，`$s->STARTSWITH('a')` 就是 `startsWith()`，`MethodsFor` 扩展方法（包括 `*` 关键词扩展）也按同样规则匹配。`MethodsFor('*')` 提供者不能声明与内置关键词方法同名（`toInt`、`toArray`、`instanceOf` 等）的 public 方法，否则编译报错。静态书写的方法名会在查找前被规范化；动态方法名（`$x->$name()`）是运行时调用，不会解析为关键词方法。

### 2.2 Handler 类型

下表列出常见的处理方式。

| Handler | 说明 | 示例 |
|---------|------|------|
| `calc_op` | 直接生成 C++ 运算符代码（仅 Int/Float） | `$a->add(1)` → `a + 1` |
| `php_fn` | 调用 PHP 标准库函数 | `$s->length()` → `strlen(s)` |
| `cpp_fn` | 调用 `phpx` C++ 静态方法 | `$big->add(1)` → `BigInt::add($big, 1)` |
| `direct_method` | 调用 Variant 的 C++ 成员方法 | `$s->equals("x")` → `s.equals("x")` |
| `convert_fn` | 类型转换 | `$a->toFloat()` → `php::toFloat(a)` |
| `php_fn_ref` | 调用 PHP 函数并通过引用修改原值（仅 Array） | `$arr->push(1)` → `array_push($arr, 1)` |
| `direct_method_mutate` | 调用 Variant 的变异成员方法 | `$arr->set(0, 1)` → `arr.set(0, 1)` |


### 2.3 参数与求值顺序

映射到 PHP 函数的内置方法（`php_fn` 和 `php_fn_ref`）支持底层函数的命名参数。例如 `replace()` 对应 `str_replace()`，字符串本身已占用 `subject`。

```php
$s = 'a-b-c';
echo $s->replace(replace: '+', search: '-'); // a+b+c
echo $s->pad(8, pad_type: STR_PAD_LEFT);      // "   a-b-c"
$items = ['b', 'a'];
$items->sort(flags: SORT_STRING);              // ['a', 'b']
```

实参按书写顺序求值，跳过的可选参数采用 PHP 默认值。不能重复指定接收者、固定参数或已经传入的参数。其他内置实现（如 `add()`）只接受位置参数。所有内置通用方法都拒绝参数展开（`...$args`）和调用处的显式引用（`&$arg`）。自定义扩展方法遵循提供者的方法签名。

### 2.4 扩展方法按静态类型绑定

`MethodsFor` 扩展方法根据接收者声明的类选择。若已编译的子类声明了同名真实方法，仍会调用扩展方法，编译器会给出警告，因为它绕过了该子类方法。运行时才加载的子类不会被检测。

---

## 3. 支持的类型一览

| 类型 | 方法数量 | 主要分类 |
|------|---------|---------|
| **Int** | 27 | 算术、数学函数 |
| **Float** | 26 | 算术、数学函数、三角函数 |
| **Bool** | 0 | 仅支持关键词转换 |
| **String** | 90 | 字符串操作、搜索、编码、Hash、多字节、序列化 |
| **Array** | 57 | 增删改查、排序、遍历、集合运算、序列化 |
| **Stream** | 33 | 读写、定位、锁、Socket、过滤 |
| **BigInt** | 21 | 算术、比较、GCD、位运算、位移、divmod、powmod、sqrt |
| **Decimal** | 15 | 算术、比较、pow、divmod、powmod、sqrt、floor、ceil、round |
| **BigFloat** | 8 | 算术、比较 |

上表按接收者统计内置通用方法，不计自定义扩展和 `toInt()`、`toString()` 等[类型转换关键词](https://github.com/swoole/typephp-docs/blob/master/zh-cn/type-convert.md)。

---

## 4. Int 整型方法

`int` 和 `float` 的 `add/sub/mul/div`、`min/max/abs` 都保留接收者类型。原生数值中只有 `int` 支持 `mod()`。`float` 的 `pow()` 返回浮点数。例如 `$n = 7` 时，`$n->div(2)` 返回整数 `3`。整数方法要求整数操作数，浮点方法也接受整数。已知类型不匹配时编译失败，动态参数不匹配时抛出 `TypeError`。

整数 `div()` 和 `mod()` 不检查除数。调用前请排除零，以及 `PHP_INT_MIN` 与 `-1` 的组合，否则程序可能因 `SIGFPE` 终止。浮点数除零可得到 `INF` 或 `NAN`。 原生有符号整数溢出不会自动提升为浮点数，运算前应检查取值范围。

### 4.1 算数运算（返回 Int）

```php
$a = 100;

$a->add(50);        // $a + 50  → 返回 150
$a->sub(30);        // $a - 30  → 返回 70
$a->mul(2);         // $a * 2   → 返回 200
$a->div(4);         // $a / 4   → 返回 25
$a->mod(7);         // $a % 7   → 返回 2

$a->inc();          // $a + 1  → 返回 101
$a->dec();          // $a - 1  → 返回 99
```

```php
$a = 100;
$b = $a->add(50);  // $a 依然是 100，$b 是 150（返回新值，原值不变）
```

### 4.2 数学函数

```php
$a = -100;

$a->abs();          // abs($a)         → 100
$a->ceil();         // ceil($a)        → -100.0 (float)
$a->floor();        // floor($a)       → -100.0 (float)
$a->round();        // round($a)       → -100.0 (float)
$a->sqrt();         // sqrt($a)        → NaN（负数无平方根）
$a->pow(3);         // $a ** 3         → -1000000
$a->log();          // log($a)         → NaN
$a->log10();        // log10($a)       → NaN
$a->exp();          // exp($a)         → 3.72e-44 (float)

$a->max(50);        // max($a, 50)     → 50
$a->min(50);        // min($a, 50)     → -100
```

> **注意**：`ceil`、`floor`、`round` 返回 **Float 类型**（PHP 标准行为）。`pow` 返回 **Var 类型**（因为幂运算结果可能溢出）。

### 4.3 三角函数

```php
$a = 0;

$a->sin();          // sin(0)     → 0.0
$a->cos();          // cos(0)     → 1.0
$a->tan();          // tan(0)     → 0.0
$a->asin();         // asin(0)    → 0.0
$a->acos();         // acos(1)    → 0.0
$a->atan();         // atan(0)    → 0.0
$a->atan2(1);       // atan2(0,1) → 0.0
$a->deg2rad();      // deg2rad(0) → 0.0
$a->rad2deg();      // rad2deg(0) → 0.0
```

### 4.4 类型转换

```php
$a = 42;

$a->toFloat();      // (float) $a  → 42.0
$a->toString();     // (string) $a → "42"
$a->toBool();       // (bool) $a   → true
```

### 4.5 完整方法列表

| 方法 | 参数 | 返回类型 | 说明 |
|------|------|---------|------|
| `add($x)` | 1 | Int | 加法 |
| `sub($x)` | 1 | Int | 减法 |
| `mul($x)` | 1 | Int | 乘法 |
| `div($x)` | 1 | Int | 除法 |
| `mod($x)` | 1 | Int | 取模 |
| `inc()` | 0 | Int | 自增（返回 $a + 1） |
| `dec()` | 0 | Int | 自减（返回 $a - 1） |
| `abs()` | 0 | Int | 绝对值 |
| `ceil()` | 0 | Float | 向上取整 |
| `floor()` | 0 | Float | 向下取整 |
| `round()` | 0-2 | Float | 四舍五入 |
| `sqrt()` | 0 | Float | 平方根 |
| `pow($x)` | 1 | Var | 幂运算 |
| `log()` | 0-1 | Float | 自然对数 |
| `log10()` | 0 | Float | 以 10 为底的对数 |
| `exp()` | 0 | Float | e 的指数 |
| `sin()` | 0 | Float | 正弦 |
| `cos()` | 0 | Float | 余弦 |
| `tan()` | 0 | Float | 正切 |
| `asin()` | 0 | Float | 反正弦 |
| `acos()` | 0 | Float | 反余弦 |
| `atan()` | 0 | Float | 反正切 |
| `atan2($x)` | 1 | Float | 二参数反正切 |
| `deg2rad()` | 0 | Float | 角度转弧度 |
| `rad2deg()` | 0 | Float | 弧度转角度 |
| `max($x)` | 1 | Int | 取最大值 |
| `min($x)` | 1 | Int | 取最小值 |
| `toFloat()` | 0 | Float | 转浮点 |
| `toString()` | 0 | String | 转字符串 |
| `toBool()` | 0 | Bool | 转布尔 |

---

## 5. Float 浮点型方法

Float 的方法集与 Int 几乎完全相同，但返回类型为 Float（`ceil`/`floor`/`round`/三角函数等仍为 Float）。

```php
$f = 3.14;

$f->add(1.0);       // $f + 1.0  → 返回 4.14
$f->sub(1.0);       // $f - 1.0  → 返回 2.14
$f->mul(2.0);       // $f * 2.0  → 返回 6.28
$f->div(2.0);       // $f / 2.0  → 返回 1.57

$f->abs();          // abs(3.14) → 3.14
$f->sqrt();         // sqrt(3.14) → 1.772...
$f->sin();          // sin(3.14)  → 0.00159...
$f->round(2);       // round(3.14, 2) → 3.14

// Float 特有的转换
$f->toInt();        // (int) $f   → 3
$f->toString();     // (string) $f → "3.14"
$f->toBool();       // (bool) $f  → true
```

Float 与 Int 方法的主要区别：
- `mod($x)` 仅适用于原生整数。
- 算术方法直接操作 C++ `double`，性能与手写 C 代码一致

---

## 6. Bool 布尔型方法

Bool 类型仅有两个转换方法：

```php
$b = true;

$b->toInt();        // (int) $b   → 1
$b->toString();     // (string) $b → "1"
```

---

## 7. String 字符串方法

String 拥有最丰富的方法集，涵盖日常开发的大部分字符串操作需求。

### 7.1 基本操作

```php
$s = "hello world";

$s->length();           // strlen($s)         → 11
$s->isEmpty();          // empty($s)          → false
$s->upper();            // strtoupper($s)     → "HELLO WORLD"
$s->lower();            // strtolower($s)     → "hello world"
$s->upperFirst();       // ucfirst($s)        → "Hello world"
$s->lowerFirst();       // lcfirst($s)        → "hello world"
$s->upperWords();       // ucwords($s)        → "Hello World"

$s->trim();             // trim($s)           → "hello world"
$s->lTrim();            // ltrim($s)          → "hello world"
$s->rTrim();            // rtrim($s)          → "hello world"
$s->trim(" \t\n\r");    // trim($s, chars)
```

### 7.2 搜索与比较

```php
$s = "hello world";

// 判断
$s->startsWith("hello");    // str_starts_with(...)    → true
$s->endsWith("world");      // str_ends_with(...)      → true
$s->contains("lo wo");      // str_contains(...)       → true
$s->compare("hello");       // strcmp(...)             → >0
$s->iCompare("HELLO");      // strcasecmp(...)         → 0
$s->isNumeric();            // is_numeric(...)         → false

// 位置查找
$s->indexOf("world");       // strpos($s, "world")     → 6
$s->lastIndexOf("o");       // strrpos($s, "o")        → 7
$s->iIndexOf("WORLD");      // stripos($s, "WORLD")    → 6
$s->iLastIndexOf("O");      // strripos($s, "O")       → 7

// 内容查找
$s->find("world");          // strstr($s, "world")     → "world"
$s->iFind("WORLD");         // stristr($s, "WORLD")    → "world"
$s->lastCharIndexOf("o");   // strrchr($s, "o")        → "orld"
```

### 7.3 截取与替换

```php
$s = "hello world";

// 截取
$s->substr(0, 5);           // substr($s, 0, 5)        → "hello"
$s->substr(6);              // substr($s, 6)           → "world"

// 统计
$s->substrCount("l");       // substr_count($s, "l")   → 3
$s->wordCount();            // str_word_count($s)      → 2

// 替换
$s->replace("hello", "hi");        // str_replace("hello", "hi", $s)
$s->iReplace("HELLO", "hi");       // str_ireplace(...)
$s->substrReplace("hi", 0, 5);     // substr_replace($s, "hi", 0, 5)
$s->stripTags();                   // strip_tags($s)
$s->stripTags("<br><p>");          // strip_tags($s, tags)
```

### 7.4 拆分与连接

```php
$s = "hello world";

// 拆分
$words = $s->split(" ");            // explode(" ", $s) → ["hello", "world"]
$words->count();                    // 2

// 连接（在数组上操作）
$words->join(", ");                 // implode(", ", $words) → "hello, world"

// 重复
$s->repeat(3);                      // str_repeat($s, 3) → "hello worldhello worldhello world"

// 填充
$s->pad(20, "-");                   // str_pad($s, 20, "-")
```

### 7.5 编码与转义

```php
$s = "hello world & <test>";

$s->htmlEntityEncode();             // htmlentities($s)
$s->htmlEntityDecode();             // html_entity_decode($s)
$s->htmlSpecialCharsEncode();       // htmlspecialchars($s)
$s->htmlSpecialCharsDecode();       // htmlspecialchars_decode($s)

$s->urlEncode();                    // urlencode($s)       → "hello+world+%26+%3Ctest%3E"
$s->urlDecode();                    // urldecode($s)
$s->rawUrlEncode();                 // rawurlencode($s)
$s->rawUrlDecode();                 // rawurldecode($s)

$s->addSlashes();                   // addslashes($s)
$s->stripSlashes();                 // stripslashes($s)
$s->addCSlashes("A..z");            // addcslashes($s, "A..z")
$s->stripCSlashes();                // stripcslashes($s)

$s->base64Encode();                 // base64_encode($s)
$s->base64Decode();                 // base64_decode($s)
```

### 7.6 Hash 与校验

```php
$s = "hello";

$s->md5();          // md5($s)       → "5d41402abc4b2a76b9719d911017c592"
$s->sha1();         // sha1($s)      → "aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d"
$s->crc32();        // crc32($s)     → 907060870
$s->hash("sha256"); // hash("sha256", $s) → "2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824"
$s->hashCode();     // C++ std::hash → 哈希值 (int)
```

### 7.7 正则匹配

```php
$s = "hello world";

// match(pattern) → 返回匹配数组
$result = $s->match("/hello/");

// matchAll(pattern) → 返回所有匹配结果
$results = $s->matchAll("/[a-z]+/");
```

### 7.8 序列化

```php
$s = '{"name":"John","age":30}';

$data = $s->jsonDecode();           // json_decode($s, true)  → ["name" => "John", ...]
$obj = $s->jsonDecodeToObject();    // json_decode($s)        → stdClass

$s = 'a:3:{i:0;s:3:"foo";i:1;s:3:"bar";i:2;s:3:"baz";}';
$arr = $s->unserialize();           // unserialize($s)        → ["foo", "bar", "baz"]
$same = $s->unmarshal();             // unserialize($s)
```

### 7.9 多字节字符串（mbstring）

以 `mb` 前缀开头的方法对应 PHP 的 `mb_*` 函数族：

```php
$s = "你好世界";

$s->mbLength();                     // mb_strlen($s)          → 4
$s->mbUpper();                      // mb_strtoupper($s)
$s->mbLower();                      // mb_strtolower($s)
$s->mbSubstr(0, 2);                 // mb_substr($s, 0, 2)    → "你好"
$s->mbIndexOf("世界");              // mb_strpos($s, "世界")  → 2
$s->mbFind("世");                   // mb_strstr($s, "世")
$s->mbDetectEncoding();             // mb_detect_encoding($s)
$s->mbConvertEncoding("UTF-8");     // mb_convert_encoding($s, "UTF-8")
$s->mbConvertCase(MB_CASE_TITLE);   // mb_convert_case($s, MB_CASE_TITLE)
$s->mbTrim();                       // mb_trim($s)
$s->mbLTrim();                      // mb_ltrim($s)
$s->mbRTrim();                      // mb_rtrim($s)
```

| 方法 | 对应函数与返回值 |
| --- | --- |
| `mbUpperFirst()`、`mbLowerFirst()` | `mb_ucfirst`、`mb_lcfirst` 将首字符转为大写或小写 |
| `mbSubstrCount($needle)` | `mb_substr_count` 返回子串出现次数 |
| `mbIIndexOf($needle)` | `mb_stripos` 忽略大小写查找首次出现的字符位置 |
| `mbLastIndexOf($needle)`、`mbILastIndexOf($needle)` | `mb_strrpos`、`mb_strripos` 查找最后一次出现的字符位置，后者忽略大小写 |
| `mbLastCharIndexOf($char)`、`mbILastCharIndex($char)` | `mb_strrchr`、`mb_strrichr` 返回从最后一个匹配字符开始的子串，后者忽略大小写 |
| `mbIFind($needle)` | `mb_stristr` 忽略大小写，返回从第一次匹配开始的子串 |
| `mbCut($start, $length)` | `mb_strcut` 以字节为单位截取，保留完整字符 |

查找失败返回 `false`。位置 0 表示匹配开头，请用 `!== false` 判断。注意 `mbILastCharIndex` 的拼写及其字符串返回值。

### 7.10 C++ 原生方法

以下方法直接调用 `phpx::Variant` 的 `C++` 成员函数，无 `PHP` 函数对应：

```php
$s = "hello";

$s->equals("hello");        // C++ String.equals() —— 值比较
```

### 7.11 字节操作与解析

| 示例 | 结果或用途 |
| --- | --- |
| `'abcd'->chunkSplit(2, '-')` | `'ab-cd-'`，每块末尾都会追加分隔符 |
| `'aba'->countChars(1)` | 返回出现过的字节及次数，键为字节值 |
| `'abc'->reverse()` | `'cba'`，对应 `strrev()` |
| `'abc'->shuffle()` | 返回随机重排字节后的字符串 |
| `'a9'->incr()`、`'b0'->decr()` | 分别返回 `'b0'`、`'a9'`，用于 ASCII 字母数字串 |
| `'abc'->substrCompare('bc', 1)` | 从偏移量 1 开始比较，结果为 0。可继续传入长度和是否忽略大小写 |
| `'a=1&b=two'->parseStr()` | 直接返回 `['a' => '1', 'b' => 'two']` |
| `'https://example.org/a'->parseUrl(PHP_URL_HOST)` | 返回 `'example.org'`。省略参数时解析整个 URL，解析失败可返回 `false` |

`reverse()`、`shuffle()` 和 `chunkSplit()` 按字节处理，可能拆开多字节字符。

---

## 8. Array 数组方法

Array 方法分为**只读方法**和**变异方法**两类。变异方法会直接修改原数组变量。

### 8.1 基本信息

```php
$arr = [1, 3, 5, 7, 9];

$arr->count();          // count($arr)         → 5
$arr->isEmpty();        // empty($arr)         → false
$arr->isList();         // array_is_list($arr) → true
```

### 8.2 增删改查

```php
$arr = [1, 2, 3];

// 变异方法（修改原数组）
$arr->push(4);              // array_push($arr, 4)          → [1,2,3,4]
$arr->push(5, 6, 7);        // 支持多个参数
$arr->pop();                // array_pop($arr)              → 返回 7
$arr->shift();              // array_shift($arr)            → 返回 1
$arr->unshift(0);           // array_unshift($arr, 0)       → [0,...]
$arr->set(0, 100);          // C++ Array.set(0, 100)        → [100,...]
$arr->del(0);               // C++ Array.del(0)             → 删除索引 0
$arr->clean();              // C++ Array.clean()            → []

// 只读方法
$arr = ['a' => 1, 'b' => 2, 'c' => 3];
$arr->get('a');             // C++ Array.get('a')           → 1
$arr->keyExists('a');       // array_key_exists('a', $arr)  → true
$arr->contains(2);          // in_array(2, $arr)            → true
$arr->search(2);            // array_search(2, $arr)        → "b"
$upper = $arr->changeKeyCase(CASE_UPPER); // ['A' => 1, 'B' => 2, 'C' => 3]
```

`changeKeyCase()` 对应 `array_change_key_case()`，默认将字符串键转为小写，整数键保持不变。普通 PHP 数组的 `contains($value, true)` 启用严格比较。

### 8.3 遍历与聚合

```php
$arr = [1, 3, 5, 7, 9];

$arr->sum();                // array_sum($arr)       → 25
$arr->product();            // array_product($arr)   → 945
$arr->all(fn($v) => ...);   // array_all($arr, fn)
$arr->any(fn($v) => ...);   // array_any($arr, fn)

$arr->map(fn($v) => $v * 2);// array_map(fn, $arr)   → [2,6,10,14,18]
$arr->reduce(fn($c, $v) => $c + $v, 0);  // array_reduce($arr, fn, 0)
$arr->filter(fn($v) => $v > 5);          // array_filter($arr, fn)
$arr->walk(fn(&$v) => $v *= 2);          // array_walk($arr, fn)
```

### 8.4 排序

```php
$arr = [3, 1, 4, 1, 5, 9];

$arr->sort();               // sort($arr)            → [1,1,3,4,5,9]
$arr->sortDesc();           // rsort($arr)           → [9,5,4,3,1,1]
$arr->keySort();            // ksort($arr)           → 按键排序
$arr->valueSort();          // asort($arr)           → 按值排序（保持键）
```

所有排序方法都会**修改原数组**。

### 8.5 集合运算

```php
$a = [1, 2, 3, 4, 5];
$b = [4, 5, 6, 7, 8];

$a->diff($b);               // array_diff($a, $b)   → [1,2,3]
$a->intersect($b);          // array_intersect(...)  → [4,5]
$a->merge($b);              // array_merge($a, $b)   → [1,2,3,4,5,4,5,6,7,8]
$a->unique();               // array_unique($a)      → [1,2,3,4,5]
$a->flip();                 // array_flip($a)        → {1:0, 2:1, 3:2, ...}
$a->reverse();              // array_reverse($a)     → [5,4,3,2,1]
$a->replace($b);            // array_replace($a, $b)
$a->values();               // array_values($a)      → 重索引
$a->combine($keys);         // array_combine($keys, $a)
$a->fillKeys($value);       // array_fill_keys($a, $value)
```

> `diff`、`intersect`、`merge`、`replace` 等方法支持**可变参数**：`$a->merge($b, $c, $d)` 可以一次合并多个数组。

### 8.6 提取与切片

```php
$arr = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5];

$arr->keys();               // array_keys($arr)         → ['a','b','c','d','e']
$arr->slice(1, 3);          // array_slice($arr, 1, 3) → ['b'=>2, 'c'=>3, 'd'=>4]
$arr->chunk(2);             // array_chunk($arr, 2)    → [[1,2],[3,4],[5]]
$arr->column('name');       // array_column($arr, 'name')
$arr->splice(1, 3, [6,7]);  // array_splice($arr, 1, 3, [6,7]) —— 修改原数组
$arr->rand(2);              // array_rand($arr, 2)

$arr->keyFirst();           // array_key_first($arr) → "a"
$arr->keyLast();            // array_key_last($arr)  → "e"
$arr->find(fn($v) => $v > 3);  // array_find($arr, fn)
```

### 8.7 字符串相关

```php
$arr = ["hello", "world"];

$arr->join(", ");           // implode(", ", $arr) → "hello, world"
$arr->replaceStr("hello", "hi");    // str_replace("hello", "hi", $arr)
$arr->iReplaceStr("HELLO", "hi");   // str_ireplace(...)
```

### 8.8 序列化

```php
$arr = ["name" => "John", "age" => 30];

$arr->serialize();          // serialize($arr)      → "a:2:{...}"
$arr->marshal();            // serialize($arr) —— 别名
$arr->jsonEncode();         // json_encode($arr)    → '{"name":"John","age":30}'
```

### 8.9 类型转换

```php
$arr = [1, 2, 3];

$arr->toInt();              // (int) 非空数组 → 1
$arr->toFloat();            // (float) 非空数组 → 1.0
$arr->toBool();             // (bool) 非空数组 → true
$arr->toString();           // → "Array"
```

### 8.10 常用数组方法速查

| 分类 | 方法 |
|------|------|
| 基本信息 | `count`, `isEmpty`, `isList`, `changeKeyCase` |
| 增删改查 | `push`, `pop`, `shift`, `unshift`, `set`, `get`, `del`, `clean`, `keyExists`, `contains`, `search` |
| 遍历聚合 | `sum`, `product`, `all`, `any`, `map`, `reduce`, `filter`, `walk` |
| 排序 | `sort`, `sortDesc`, `keySort`, `valueSort` |
| 集合运算 | `diff`, `diffAssoc`, `diffKey`, `intersect`, `intersectAssoc`, `merge`, `unique`, `flip`, `reverse`, `replace`, `values`, `combine`, `fillKeys` |
| 提取切片 | `keys`, `slice`, `chunk`, `column`, `splice`, `rand`, `keyFirst`, `keyLast`, `find` |
| 字符串 | `join`, `replaceStr`, `iReplaceStr`, `countValues`, `pad` |
| 序列化 | `serialize`, `marshal`, `jsonEncode` |
| 类型转换 | `toInt`, `toFloat`, `toBool`, `toString` |

---

## 9. Stream 流方法

Stream 类型表示文件句柄或网络连接。通过 `fopen()` 等函数获取。

### 9.1 读写

```php
$fp = fopen("test.txt", "w+");

$fp->write("hello world\n");      // fwrite($fp, "hello world\n") → 写入字节数
$fp->write("more data", 4);       // fwrite($fp, "more data", 4)  → 只写 4 字节

$fp->seek(0);                     // fseek($fp, 0)   → 回到开头
$content = $fp->read(1024);       // fread($fp, 1024)
$content = $fp->getContents();    // stream_get_contents($fp)

$char = $fp->getChar();           // fgetc($fp)      → 读取一个字符
$line = $fp->getLine();           // fgets($fp)      → 读取一行
$line = $fp->getLine(1024);       // fgets($fp, 1024)
$line = $fp->getRecord(1024, "\n"); // stream_get_line($fp, 1024, "\n")
```

### 9.2 元数据与状态

```php
$fp->tell();                // ftell($fp)           → 当前位置
$fp->eof();                 // feof($fp)            → 是否 EOF
$fp->stat();                // fstat($fp)           → 文件状态数组
$fp->getMetaData();         // stream_get_meta_data($fp)
$fp->isLocal();             // stream_is_local($fp)
$fp->isTTY();               // stream_isatty($fp)
```

### 9.3 控制操作

```php
$fp->truncate(0);           // ftruncate($fp, 0)    → 截断文件
$fp->sync();                // fsync($fp)           → 同步到磁盘
$fp->dataSync();            // fdatasync($fp)       → 同步数据
$fp->close();               // fclose($fp)          → 关闭

// 锁
$fp->lock(LOCK_EX);         // flock($fp, LOCK_EX)
$fp->lock(LOCK_SH);         // flock($fp, LOCK_SH)
$fp->lock(LOCK_UN);         // flock($fp, LOCK_UN)

// 缓冲设置
$fp->setBlocking(true);     // stream_set_blocking($fp, true)
$fp->setChunkSize(8192);    // stream_set_chunk_size($fp, 8192)
$fp->setReadBuffer(8192);   // stream_set_read_buffer($fp, 8192)
$fp->setWriteBuffer(8192);  // stream_set_write_buffer($fp, 8192)
$fp->setTimeout(30);        // stream_set_timeout($fp, 30)
$fp->supportsLock();        // stream_supports_lock($fp)
```

### 9.4 Socket 操作

```php
// 服务端
$server = stream_socket_server("tcp://0.0.0.0:8080");
$client = $server->accept();             // stream_socket_accept($server)
$client->accept(30);                     // 超时 30 秒

// 信息
$client->getSocketName(true);            // stream_socket_get_name —— 远程地址
$server->getSocketName(false);           // stream_socket_get_name —— 本地地址

// 数据
$client->sendTo("hello", 0, $addr);      // stream_socket_sendto(...)
$client->recvFrom(1024);                 // stream_socket_recvfrom(...)
$client->recvFrom(1024, 0, $addr);       // 带地址

// 控制
$client->enableCrypto(true);             // stream_socket_enable_crypto → 启用 TLS
$client->shutdown(STREAM_SHUT_RDWR);     // stream_socket_shutdown(...)

// 过滤器
$fp->appendFilter("string.toupper");     // stream_filter_append(...)
$fp->prependFilter("string.tolower");    // stream_filter_prepend(...)
```

### 9.5 流拷贝

`copy($dst, $length, $offset)` 对应 `stream_copy_to_stream()`。省略长度时从当前位置复制到文件末尾。第二个参数限制最多复制的字节数，第三个参数可指定源流偏移量。方法返回实际复制的字节数，底层函数返回 `false` 时抛出 `TypeError`。

```php
$src = fopen("php://memory", "w+b");
$dst = fopen("php://memory", "w+b");
fwrite($src, str_repeat("x", 5000));
rewind($src);
$bytes = $src->copy($dst, 4096);
echo $bytes; // 4096
fclose($src);
fclose($dst);
```

---

## 10. Big* 高精度类型方法

### 10.1 BigInt 方法

```php
$a = std::bigInt("12345678901234567890");

// 算术（均返回新 BigInt，原值不变）
$b = $a->add(1);        // $a + 1
$c = $a->sub(1);        // $a - 1
$d = $a->mul(2);        // $a * 2
$e = $a->div(10);       // $a / 10
$f = $a->mod(1000000);  // $a % 1000000
$g = $a->pow(3);        // $a ** 3

// 一元方法
$h = $a->neg();         // -$a
$i = $a->abs();         // abs($a)

// 特殊方法
$j = $a->gcd(15);       // gcd($a, 15)
$k = $a->divmod(3);     // 商和余数：返回 [$q, $r]
$l = $a->powmod(5, 97); // 模幂：($a ** 5) % 97
$m = $a->sqrt();        // 平方根（截断取整）

// 位运算方法
$n = $a->bitAnd(0xFF);   // 按位与：$a & 0xFF
$o = $a->bitOr(0xFF);    // 按位或：$a | 0xFF
$p = $a->bitXor(0xFF);   // 按位异或：$a ^ 0xFF
$q = $a->bitNot();       // 按位取反：~$a
$r = $a->testBit(3);         // 测试第 3 位是否为 1
$s = $a->popCount();         // 二进制中 1 的个数
$t = $a->bitShiftLeft(3);    // 左移：$a << 3
$u = $a->bitShiftRight(2);   // 右移：$a >> 2

// 比较
$cmp = $a->cmp(100);    // -1/0/1

// 类型转换
$a->toString();         // → "12345678901234567890"
$a->toInt();            // → int（可能截断）
$a->toFloat();          // → float（可能丢精度）
```

| 方法 | 参数 | 返回 | 说明 |
|------|------|------|------|
| `add($x)` | 1 | BigInt | 加法 |
| `sub($x)` | 1 | BigInt | 减法 |
| `mul($x)` | 1 | BigInt | 乘法 |
| `div($x)` | 1 | BigInt | 整数除法 |
| `mod($x)` | 1 | BigInt | 取模 |
| `pow($x)` | 1 | BigInt | 幂运算 |
| `neg()` | 0 | BigInt | 取负 |
| `abs()` | 0 | BigInt | 绝对值 |
| `gcd($x)` | 1 | BigInt | 最大公约数 |
| `divmod($x)` | 1 | Array | 商和余数 |
| `powmod($exp, $mod)` | 2 | BigInt | 模幂运算 |
| `sqrt()` | 0 | BigInt | 平方根（截断） |
| `bitAnd($x)` | 1 | BigInt | 按位与 |
| `bitOr($x)` | 1 | BigInt | 按位或 |
| `bitXor($x)` | 1 | BigInt | 按位异或 |
| `bitNot()` | 0 | BigInt | 按位取反 |
| `testBit($index)` | 1 | Int | 测试某位是否为 1 |
| `popCount()` | 0 | Int | 二进制 1 的个数 |
| `bitShiftLeft($n)` | 1 | BigInt | 左移 `$a << $n` |
| `bitShiftRight($n)` | 1 | BigInt | 右移 `$a >> $n` |
| `cmp($x)` | 1 | Int | 比较 |
| `toString()` | 0 | String | 转字符串 |
| `toInt()` | 0 | Int | 转整数 |
| `toFloat()` | 0 | Float | 转浮点 |

### 10.2 Decimal 方法

```php
$d = std::decimal("123.456");

$d->add(std::decimal("50.25"));   // 加法
$d->sub(std::decimal("50.25"));   // 减法
$d->mul(2);                       // 乘法
$d->div(3);                       // 除法
$d->mod(std::decimal("5.0"));     // 取模
$d->pow(2);                       // 幂运算：$d ** 2
$d->neg();                        // 取负
$d->abs();                        // 绝对值
$d->divmod(std::decimal("10"));   // 商和余数：返回 [$q, $r]
$d->powmod(3, std::decimal("100")); // 模幂：($d**3) % 100
$d->sqrt();                       // 平方根
$d->floor();                      // 向下取整
$d->ceil();                       // 向上取整
$d->round();                      // 四舍五入到整数
$d->round(2);                     // 保留 2 位小数
$d->cmp(std::decimal("100"));     // 比较
$d->toString();                   // → "123.456"
$d->toInt();                      // → 123
$d->toFloat();                    // → 123.456 (double)
```

### 10.3 BigFloat 方法

```php
$bf = std::bigFloat(3.14159265);

$bf->add(1.0);          // 加法
$bf->sub(1.0);          // 减法
$bf->mul(2.0);          // 乘法
$bf->div(2.0);          // 除法
$bf->neg();             // 取负
$bf->abs();             // 绝对值
$bf->cmp(3.0);          // 比较 → >0
$bf->toString();        // 转字符串
$bf->toInt();           // → 3
$bf->toFloat();         // → 3.14159265
```

数值方法和字符串变换返回新值。要保留运算结果，请将返回值赋给变量。

---

## 11. 方法链式调用

通用方法的返回值类型是编译时已知的，因此可以直接链式调用：

```php
// 字符串链式调用
$result = "  Hello World!  "
    ->trim()
    ->lower()
    ->substr(0, 5)
    ->upper();
echo $result;  // "HELLO"

// Int 链式调用
$result = 100
    ->add(50)     // 150
    ->mul(3)      // 450
    ->sub(100)    // 350
    ->toString();
echo $result;  // "350"

// BigInt 链式调用（不可变，返回新值）
$result = std::bigInt("100")
    ->add(std::bigInt(50))
    ->mul(std::bigInt(3))
    ->toString();
echo $result;  // "450"

// 跨类型链式调用
$sum = "123456789012345678901234567890"
    ->length();     // String.length() → Int
echo $sum;  // 30

// 链式调用 + 最终转换
$result = std::bigInt("99999999999999999999")
    ->add(std::bigInt(1))
    ->toString();
echo "100000000000000000000 = " . $result;
```

链式调用将上一步的返回值作为下一步的接收者。数组变异方法可能返回长度、被移除的元素或布尔值，流方法还可能改变读写位置。

---

## 12. 可变方法 vs 不可变方法

不同类型的通用方法在可变性上有不同行为：

### 12.1 可变方法（修改原值）

**Array** 的变异方法可能会**修改原数组**：

```php
$arr = [1, 2, 3];

$arr->push(4);      // 修改 $arr → [1,2,3,4]
$arr->pop();        // 修改 $arr → [1,2,3]
$arr->sort();       // 修改 $arr → [1,2,3]
$arr->set(0, 100);  // 修改 $arr → [100,2,3]
$arr->clean();      // 修改 $arr → []
```

### 12.2 不可变方法（返回新值）

下面的数值运算和字符串转换会返回新值，请用变量接收结果。需要原地修改字节时，请使用[缓冲区](BUFFER.md)。

**Int 和 Float**：

```php
$a = 100;
$b = $a->add(50);
echo $a;   // 100（原值不变）
echo $b;   // 150
```

**BigInt、Decimal、BigFloat** 的所有方法都**不修改原值**，返回新创建的对象：

```php
$a = std::bigInt(100);
$b = $a->add(50);   // $a 依然是 100，$b 是 150

$a = std::bigInt(100);
$a->add(50);        // 返回值被丢弃！$a 依然是 100
```

**String** 的所有方法，也都是返回新值，原有字符串不变：

```php
$s = "hello";
$upper = $s->upper();  // $s 依然是 "hello"，$upper 是 "HELLO"
```

### 12.3 可变方法汇总

| Handler 类型 | 影响类型 | 示例 |
|-------------|---------|------|
| `direct_method_mutate` | Array | `set`, `del`, `clean` |
| `php_fn_ref` | Array | `push`, `pop`, `shift`, `unshift`, `sort`, `sortDesc`, `keySort`, `valueSort`, `splice`, `walk` |

---

## 13. Var 类型的方法查找

当变量的类型为 `Var`（通用 PHP 类型）时，编译器会按以下优先级查找：

1. **内置关键词方法**（`to*` 系列，由 `KEYWORD_METHOD_MAP` 定义）
2. **关键词扩展方法**（`MethodsFor('*')`）
3. **Any 类型扩展方法**（`MethodsFor(Type::Any)`）
4. **动态调用**（退化为 ZendVM 方法调用）

对应的真实转换方法优先于默认转换，详见[关键词方法](https://github.com/swoole/typephp-docs/blob/master/zh-cn/keyword-method.md)。

若 `mixed` 中保存的是字符串，可用 `$x->toString()->length()` 明确选择字符串方法。

---

## 14. 类型扩展方法

TypePHP 使用类级 `MethodsFor` 声明类型扩展方法。Provider 的目标由根命名空间 `Type` 的类型符号指定，类中的 `public static` 方法会成为该类型的扩展方法。根命名空间 `Type` 与编译器内部的 `TypePHP\Type` 不同。

以下示例位于全局命名空间。如果代码位于其他命名空间，应写 `#[\MethodsFor(\Type::Int)]`，或者先执行 `use \MethodsFor; use \Type;`，再使用相同的短名称。Attribute、目标类型和 `ClassName::class` 均遵循 PHP 的标准名称解析规则，并支持 `use ... as ...` 别名。

### 14.1 Int 扩展

```php
#[MethodsFor(Type::Int)]
final class IntExtensions
{
    public static function isPrime(int $value): bool
    {
        if ($value < 2) return false;
        for ($i = 2; $i * $i <= $value; $i++) {
            if ($value % $i === 0) return false;
        }
        return true;
    }
}

$number->isPrime();
```

第一个参数是 receiver，方法调用提供的参数从第二个参数开始对应：

```php
#[MethodsFor(Type::Int)]
final class IntExtensions
{
    public static function between(int $value, int $min, int $max): bool
    {
        return $value >= $min && $value <= $max;
    }
}

var_dump($number->between(10, 100));
```

### 14.2 String 扩展

```php
#[MethodsFor(Type::String)]
final class StringExtensions
{
    public static function surround(
        string $value,
        string $left = '[',
        string $right = ']'
    ): string {
        return $left . $value . $right;
    }
}

echo 'hello'->surround();       // [hello]
echo 'hello'->surround('<', '>'); // <hello>
```

### 14.3 Array 扩展

```php
#[MethodsFor(Type::Array)]
final class ArrayExtensions
{
    public static function firstOrNull(array $items): mixed
    {
        return $items[0] ?? null;
    }
}

$first = $items->firstOrNull();
```

### 14.4 Stream 扩展

```php
#[MethodsFor(Type::Stream)]
final class StreamExtensions
{
    public static function readChunk(stream $stream, int $length): string
    {
        return fread($stream, $length);
    }
}

$chunk = $stream->readChunk(4096);
```

### 14.5 支持的 Provider 目标

```php
Type::Int
Type::Float
Type::Bool
Type::BigInt
Type::BigFloat
Type::Decimal

Type::String
Type::Array
Type::Object
Type::Stream
Type::Box
```

Provider 方法必须是 `public static`，第一个参数类型必须与 Provider 目标一致。private/protected 方法不会注册，可以作为内部 helper。方法名直接作为公开的扩展方法名，不进行命名风格转换。

### 14.6 返回类型与链式调用

扩展方法的返回类型参与后续类型推断：

```php
$result = $number
    ->between(10, 100) // bool
    ->toString();

$text = $items
    ->firstOrNull()
    ->toString()
    ->trim();
```

同一个目标类型和方法名只能注册一次，重复 Provider 会在编译期报错。

## 15. 关键词扩展方法

需要让方法适用于任意 receiver 时，Provider 目标使用 `'*'`，第一个参数声明为 `any`：

```php
#[MethodsFor('*')]
final class KeywordExtensions
{
    public static function inspect(
        mixed $value,
        string $label = 'value'
    ): mixed {
        echo $label, ': ';
        var_dump($value);
        return $value;
    }

    public static function typeName(mixed $value): string
    {
        return get_debug_type($value);
    }
}
```

关键词扩展可以用于不同类型：

```php
$number->inspect('number');
$array->inspect('array');
$object->inspect('object');

echo $value->typeName();
```

默认参数和可变参数遵循普通静态方法规则：

```php
#[MethodsFor('*')]
final class ComparisonExtensions
{
    public static function isOneOf(mixed $value, mixed ...$choices): bool
    {
        return in_array($value, $choices, true);
    }
}

$status->isOneOf('pending', 'running', 'finished');
```

`Type::Any` 只匹配静态类型为 `any` 的 receiver；`'*'` 才是适用于所有类型的关键词通配目标。内置关键词方法（例如 `toInt()`、`toString()` 和 `toObject()`）不能被扩展覆盖。Provider 的完整声明与校验规则见[扩展方法提供者](https://github.com/swoole/typephp-docs/blob/master/zh-cn/methods-for.md)。

## 16. 完整示例

### 16.1 字符串处理管道

```php
<?php
declare(strict_types=1);

function main(): void {
    $raw = "  <h1>Hello World!</h1>  \n";

    $processed = $raw
        ->trim()                        // 去头尾空白
        ->stripTags()                   // 去 HTML 标签
        ->lower()                       // 转小写
        ->upperWords();                 // 首字母大写

    echo "原始: " . $raw->jsonEncode() . "\n";
    echo "处理: " . $processed . "\n";
    echo "长度: " . $processed->length() . "\n";
    echo "是否为数字: " . (int)$processed->isNumeric() . "\n";
}
?>
```

### 16.2 数组数据处理

```php
<?php
declare(strict_types=1);

function main(): void {
    $data = [5, 2, 8, 1, 9, 3, 7];

    echo "原始: " . $data->join(", ") . "\n";

    // 排序
    $data->sort();
    echo "排序: " . $data->join(", ") . "\n";

    // 统计
    echo "数量: " . $data->count() . "\n";
    echo "求和: " . $data->sum() . "\n";
    echo "最小值: " . $data->get(0) . "\n";
    echo "最大值: " . $data->get($data->count() - 1) . "\n";
    echo "是否包含 5: " . (int)$data->contains(5) . "\n";

    // 过滤与映射
    $even = $data->filter(function($v) { return $v % 2 == 0; });
    echo "偶数: " . $even->values()->join(", ") . "\n";

    $doubled = $data->map(function($v) { return $v * 2; });
    echo "翻倍: " . $doubled->join(", ") . "\n";

    // 序列化
    echo "JSON: " . $data->jsonEncode() . "\n";
}
?>
```

### 16.3 高精度计算与链式调用

```php
<?php
declare(strict_types=1);

function main(): void {
    // 大整数阶乘（使用复合赋值，更简洁）
    $n = 50;
    $result = std::bigInt(1);
    for ($i = 2; $i <= $n; $i++) {
        $result *= $i;
    }
    $digits = strlen($result->toString());
    echo "{$n}! 有 {$digits} 位数字\n";

    // 方法链：BigInt 算术 + 转换
    $big = std::bigInt(1000);
    $val = $big->mul(3)->add(200)->sub(50)->div(10)->toString();
    echo "(1000 * 3 + 200 - 50) / 10 = {$val}\n";

    // Decimal 金融计算
    $price = std::decimal("19.99");
    $qty = 5;
    $taxRate = std::decimal("0.08");
    $total = $price * $qty * ($taxRate->add(std::decimal(1)));
    echo "总价: " . $total->toString() . "\n";

    // BigFloat 科学计算
    $pi = std::bigFloat("3.14159265358979323846");
    $area = $pi * 100;
    echo "圆面积: " . $area->toString() . "\n";
    echo "取整: " . $area->toInt() . "\n";
}
?>
```

### 16.4 文件处理

需要用 `false` 判断文件结束时，直接调用 `fgets()`。流的 `getLine()` 遇到该结果会抛出 `TypeError`。

```php
<?php
declare(strict_types=1);

function main(): void {
    // 写入文件
    $fp = fopen("php://temp", "w+");
    $fp->write("Line 1\n");
    $fp->write("Line 2\n");
    $fp->write("Line 3\n");

    // 回到开头并读取
    $fp->seek(0);
    while (($line = fgets($fp)) !== false) {
        $text = trim($line);
        echo $text, " (长度: ", strlen($text), ")\n";
    }

    $fp->close();
}
?>
```

## 进一步阅读

- [高精度类型](HIGH_PRECISION_TYPES.md)和[原生类型](NATIVE_TYPES.md)
- [通用方法实现](../../src/Parser/UniversalMethodCall.php)与[内置方法测试](../../tests/compiler/universal_method/)
- [字符串](../../tests/compiler/string_method/)、[数组](../../tests/compiler/array_method/)、[流](../../tests/compiler/stream_method/)、[BigInt](../../tests/compiler/bigint/) 和 [Decimal](../../tests/compiler/decimal/) 用例
