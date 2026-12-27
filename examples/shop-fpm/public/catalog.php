<?php
header('Content-Type: application/json; charset=utf-8');
$product = shop_catalog()[0];
echo json_encode([
    'sku' => $product['sku'],
    'price' => $product['price'],
], JSON_THROW_ON_ERROR), "\n";
