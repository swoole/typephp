<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/storefront.php';

$sections = ['all' => '全部商品', 'books' => '技术图书', 'desk' => '桌面装备', 'digital' => '数字内容'];
$sorts = ['featured' => '推荐排序', 'low' => '价格从低到高', 'high' => '价格从高到低'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : '';
$section = isset($sections[$section]) ? $section : 'all';
$sort = isset($sorts[$sort]) ? $sort : 'featured';
$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$counts = array_fill_keys(array_keys($sections), 0);
$products = [];
foreach (shop_products() as $product) {
    $text = $product['name'] . ' ' . $product['sku'] . ' ' . $product['description'];
    if ($query !== '' && stripos($text, $query) === false) {
        continue;
    }
    $category = shop_section($product);
    $counts['all']++;
    $counts[$category]++;
    if ($section === 'all' || $section === $category) {
        $products[] = $product;
    }
}
if ($sort !== 'featured') {
    usort($products, static function ($a, $b) use ($sort) {
        return ($a['price'] <=> $b['price']) * ($sort === 'low' ? 1 : -1);
    });
}
$rules = promo_rules();
$cart = shop_cart();
shop_header('商品列表');
?>
<section class="hero">
  <div>
    <span class="eyebrow">TYPEPHP / STORE</span>
    <h1>开发者选物</h1>
    <p>技术图书、桌面装备与数字课程</p>
  </div>
  <div class="offers">
    <?php foreach ($rules['thresholds'] as $rule): ?>
      <strong>满 <?= (int)$rule['min'] ?> 减 <?= (int)$rule['off'] ?></strong>
    <?php endforeach; ?>
    <span>折后满 ¥<?= (int)$rules['free_shipping_amount'] ?> 包邮 · 数字商品免运费</span>
  </div>
</section>

<div class="toolbar">
  <nav class="chips" aria-label="商品分类">
    <?php foreach ($sections as $id => $label): ?>
      <a class="chip <?= $section === $id ? 'on' : '' ?>"
         <?= $section === $id ? 'aria-current="page"' : '' ?>
         href="?<?= e(http_build_query(['section' => $id, 'q' => $query, 'sort' => $sort])) ?>">
        <?= e($label) ?> <?= $counts[$id] ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <form method="get" class="search" role="search">
    <input type="hidden" name="section" value="<?= e($section) ?>">
    <input type="search" name="q" aria-label="搜索商品" placeholder="搜索商品或 SKU" value="<?= e($query) ?>">
    <select name="sort" aria-label="商品排序">
      <?php foreach ($sorts as $id => $label): ?>
        <option value="<?= e($id) ?>" <?= $sort === $id ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn">查询</button>
  </form>
</div>
<?php if ($products === []): ?>
  <section class="empty">
    <h2>没有找到匹配的商品</h2>
    <p>试试其他关键词，或切换商品分类。</p>
    <a href="index.php" class="btn">查看全部商品</a>
  </section>
<?php else: ?>
  <div class="grid">
  <?php foreach ($products as $product):
      $sku = $product['sku'];
      $qty = (int)($cart[$sku] ?? 0);
      $available = (int)$product['stock'] - $qty;
  ?>
    <article class="card">
      <div class="visual <?= shop_section($product) ?>">
        <?php shop_product_art($sku); ?>
        <?php if ($qty > 0): ?><span>已选 <?= $qty ?> 件</span><?php endif; ?>
      </div>
      <div class="details">
        <span class="note"><?= e($sku) ?> · <?= $product['digital'] ? '可下载' : '库存 ' . (int)$product['stock'] ?></span>
        <h3><?= e($product['name']) ?></h3>
        <div class="desc"><?= e($product['description']) ?></div>
        <div class="buy">
          <strong>¥<?= money((float)$product['price']) ?></strong>
          <?php if ($available > 0): ?>
            <a class="btn" aria-label="加入购物车 <?= e($product['name']) ?>" href="cart.php?action=add&amp;sku=<?= e($sku) ?>">加入购物车</a>
          <?php else: ?>
            <span class="note">库存不足</span>
          <?php endif; ?>
        </div>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php shop_footer(); ?>
