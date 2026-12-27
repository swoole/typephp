<?php

/**
 * 公共引导：会话、SQLite、购物车、视图助手。
 *
 * 这个文件是「非编译代码」—— 随 embedded-files 内嵌进 shop_fpm，由各页面 require。
 * 会话、数据库、HTML 都放在这里；AOT 编译的只有 src/ 下的价格计算与商品数据。
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// 缓冲输出：这样 header()/redirect 不会被之前的告警或空白打断。
ob_start();

// ---------------------------------------------------------------- 数据库

function shop_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $path = getenv('SHOP_DB');
    if ($path === false || $path === '') {
        // __DIR__ 指向构建时的 lib/ 目录，数据库固定落在项目根的 var/ 下，
        // 不放进 docroot（getcwd() 在请求里是脚本目录，不能用来定位数据）。
        $path = dirname(__DIR__) . '/var/shop.db';
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("无法创建数据库目录: {$dir}");
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 3000');
    $pdo->exec('PRAGMA journal_mode = WAL');

    shop_migrate($pdo);

    return $pdo;
}

function shop_migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS products (
        sku         TEXT PRIMARY KEY,
        name        TEXT NOT NULL,
        price       REAL NOT NULL,
        digital     INTEGER NOT NULL DEFAULT 0,
        stock       INTEGER NOT NULL DEFAULT 0,
        description TEXT NOT NULL DEFAULT \'\'
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS orders (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at         TEXT NOT NULL,
        customer           TEXT NOT NULL,
        card_last4         TEXT NOT NULL,
        level              TEXT NOT NULL,
        coupon             TEXT,
        subtotal           REAL NOT NULL,
        member_discount    REAL NOT NULL,
        threshold_discount REAL NOT NULL,
        coupon_discount    REAL NOT NULL,
        shipping           REAL NOT NULL,
        total              REAL NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS order_items (
        id       INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL,
        sku      TEXT NOT NULL,
        name     TEXT NOT NULL,
        price    REAL NOT NULL,
        qty      INTEGER NOT NULL,
        amount   REAL NOT NULL
    )');

    // 商品以 AOT 编译的 shop_catalog() 为准，按 SKU 同步变化的字段，
    // 改了 catalog.php 重新构建即可生效，不用手动清库。
    $upsert = $pdo->prepare(
        'INSERT INTO products (sku, name, price, digital, stock, description) VALUES (?, ?, ?, ?, ?, ?)
         ON CONFLICT(sku) DO UPDATE SET
             name = excluded.name,
             price = excluded.price,
             digital = excluded.digital,
             stock = excluded.stock,
             description = excluded.description
         WHERE products.name <> excluded.name OR products.price <> excluded.price
            OR products.digital <> excluded.digital OR products.stock <> excluded.stock
            OR products.description <> excluded.description'
    );
    foreach (shop_catalog() as $product) {
        $upsert->execute([
            $product['sku'],
            $product['name'],
            $product['price'],
            $product['digital'],
            $product['stock'],
            $product['desc'],
        ]);
    }
}

function shop_products(): array
{
    return shop_db()->query('SELECT * FROM products ORDER BY sku')->fetchAll();
}

function shop_product(string $sku): ?array
{
    $stmt = shop_db()->prepare('SELECT * FROM products WHERE sku = ?');
    $stmt->execute([$sku]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

// ---------------------------------------------------------------- 购物车（会话）

function shop_cart(): array
{
    $cart = $_SESSION['cart'] ?? null;

    return is_array($cart) ? $cart : [];
}

function shop_cart_add(string $sku, int $qty = 1): void
{
    $current = shop_cart()[$sku] ?? 0;
    shop_cart_set($sku, $current + min(9999, max(1, $qty)));
}

function shop_cart_set(string $sku, int $qty): void
{
    $cart = shop_cart();
    if ($qty <= 0) {
        unset($cart[$sku]);
    } else {
        $product = shop_product($sku);
        if ($product === null || (int)$product['stock'] < 1) {
            $_SESSION['cart_notice'] = '商品暂时不可用，请重新选择。';
            return;
        }
        $cart[$sku] = min($qty, (int)$product['stock']);
        if ($cart[$sku] < $qty) {
            $_SESSION['cart_notice'] = $product['name'] . ' 数量已调整至库存上限 ' . $cart[$sku] . ' 件。';
        }
    }
    $_SESSION['cart'] = $cart;
}

function shop_cart_remove(string $sku): void
{
    $cart = shop_cart();
    unset($cart[$sku]);
    $_SESSION['cart'] = $cart;
}

function shop_cart_clear(): void
{
    $_SESSION['cart'] = [];
}

function shop_cart_count(): int
{
    return (int)array_sum(shop_cart());
}

/** 把会话里的购物车拼成 shop_pricing() 需要的行。 */
function shop_cart_lines(): array
{
    $lines = [];
    foreach (shop_cart() as $sku => $qty) {
        $product = shop_product((string)$sku);
        if ($product === null) {
            continue;
        }
        $lines[] = [
            'sku' => $product['sku'],
            'name' => $product['name'],
            'price' => (float)$product['price'],
            'qty' => (int)$qty,
            'digital' => (int)$product['digital'],
        ];
    }

    return $lines;
}

// ---------------------------------------------------------------- 会员等级与优惠券

function shop_level(): string
{
    return (string)($_SESSION['level'] ?? 'guest');
}

function shop_coupon(): ?string
{
    $coupon = $_SESSION['coupon'] ?? null;

    return ($coupon === null || $coupon === '') ? null : (string)$coupon;
}

/** 当前购物车的完整报价（由 AOT 编译的 shop_pricing() 计算）。 */
function shop_quote(): array
{
    return shop_pricing(shop_cart_lines(), [
        'level' => shop_level(),
        'coupon' => shop_coupon(),
        'shipping' => shop_shipping_fee(),
    ]);
}

// ---------------------------------------------------------------- 视图助手

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money(float $value): string
{
    return number_format($value, 2);
}

function shop_redirect(string $url): void
{
    header('Location: ' . $url, true, 302);
    exit;
}

function shop_header(string $title): void
{
    $count = shop_cart_count();
    $level = shop_level();
    $coupon = shop_coupon();
    header('Content-Type: text/html; charset=utf-8');
    // 明确声明不要嗅探内容类型，避免浏览器把 HTML 当别的类型处理。
    header('X-Content-Type-Options: nosniff');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · TypePHP 迷你商城</title>
<style>
  :root { color-scheme: light; --ink: #172e32; --green: #126a53; --line: #dce4e0; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 15px/1.6 system-ui, "PingFang SC", "Microsoft YaHei", sans-serif; color: var(--ink); background: #f6f8f5; }
  a { color: var(--green); }
  header { border-bottom: 1px solid var(--line); background: white; }
  .bar, main, footer { margin: auto; width: min(1160px, 92%); }
  .bar, .row, .chips, .search, .buy, .toolbar, .hero { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
  .bar { padding: 18px 0; gap: 24px; }
  .bar a { text-decoration: none; color: var(--ink); }
  .bar a:hover { color: var(--green); }
  .brand { font-size: 19px; font-weight: 800; margin-right: 12px; }
  .brand::before { content: "T"; display: inline-block; text-align: center; width: 31px; margin-right: 8px; border-radius: 9px; background: var(--green); color: #dcffb2; }
  .meta { margin-left: auto; font-size: 13px; }
  main { margin: 28px auto 54px; }
  footer { padding: 18px 0; border-top: 1px solid var(--line); }
  h1, h2, h3, p { margin: 0 0 12px; }
  h1 { font-size: 27px; }
  h2 { font-size: 18px; margin-top: 22px; }
  .hero { justify-content: space-between; padding: 30px 36px; color: white; border-radius: 18px; background: #123f38; }
  .eyebrow { color: #c6f699; font-size: 11px; letter-spacing: .2em; font-weight: 700; }
  .hero h1 { font-size: clamp(28px, 4vw, 42px); margin: 4px 0; line-height: 1.3; }
  .hero p, .offers span { color: #d2e8db; margin: 0; }
  .offers strong { background: #d4f7a1; padding: 7px 13px; border-radius: 6px; color: #193d28; font-size: 17px; display: inline-block; }
  .offers span { margin-top: 9px; display: block; font-size: 13px; }
  .toolbar, .buy { justify-content: space-between; }
  .toolbar { margin: 23px 0 18px; }
  .grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 18px; }
  .empty, .card, .stack, table { background: white; border: 1px solid var(--line); border-radius: 14px; }
  .empty { padding: 42px 12px; text-align: center; }
  .card { overflow: hidden; }
  .visual { background: #e5ecf0; position: relative; }
  .visual.books { background: #f7e9d6; }
  .visual.digital { background: #d5ebe1; }
  .visual span { position: absolute; top: 9px; left: 9px; padding: 3px 7px; background: white; border-radius: 6px; font-size: 12px; }
  .product-art { display: block; width: 100%; height: 160px; }
  .details { padding: 16px; }
  .card h3 { margin: 2px 0; font-size: 18px; }
  .desc, .note, footer { font-size: 13px; color: #56686d; }
  .buy { margin-top: 18px; }
  .buy strong, .total { font-size: 21px; color: var(--green); font-variant-numeric: tabular-nums; }
  .btn, .chip, input, select { border: 1px solid var(--line); border-radius: 8px; padding: 8px 11px; font: inherit; font-size: 14px; color: inherit; background: white; }
  .search input { width: 175px; }
  .btn, .chip { cursor: pointer; display: inline-block; text-decoration: none; }
  .btn, .chip.on { background: var(--green); color: white; border-color: var(--green); }
  .btn:hover, .chip:hover { background: #144639; color: white; }
  .btn.ghost { background: #e7efeb; color: #24463e; border-color: transparent; }
  .btn.danger { background: #faedeb; color: #973424; border-color: transparent; }
  .chip { border-radius: 30px; font-size: 13px; }
  table { width: 100%; border-spacing: 0; overflow: hidden; font-variant-numeric: tabular-nums; }
  th, td { padding: 10px 14px; border-bottom: 1px solid #edf1ef; text-align: left; }
  th, tfoot td { background: #edf3ef; font-weight: 600; }
  .num { text-align: right; }
  .flash { padding: 12px 16px; margin: 14px 0; background: #fff0da; border-radius: 8px; }
  .ok { background: #e2f4d9; color: #23553c; }
  .stack { padding: 20px; }
  .stack label { display: block; margin: 10px 0 4px; }
  .stack input { width: 100%; }
  @media (max-width: 1080px) { .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
  @media (max-width: 820px) {
    .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .hero { gap: 22px; padding: 24px; }
    .bar { gap: 14px; }
    .meta { display: none; }
    .search { width: 100%; gap: 6px; }
    .search input { flex: 1; width: 0; min-width: 78px; }
    .brand { width: 100%; }
    table { display: block; overflow-x: auto; }
    th, td { padding: 8px; min-width: 68px; }
    td:first-child { min-width: 120px; }
  }
  @media (max-width: 580px) {
    .grid { grid-template-columns: 1fr; }
    .toolbar nav { display: grid; grid-template-columns: 1fr 1fr; width: 100%; text-align: center; }
    .chip { padding: 7px 9px; }
    .offers strong { font-size: 15px; }
    .hero { padding: 20px; }
    .hero p { font-size: 14px; }
  }
</style>
</head>
<body>
<header>
<div class="bar">
  <a class="brand" href="index.php">TypePHP 迷你商城</a>
  <a href="index.php">商品</a>
  <a href="cart.php">购物车 (<?= $count ?>)</a>
  <a href="checkout.php">结算</a>
  <a href="order.php">订单</a>
  <span class="meta">
    会员 <b><?= e(['guest' => '普通', 'silver' => '银卡', 'gold' => '金卡'][$level] ?? $level) ?></b>
    <?php if ($coupon !== null): ?>· 券 <b><?= e($coupon) ?></b><?php endif; ?>
  </span>
</div>
</header>
<main>
    <?php
}

function shop_footer(): void
{
    ?>
</main>
<footer>TypePHP 迷你商城 · PHP-FPM 演示项目 · 所有订单均为模拟交易</footer>
</body>
</html>
    <?php
}
