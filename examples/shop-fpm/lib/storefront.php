<?php

// 分类取自商品属性和 SKU，不改变报价引擎的输入格式。
function shop_section(array $product): string
{
    if ($product['digital']) {
        return 'digital';
    }

    return str_starts_with($product['sku'], 'BK-') ? 'books' : 'desk';
}

function shop_product_art(string $sku): void
{
    $color = match ($sku) {
        'BK-1001' => '#146c58',
        'BK-1002' => '#3b4a91',
        'DL-9002' => '#9a4732',
        default => '#243a46',
    };
    ?>
    <svg class="product-art" viewBox="0 0 260 158" aria-hidden="true" fill="none">
      <ellipse cx="130" cy="138" rx="76" ry="7" fill="#152b2b" opacity=".09"/>
      <?php if ($sku === 'KB-2001'): ?>
        <g transform="rotate(-10 130 80) skewX(-3)">
          <rect x="32" y="38" width="204" height="91" rx="9" fill="#2c4546"/>
          <rect x="32" y="31" width="204" height="91" rx="9" fill="#577270"/>
          <?php for ($row = 0; $row < 5; $row++): ?>
            <?php for ($key = 0; $key < 12; $key++): ?>
              <?php if ($row === 4 && $key > 2 && $key < 9) continue; ?>
              <rect x="<?= 39 + 16 * $key ?>" y="<?= 39 + 15 * $row ?>" width="<?= $row === 4 && $key === 2 ? 110 : 14 ?>"
                    height="12" rx="2" fill="<?= ($key === 0 && $row === 0) || ($key === 11 && $row === 2) ? '#ffab70' : ($row === 4 ? '#b7cfcb' : '#f9f6e9') ?>"/>
            <?php endfor; ?>
          <?php endfor; ?>
        </g>
      <?php elseif ($sku === 'MS-3001'): ?>
        <g transform="rotate(28 130 80)">
          <rect x="88" y="17" width="88" height="126" rx="43" fill="#223441"/>
          <rect x="85" y="14" width="80" height="122" rx="40" fill="#4c6476"/>
          <path d="M125 14v57M86 70q38-14 78 0" stroke="#213745" stroke-width="2"/>
          <rect x="119" y="31" width="12" height="27" rx="6" fill="#fdad71"/>
        </g>
      <?php elseif ($sku === 'AC-4001'): ?>
        <g transform="rotate(-20 130 80)">
          <path d="M62 58v28a65 42 0 1 0 65-42 49 34 0 1 0 48 38V57" stroke="#334955" stroke-width="11"/>
          <?php foreach ([62,175] as $x): ?>
            <rect x="<?= $x-7 ?>" y="21" width="14" height="20" rx="3" fill="#96a9b1"/>
            <rect x="<?= $x-11 ?>" y="34" width="22" height="30" rx="5" fill="#142e36"/>
            <rect x="<?= $x-11 ?>" y="53" width="22" height="4" fill="#6fdfbd"/>
          <?php endforeach; ?>
        </g>
      <?php elseif ($sku === 'DL-9001'): ?>
        <g transform="rotate(-7 130 80)">
          <rect x="51" y="27" width="158" height="108" rx="11" fill="#235651"/>
          <rect x="51" y="21" width="158" height="108" rx="11" fill="#117669"/>
          <circle cx="130" cy="71" r="27" fill="#effce7"/>
          <path d="M124 59l19 12-19 12z" fill="#106b5c"/>
          <path d="M66 114h128" stroke="#8bc4b6" stroke-width="3"/>
          <path d="M66 114h59" stroke="#ffe79d" stroke-width="3"/>
        </g>
      <?php elseif ($sku === 'ST-5001'): ?>
        <g transform="rotate(9 130 80)">
          <path d="M83 35h99l-41 82h50v12H67l43-83H83z" fill="#4d6a62"/>
          <path d="M45 26h171l-14 59H31z" fill="#93aca5"/>
          <path d="M51 27h165l-13 51H38z" fill="#dce6e2"/>
          <path d="M76 54h105" stroke="#91aba3" stroke-width="6" stroke-linecap="round"/>
        </g>
      <?php else: ?>
        <g transform="rotate(-12 130 79)">
          <rect x="85" y="22" width="93" height="119" rx="4" fill="#23333a"/>
          <rect x="86" y="17" width="91" height="120" rx="4" fill="#fff9e8"/>
          <rect x="82" y="13" width="94" height="118" rx="4" fill="<?= $color ?>"/>
          <path d="M91 13v118" stroke="#fff" opacity=".25"/>
          <text x="100" y="47" fill="white" font-size="15" font-family="sans-serif" font-weight="700"><?= match ($sku) {
              'BK-1001' => 'TypePHP', 'BK-1002' => 'PHP', default => 'Swoole',
          } ?></text>
          <path d="M100 58h43" stroke="#fff" stroke-width="2"/>
          <path d="M105 96l30-16 30 16-30 16z" stroke="#c7ffb7" stroke-width="3"/>
          <path d="M105 104l30 16 30-16" stroke="#fff" stroke-width="2"/>
        </g>
      <?php endif; ?>
    </svg>
    <?php
}
