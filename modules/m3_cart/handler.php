<?php

require_once __DIR__ . '/../../src/http.php';
require_once __DIR__ . '/../../src/db.php';

if (!isset($_SESSION['user_id'])) {
    send_error(401, 'AUTH_REQUIRED');
}

$user_id = $_SESSION['user_id'];
$pdo = db();
$method = http_method();
$uri = $_SERVER['REQUEST_URI'];
$path = parse_url($uri, PHP_URL_PATH);

$id = null;
if (preg_match('#/api/cart/(\d+)#', $path, $matches)) {
    $id = (int)$matches[1];
}

function get_cart_item($pdo, $id, $user_id) {
    $stmt = $pdo->prepare("
        SELECT c.id, c.product_id, c.qty, p.price AS unit_price, (c.qty * p.price) AS subtotal
        FROM cart_items c
        JOIN products p ON c.product_id = p.id
        WHERE c.id = ? AND c.user_id = ?
    ");
    $stmt->execute([$id, $user_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($method === 'GET' && $id === null) {
    $stmt = $pdo->prepare("
        SELECT c.id, c.product_id, c.qty, p.price AS unit_price, (c.qty * p.price) AS subtotal
        FROM cart_items c
        JOIN products p ON c.product_id = p.id
        WHERE c.user_id = ?
    ");
    $stmt->execute([$user_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $total = 0;
    foreach ($items as &$item) {
        $item['id'] = (int)$item['id'];
        $item['product_id'] = (int)$item['product_id'];
        $item['qty'] = (int)$item['qty'];
        $item['unit_price'] = (float)$item['unit_price'];
        $item['subtotal'] = (float)$item['subtotal'];
        $total += $item['subtotal'];
    }
    
    send_json(200, ['data' => $items, 'total' => (float)$total]);
}

elseif ($method === 'POST' && $id === null) {
    $data = json_body();
    $product_id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    $qty = isset($data['qty']) ? (int)$data['qty'] : 1;

    if ($qty < 1) {
        send_error(422, 'VALIDATION', ['fields' => ['qty' => 'must be >= 1']]);
    }

    $stmt = $pdo->prepare("SELECT id FROM products WHERE id = ?");
    $stmt->execute([$product_id]);
    if (!$stmt->fetch()) {
        send_error(404, 'PRODUCT_NOT_FOUND');
    }

    $stmt = $pdo->prepare("SELECT id, qty FROM cart_items WHERE user_id = ? AND product_id = ?");
    $stmt->execute([$user_id, $product_id]);
    $existing = $stmt->fetch();

    if ($existing) {
        $newQty = $existing['qty'] + $qty;
        $stmt = $pdo->prepare("UPDATE cart_items SET qty = ? WHERE id = ?");
        $stmt->execute([$newQty, $existing['id']]);
        $cartItemId = $existing['id'];
    } else {
        $cartItemId = db_insert_and_get_id($pdo, 'cart_items', [
            'user_id' => $user_id,
            'product_id' => $product_id,
            'qty' => $qty
        ]);
    }

    $item = get_cart_item($pdo, $cartItemId, $user_id);
    send_json(201, $item);
}

elseif ($method === 'PATCH' && $id !== null) {
    $data = json_body();
    $qty = isset($data['qty']) ? (int)$data['qty'] : 0;

    if ($qty < 1) {
        send_error(422, 'VALIDATION', ['fields' => ['qty' => 'must be >= 1']]);
    }

    $item = get_cart_item($pdo, $id, $user_id);
    if (!$item) {
        send_error(404, 'NOT_FOUND');
    }

    $stmt = $pdo->prepare("UPDATE cart_items SET qty = ? WHERE id = ? AND user_id = ?");
    $stmt->execute([$qty, $id, $user_id]);

    $updatedItem = get_cart_item($pdo, $id, $user_id);
    send_json(200, $updatedItem);
}

elseif ($method === 'DELETE' && $id !== null) {
    $item = get_cart_item($pdo, $id, $user_id);
    if (!$item) {
        send_error(404, 'NOT_FOUND');
    }

    $stmt = $pdo->prepare("DELETE FROM cart_items WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $user_id]);

    send_json(200, ['deleted' => true]);
}

else {
    send_error(405, 'METHOD_NOT_ALLOWED');
}
