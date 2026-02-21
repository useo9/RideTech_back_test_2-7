<?php
declare(strict_types=1);
require __DIR__.'/../common/security.php';
require __DIR__.'/../common/db.php';
ensure_session();

$pdo = pdo(); 

/**
 * 下の TODO を埋めて、正常動作させてください。
 */

// ---------- STEP 0: メソッド制御 ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  exit('Method Not Allowed');
}

// ---------- STEP 1: CSRF チェック（TODO） ----------
// ヒント: security.php の verify_csrf() を使う
// if ( ... ) { http_response_code(400); exit('Bad Request (CSRF)'); }

if (!verify_csrf($_POST['csrf_token'] ?? '')) {
  http_response_code(400);
  exit('Bad Request (CSRF)');
}

// ---------- STEP 2: 入力取得とバリデーション（TODO） ----------
$errors = [];
$user_id = (string)($_POST['user_id'] ?? '');
$qtyPost = $_POST['qty'] ?? [];
$qtys    = is_array($qtyPost) ? $qtyPost : [];

$selected = [];



// 2-1) users テーブルに user_id が存在するか確認（PDOでSELECT）
$stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
$stmt->execute([$user_id]);
if ($stmt->fetchColumn() == 0) {
    $errors[] = 'ユーザーが存在しません';
}


// 2-2) 数量の検証：整数・0〜99のみ許可、1つ以上が1以上であること
$selected = []; // [ product_id(int) => qty(int) ]

foreach ($qtys as $pid => $qty) {
  $pid = (int)$pid;
  if (!ctype_digit((string)$qty)) {
      $errors[] = '数量は整数で入力してください';
      continue;
  }
  $qty = (int)$qty;
  if ($qty < 0 || $qty > 99) {
      $errors[] = '数量は0〜99で入力してください';
      continue;
  }
  if ($qty > 0) {
      $selected[$pid] = $qty;
  }
}
// 1つ以上選択チェック
if (!$selected) {
  $errors[] = '商品を1つ以上選択してください';
}

// 上記チェックで NG の場合は $errors[] に日本語メッセージを積む

// ---------- バリデーションNG時の処理（完成済み） ----------
if ($errors) {
  flash_set('errors', $errors);
  flash_set('old', ['user_id'=>$user_id, 'qty'=>$qtys]);
  redirect_see_other('new.php');
}

// ---------- STEP 3: 単価を DB から取得（TODO） ----------
// ヒント：IN 句で該当 product_id 一覧を取得 → id, name, price を配列で受ける
// $products = [...];
// 取得件数が $selected 件未満なら、存在しない商品IDが混じっている → エラーにして new.php へ
$productIds = array_keys($selected);

if (!$productIds) {
  flash_set('errors', ['商品を1つ以上選択してください']);
  flash_set('old', ['user_id' => $user_id, 'qty' => $qtys]);
  redirect_see_other('new.php');
}


$placeholders = implode(',', array_fill(0, count($productIds), '?'));
$sql = "SELECT id, name, price FROM products WHERE id IN ($placeholders)";
$stmt = $pdo->prepare($sql);
$stmt->execute($productIds);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (count($products) !== count($productIds)) {
  flash_set('errors', ['存在しない商品が含まれています']);
  flash_set('old', ['user_id'=>$user_id, 'qty'=>$qtys]);
  redirect_see_other('new.php');
}


// ---------- STEP 4: 合計金額のサーバ計算（TODO） ----------
$total = 0.0;
$map   = []; // [ product_id => ['qty'=>..., 'unit_price'=>...] ]
// foreach ($products as $p) { ... } で $total と $map を作る

foreach ($products as $p) {
  $pid = (int)$p['id'];
  $unit_price = (float)$p['price'];
  $qty = $selected[$pid];
  $subtotal = $unit_price * $qty;
  $total += $subtotal;
  $map[$pid] = [
      'qty' => $qty,
      'unit_price' => $unit_price
  ];
}

  if ($total <= 0) {
    flash_set('errors', ['金額が不正です']);
    flash_set('old', ['user_id'=>$user_id, 'qty'=>$qtys]);
    redirect_see_other('new.php');
}

// ---------- STEP 5: 取引（トランザクション）で登録（TODO） ----------
// 5-1) beginTransaction()
// 5-2) orders に (user_id, order_date=今日, total_amount) を INSERT → lastInsertId() を取得
// 5-3) order_items に (order_id, product_id, qty, unit_price) を ループで INSERT
// 5-4) commit()
// 失敗時は catch(Throwable) で rollback() → ログ出力 → フラッシュして new.php に戻る

try {
  $pdo->beginTransaction();

  // orders 登録
  $stmt = $pdo->prepare('INSERT INTO orders (user_id, order_date, total_amount) VALUES (?, CURDATE(), ?)');
  $stmt->execute([$user_id, $total]);
  $order_id = $pdo->lastInsertId();

  $stmt = $pdo->prepare('INSERT INTO order_items (order_id, product_id, qty, unit_price) VALUES (?, ?, ?, ?)');
  foreach ($map as $pid => $data) {
      $stmt->execute([$order_id, $pid, $data['qty'], $data['unit_price']]);
  }

  $pdo->commit();

} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('[orders/create] '.$e->getMessage());
    flash_set('errors', ['注文登録に失敗しました']);
    redirect_see_other('new.php');
}


// ---------- STEP 6: PRG（完成済み） ----------
// redirect_see_other('show.php?id=' . $order_id);

redirect_see_other('show.php?id='.$order_id);

// ここまで実装できたら、/orders/show.php?id=... で結果が見えるはずです。
