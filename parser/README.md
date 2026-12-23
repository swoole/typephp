# TypePHP 解析器

`upstream/` 是 [nikic/PHP-Parser](https://github.com/nikic/PHP-Parser) 的原始镜像，包含 `lib/`、`grammar/` 和 BSD 许可证。首次导入见 `070cb6eb`。当前标签与完整提交号记录在 [UPSTREAM_VERSION](UPSTREAM_VERSION)。语法讨论见 [RFC 审查稿](RFC_REVIEW.md)。

## 使用

根项目通过 Composer PSR-4 将 `PhpParser\` 映射到 `parser/upstream/lib/PhpParser`，以精确的 `replace` 版本满足测试工具对同一库的依赖。普通开发和发行构建直接使用仓库中的解析表，无需安装语法生成器。

已有检出如果仍在使用旧的锁文件，执行一次 `composer update nikic/php-parser`，清除原来的依赖并更新自动加载器。仓库忽略 `composer.lock`。新检出按正常流程执行 `composer install`。

`project.yml` 从镜像编译两个 Visitor 基类文件，`project-release.yml` 将运行库嵌入发行版。发行包同时提供 `licenses/php-parser/LICENSE`。语法文件、同步工具和实验代码无需进入发行版。

## 同步上游

在外部检出 PHP-Parser，核对目标发布标签和提交号。以下命令从编译器仓库根目录执行。

```sh
git -C /path/to/PHP-Parser fetch --tags
parser/tools/sync.sh /path/to/PHP-Parser v5.10.0
composer update nikic/php-parser
git diff --stat -- parser/upstream parser/UPSTREAM_VERSION composer.json src/Build/AstCache.php
```

1. 同步工具读取指定标签对应的 Git 对象，包含发行压缩包中会被 `export-ignore` 排除的语法文件。私有临时索引让上游工作树保持不变。镜像已与目标一致时可以重复执行，包括首次同步还未提交的情况。替换镜像前，工具检查工作区和暂存区，遇到本地改动就会停止。
2. 工具同时更新 `UPSTREAM_VERSION`、`composer.json` 的 `replace` 和 `AstCache::PARSER_VERSION`。随后用 Composer 刷新本地锁文件和自动加载元数据。检查许可证、PHP 版本要求、词法兼容层、节点接口和解析器生成工具版本。
3. 建议将 `parser/upstream/` 与 `parser/UPSTREAM_VERSION` 单独提交，保留干净的上游历史。`UPSTREAM_VERSION` 文件名不能与 `upstream` 目录仅在大小写上不同，否则 Windows/macOS 大小写不敏感文件系统及发行 zip 会冲突。接入修改另行提交。本地语法改变 AST 结构时还需提升 `AstCache::SCHEMA_VERSION`。源码指纹随之失效。
4. 验证 Composer 自动加载、`CompilerProjectConfigurationTest`、`AstCacheTest`、`TestCoverageAnalyzerTest` 和自举发行版。检查 PHP 8.4、8.5 以及没有源码目录的发行环境。

## 扩展边界

保留上游的 `PhpParser\ParserFactory` 供 PHP stub 和工具使用。TypePHP 编译入口使用 `TypePhp\Syntax\ParserFactory`。词法扩展、附加产生式和 AST 节点都在镜像以外。普通 PHP 标识符如 `async($x)` 和 `$object->await()` 继续按原语法解析。

同步上游或修改语法后，在仓库根目录重新生成方言解析表并检查冲突和源码位置。

```sh
composer install --working-dir=parser/tools
php parser/tools/rebuild.php
php vendor/bin/phpunit phpunit/src/AsyncSyntaxTest.php
```

生成器读取上游的 PHP 8 语法和模板，结合 `grammar/typephp.y` 生成 `src/GeneratedParser.php`。提交生成结果，避免用户构建时依赖 PHP-Yacc。上游的插入位置变化时生成器会报错，需检查 `tools/rebuild.php`。

## 异步调用初版

```php
$direct = fetch(1);
$a = async fetch(2);
$b = async $service->fetch(3);
$copy = $a;
$c = async { return fetch(4); };
async { logEvent(); }
await $a, $b, $c;
await $copy;
```

- `bin/dump-ast.php` 可以查看 `Expr_Async` 和 `Stmt_Await`。编译时，`AsyncLowering` 将调用改写为任务闭包和启动时求值的参数列表，将等待改写为逐个赋值。调用方按顺序求值一次接收者、动态名称和参数。
- `Expr_AsyncBlock` 表示异步代码块。独立语句在右花括号结束，赋值表达式仍需分号。编译器将块放进无参闭包，按值捕获外层变量，沿用普通闭包的作用域和返回规则。
- 直接调用按函数签名推断类型。异步接收变量始终为 `var`，任务完成后仍持有 Promise，执行 `await` 才替换为实际值。普通赋值共享同一个 Promise。
- 编译器检测到任意异步接口后，加入 `native/async_runtime.inc` 和 `native/async/` 下实际使用的组件。每个组件只编译一份。目标程序自动声明一次 `swoole` 依赖。
- [异步程序](../docs/zh-cn/ASYNC.md)仅支持 Embed SAPI 的 `bin` 模式。程序在协程中运行 `main()`，由入口统一调用一次 `Swoole\Event::wait()`。
- 任务内应自行捕获异常。未捕获的任务异常会结束整个进程。参数使用值传递，避免依赖引用写回，编译器会拒绝能静态识别的引用参数。动态调用的签名在编译期可能不可知。
- `std::chan()`、`std::latch()` 和 `std::socket()` 复用静态调用语法，编译时分别改写为通道、倒计数同步器和套接字的工厂调用。

[Std 泛型](../docs/zh-cn/GENERICS.md)使用独立的 `GenericType` 和 `Expr_GenericCall` 节点。编译入口将泛型声明转换为内部元数据，使库 stub 在保留参数、属性、返回值和回调签名的同时兼容 PHP 解析器。
