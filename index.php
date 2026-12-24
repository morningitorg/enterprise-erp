<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/modules.php';

session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax',
    'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$cfg = erp_config();
$modules = erp_modules();
$page = preg_replace('/[^a-z_]/', '', (string)($_GET['page'] ?? 'dashboard'));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419); exit('Invalid CSRF token.');
    }
}
function redirect(string $url): void { header('Location: ' . $url); exit; }
function logged_in(): bool { return !empty($_SESSION['uid']); }

// ---------- Auth ----------
if ($page === 'logout') { session_destroy(); redirect('?page=login'); }

if (!logged_in()) {
    $error = '';
    if (empty($_SESSION['captcha_a'])) {
        $_SESSION['captcha_a'] = random_int(2, 9);
        $_SESSION['captcha_b'] = random_int(2, 9);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        $cap = (int)($_POST['captcha'] ?? -1);
        if ($cap !== (int)$_SESSION['captcha_a'] + (int)$_SESSION['captcha_b']) {
            $error = 'Bot check answer is wrong. Please try again.';
        } else {
            try {
                $st = db()->prepare("SELECT COUNT(*) FROM login_attempts
                    WHERE username=? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)");
                $st->execute([$u]);
                if ((int)$st->fetchColumn() >= 5) {
                    $error = 'Too many failed attempts. Try again after 15 minutes.';
                } else {
                    $st = db()->prepare('SELECT * FROM users WHERE username=?');
                    $st->execute([$u]);
                    $user = $st->fetch();
                    if ($user && password_verify($p, $user['password_hash'])) {
                        if (($user['role'] ?? '') !== 'super_admin') {
                            $bst = db()->prepare('SELECT * FROM businesses WHERE id=?');
                            $bst->execute([(int)($user['business_id'] ?? 0)]);
                            $biz = $bst->fetch();
                            if (!$biz || $biz['status'] !== 'active'
                                || (($biz['plan_type'] ?? 'monthly') === 'monthly'
                                    && $biz['paid_until'] && $biz['paid_until'] < today_bd())) {
                                $error = 'আপনার ব্যবসার সাবস্ক্রিপশন বন্ধ/মেয়াদ শেষ। Morning-IT এর সাথে যোগাযোগ করুন: +880 1707-240307 (Subscription paused/expired)';
                                $user = null;
                            }
                        }
                    }
                    if ($user && password_verify($p, $user['password_hash'])) {
                        session_regenerate_id(true);
                        $_SESSION['uid'] = (int)$user['id'];
                        $_SESSION['uname'] = $user['name'] ?: $user['username'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['bid'] = isset($user['business_id']) && $user['business_id'] ? (int)$user['business_id'] : 0;
                        $_SESSION['auth_version'] = (int)($user['auth_version'] ?? 1);
                        unset($_SESSION['captcha_a'], $_SESSION['captcha_b']);
                        redirect('?page=dashboard');
                    }
                    if ($error === '') {
                        $st = db()->prepare('INSERT INTO login_attempts (username, ip) VALUES (?,?)');
                        $st->execute([$u, $_SERVER['REMOTE_ADDR'] ?? '']);
                        $error = 'Wrong username or password.';
                    }
                }
            } catch (Throwable $ex) {
                $error = 'Database is not ready. Run install.php first.';
            }
        }
        $_SESSION['captcha_a'] = random_int(2, 9);
        $_SESSION['captcha_b'] = random_int(2, 9);
    }
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?=e($cfg['app_name'])?> Login</title>
    <link rel="stylesheet" href="assets/css/style.css"></head>
    <body class="login-body"><main class="login-card">
    <h1><?=e($cfg['app_name'])?></h1><p class="muted"><?=e($cfg['company'])?></p>
    <?php if ($error): ?><p class="alert" role="alert"><?=e($error)?></p><?php endif; ?>
    <form method="post" action="?page=login">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
      <label>Username<input name="username" required autocomplete="username"></label>
      <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
      <label>Bot check: <?=(int)$_SESSION['captcha_a']?> + <?=(int)$_SESSION['captcha_b']?> = ?
        <input name="captcha" inputmode="numeric" required></label>
      <button class="btn primary" type="submit">Login</button>
    </form></main></body></html><?php
    exit;
}

// ---------- Tenant guard (re-checked every request) ----------
function is_super(): bool { return ($_SESSION['role'] ?? '') === 'super_admin'; }
function bid(): int { return (int)($_SESSION['bid'] ?? 0); }
try {
    $st = db()->prepare('SELECT u.role,u.business_id,u.auth_version,b.status,b.plan_type,b.paid_until,b.name AS biz_name
        FROM users u LEFT JOIN businesses b ON b.id=u.business_id WHERE u.id=?');
    $st->execute([$_SESSION['uid']]); $me = $st->fetch();
    if (!$me || (int)$me['auth_version'] !== (int)($_SESSION['auth_version'] ?? 1)) {
        session_destroy(); redirect('?page=login');
    }
    $_SESSION['role'] = $me['role'];
    $_SESSION['bid'] = $me['business_id'] ? (int)$me['business_id'] : 0;
    $_SESSION['biz_name'] = $me['biz_name'] ?? '';
    if (!is_super() && (!$me['business_id'] || $me['status'] !== 'active'
        || ($me['plan_type'] === 'monthly' && $me['paid_until'] && $me['paid_until'] < today_bd()))) {
        session_destroy();
        $_SESSION['flash'] = 'Subscription paused/expired.';
        redirect('?page=login');
    }
} catch (Throwable $ex) { /* pre-migration DB: installer must run */ }
if (is_super() && !in_array($page, ['saas','saas_save','saas_action','backup','profile','logout'], true)) {
    redirect('?page=saas');
}
if (!is_super() && in_array($page, ['saas','saas_save','saas_action'], true)) {
    http_response_code(403); exit('Super Admin only.');
}

// ---------- Helpers ----------
function ref_options(string $table): array {
    $allowed = ['customers','suppliers','products','categories','units','areas',
        'departments','designations','employees','account_heads','bank_accounts'];
    if (!in_array($table, $allowed, true)) return [];
    $label = $table === 'bank_accounts' ? 'bank_name' : 'name';
    $st = db()->prepare("SELECT id, $label AS label FROM $table WHERE business_id=? ORDER BY $label");
    $st->execute([bid()]); $rows = $st->fetchAll();
    $out = [];
    foreach ($rows as $r) $out[(int)$r['id']] = $r['label'];
    return $out;
}
function ref_label(string $table, $id): string {
    if (!$id) return '-';
    $opts = ref_options($table);
    return $opts[(int)$id] ?? ('#' . (int)$id);
}
function sum_col(string $table, string $col, string $where = '1=1'): float {
    $allowed = ['sales','purchases','expenses','incomes','customer_payments',
        'supplier_payments','salary_payments','assets','sale_returns','purchase_returns','damages'];
    if (!in_array($table, $allowed, true)) return 0;
    $col = preg_replace('/[^a-z_]/', '', $col);
    try {
        $st = db()->prepare("SELECT COALESCE(SUM($col),0) FROM $table WHERE business_id=? AND ($where)");
        $st->execute([bid()]); return (float)$st->fetchColumn();
    } catch (Throwable $ex) { return 0; }
}
function count_rows(string $table, string $where = '1=1'): int {
    $allowed = ['products','customers','suppliers','employees','cheques'];
    if (!in_array($table, $allowed, true)) return 0;
    try { $st = db()->prepare("SELECT COUNT(*) FROM $table WHERE business_id=? AND ($where)");
        $st->execute([bid()]); return (int)$st->fetchColumn(); }
    catch (Throwable $ex) { return 0; }
}

// ---------- Save / Delete (generic CRUD + stock hooks) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($page === 'save' || $page === 'delete')) {
    csrf_check();
    $m = preg_replace('/[^a-z_]/', '', (string)($_POST['m'] ?? ''));
    if (!isset($modules[$m])) { http_response_code(404); exit('Unknown module'); }
    [$label, $group, $table, $fields] = $modules[$m];
    $id = (int)($_POST['id'] ?? 0);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $sign = erp_stock_sign($m);
        // Reverse old stock effect on edit/delete
        if ($id > 0 && $sign !== 0) {
            $st = $pdo->prepare("SELECT product_id, qty FROM $table WHERE id=? AND business_id=?");
            $st->execute([$id, bid()]); $old = $st->fetch();
            if (!$old) throw new RuntimeException('Record not found in your business.');
            if ($old && $old['product_id']) {
                $st = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id=? AND business_id=?');
                $st->execute([$sign * num($old['qty']), (int)$old['product_id'], bid()]);
            }
        }
        if ($page === 'delete') {
            $st = $pdo->prepare("DELETE FROM $table WHERE id=? AND business_id=?");
            $st->execute([$id, bid()]);
            if ($st->rowCount() === 0) throw new RuntimeException('Record not found in your business.');
            $pdo->commit();
            $_SESSION['flash'] = $label . ' deleted.';
            redirect('?page=list&m=' . $m);
        }
        $data = [];
        foreach ($fields as $col => $def) {
            $v = $_POST[$col] ?? null;
            if ($def[0] === 'number') $data[$col] = num($v);
            elseif (str_starts_with($def[0], 'ref:')) $data[$col] = $v ? (int)$v : null;
            elseif ($def[0] === 'date') $data[$col] = $v ?: null;
            else $data[$col] = trim((string)$v);
            if (!empty($def[2]) && ($data[$col] === '' || $data[$col] === null)) {
                throw new RuntimeException($def[1] . ' is required.');
            }
        }
        foreach ($fields as $col => $def) {
            if (str_starts_with($def[0], 'ref:') && !empty($data[$col])) {
                $rt = substr($def[0], 4);
                $chk = $pdo->prepare("SELECT id FROM $rt WHERE id=? AND business_id=?");
                $chk->execute([(int)$data[$col], bid()]);
                if (!$chk->fetch()) throw new RuntimeException($def[1] . ' does not belong to your business.');
            }
        }
        $data = array_merge($data, erp_computed($m, $data));
        if ($id > 0) {
            $set = implode(', ', array_map(fn($c) => "$c=?", array_keys($data)));
            $st = $pdo->prepare("UPDATE $table SET $set WHERE id=? AND business_id=?");
            $st->execute([...array_values($data), $id, bid()]);
            if ($st->rowCount() === 0) {
                $chk = $pdo->prepare("SELECT id FROM $table WHERE id=? AND business_id=?");
                $chk->execute([$id, bid()]);
                if (!$chk->fetch()) throw new RuntimeException('Record not found in your business.');
            }
        } else {
            $data['business_id'] = bid();
            $cols = implode(', ', array_keys($data));
            $marks = implode(', ', array_fill(0, count($data), '?'));
            $st = $pdo->prepare("INSERT INTO $table ($cols) VALUES ($marks)");
            $st->execute(array_values($data));
            $id = (int)$pdo->lastInsertId();
        }
        if ($sign !== 0 && !empty($data['product_id'])) {
            $st = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id=? AND business_id=?');
            $st->execute([$sign * num($data['qty'] ?? 0), (int)$data['product_id'], bid()]);
        }
        $pdo->commit();
        $_SESSION['flash'] = $label . ' saved.';
        redirect('?page=list&m=' . $m);
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash'] = 'Error: ' . $ex->getMessage();
        redirect('?page=edit&m=' . $m . '&id=' . $id);
    }
}

// Profile password change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'profile') {
    csrf_check();
    $st = db()->prepare('SELECT password_hash FROM users WHERE id=?');
    $st->execute([$_SESSION['uid']]);
    $hash = $st->fetchColumn();
    if ($hash && password_verify((string)($_POST['current'] ?? ''), $hash)
        && strlen((string)($_POST['new'] ?? '')) >= 8) {
        $st = db()->prepare('UPDATE users SET password_hash=?, auth_version=auth_version+1 WHERE id=?');
        $st->execute([password_hash((string)$_POST['new'], PASSWORD_DEFAULT), $_SESSION['uid']]);
        $_SESSION['auth_version'] = (int)($_SESSION['auth_version'] ?? 1) + 1;
        $_SESSION['flash'] = 'Password changed.';
    } else {
        $_SESSION['flash'] = 'Password not changed: check current password (new must be 8+ chars).';
    }
    redirect('?page=profile');
}

// ---------- Layout ----------
$nav = [
 'Dashboard' => ['dashboard' => 'Dashboard'],
 'Sales' => ['list&m=sales'=>'Sales Entry / Record','list&m=sale_returns'=>'Sales Return',
   'list&m=quotations'=>'Quotation','report&name=stock'=>'Stock Report',
   'report&name=price_list'=>'Price List','report&name=customer_due'=>'Customer Due',
   'report&name=customer_history'=>'Customer History'],
 'Purchase' => ['list&m=purchases'=>'Purchase Entry / Record','list&m=purchase_returns'=>'Purchase Return',
   'list&m=assets'=>'Assets','report&name=supplier_due'=>'Supplier Due',
   'report&name=reorder'=>'Reorder List'],
 'Accounts' => ['list&m=expenses'=>'Expense','list&m=incomes'=>'Income',
   'list&m=bank_transactions'=>'Bank Transactions','list&m=customer_payments'=>'Customer Payment',
   'list&m=supplier_payments'=>'Supplier Payment','list&m=account_heads'=>'Account Heads',
   'list&m=bank_accounts'=>'Bank Accounts','list&m=cheques'=>'Cheques',
   'report&name=cheque_pending'=>'Cheque Pending / Reminder',
   'report&name=cheque_dishonour'=>'Cheque Dishonour','report&name=cheque_paid'=>'Cheque Paid'],
 'HR' => ['list&m=salary_payments'=>'Salary Payment','list&m=employees'=>'Employees',
   'list&m=designations'=>'Designations','list&m=departments'=>'Departments',
   'report&name=emp_active'=>'Active Employees','report&name=emp_deactive'=>'Deactive Employees'],
 'Reports' => ['report&name=summary'=>'All Reports Summary','report&name=ledger'=>'Product Ledger'],
 'Administration' => ['list&m=sms_log'=>'SMS Form / Log','list&m=products'=>'Products',
   'report&name=barcode'=>'Multi Barcode','list&m=damages'=>'Damage',
   'list&m=transfers'=>'Stock Transfer','report&name=transfer_received'=>'Transfer Received',
   'list&m=customers'=>'Customers','list&m=suppliers'=>'Suppliers',
   'list&m=categories'=>'Categories','list&m=units'=>'Units','list&m=areas'=>'Areas'],
 'Backup' => ['backup'=>'My Business Backup'],
 'Profile' => ['profile'=>'My Profile','logout'=>'Logout'],
];
function layout_head(string $title, array $cfg, array $nav, $flash): void { ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($title)?> — <?=e($cfg['app_name'])?></title>
<link rel="stylesheet" href="assets/css/style.css"></head><body>
<header class="topbar"><button class="burger" id="burger" aria-label="Menu">☰</button>
<strong><?=e($cfg['app_name'])?></strong><span class="muted"><?=e($_SESSION['biz_name'] ?? '')?> · <?=e($_SESSION['uname'] ?? '')?> (<?=e($_SESSION['role'] ?? '')?>)</span>
<a class="btn small" href="?page=logout">Logout</a></header>
<div class="shell"><nav class="sidebar" id="sidebar">
<?php if (($_SESSION['role'] ?? '') === 'super_admin') $nav = ['Super Admin'=>['saas'=>'Businesses'],'Backup'=>['backup'=>'Business Backup'],'Profile'=>['profile'=>'My Profile','logout'=>'Logout']]; ?>
<?php foreach ($nav as $group => $items): ?>
<div class="nav-group"><?=e($group)?></div>
<?php foreach ($items as $q => $label): ?>
<a href="?page=<?=e($q)?>"><?=e($label)?></a>
<?php endforeach; endforeach; ?>
</nav><main class="content">
<?php if ($flash): ?><p class="alert ok" role="status"><?=e($flash)?></p><?php endif; ?>
<h1><?=e($title)?></h1>
<?php }
function layout_foot(): void { ?>
</main></div><script src="assets/js/app.js"></script></body></html>
<?php }

// ---------- Dashboard ----------
if ($page === 'dashboard') {
    $today = today_bd();
    $tiles = [
        ['Today Sales', money(sum_col('sales','total',"date='$today'"))],
        ['Total Sales', money(sum_col('sales','total'))],
        ['Customer Due', money(sum_col('sales','due') - sum_col('customer_payments','amount'))],
        ['Total Purchase', money(sum_col('purchases','total'))],
        ['Supplier Due', money(sum_col('purchases','due') - sum_col('supplier_payments','amount'))],
        ['Expense', money(sum_col('expenses','amount'))],
        ['Income', money(sum_col('incomes','amount'))],
        ['Products', (string)count_rows('products')],
        ['Customers', (string)count_rows('customers')],
        ['Suppliers', (string)count_rows('suppliers')],
        ['Employees', (string)count_rows('employees',"status='active'")],
        ['Pending Cheques', (string)count_rows('cheques',"status='pending'")],
        ['Low Stock', (string)count_rows('products','stock <= reorder_level')],
        ['Salary Paid', money(sum_col('salary_payments','net'))],
    ];
    layout_head('Dashboard', $cfg, $nav, $flash);
    echo '<section class="tiles">';
    foreach ($tiles as $t) echo '<article class="tile"><span>' . e($t[0]) . '</span><strong>' . e($t[1]) . '</strong></article>';
    echo '</section>';
    layout_foot(); exit;
}

// ---------- Generic list ----------
if ($page === 'list') {
    $m = preg_replace('/[^a-z_]/', '', (string)($_GET['m'] ?? ''));
    if (!isset($modules[$m])) { http_response_code(404); exit('Unknown module'); }
    [$label, $group, $table, $fields, $searchCols] = $modules[$m];
    $q = trim((string)($_GET['q'] ?? ''));
    $from = preg_replace('/[^0-9-]/', '', (string)($_GET['from'] ?? ''));
    $to = preg_replace('/[^0-9-]/', '', (string)($_GET['to'] ?? ''));
    $where = ['business_id=?']; $params = [bid()];
    if ($q !== '' && $searchCols) {
        $ors = [];
        foreach ($searchCols as $c) { $ors[] = "$c LIKE ?"; $params[] = "%$q%"; }
        $where[] = '(' . implode(' OR ', $ors) . ')';
    }
    if (isset($fields['date']) && $from) { $where[] = 'date >= ?'; $params[] = $from; }
    if (isset($fields['date']) && $to) { $where[] = 'date <= ?'; $params[] = $to; }
    $sql = "SELECT * FROM $table" . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY id DESC LIMIT 500';
    $st = db()->prepare($sql); $st->execute($params); $rows = $st->fetchAll();
    layout_head($label . ' Record', $cfg, $nav, $flash);
    ?>
    <form class="filters" method="get">
      <input type="hidden" name="page" value="list"><input type="hidden" name="m" value="<?=e($m)?>">
      <input name="q" value="<?=e($q)?>" placeholder="Search…" aria-label="Search">
      <?php if (isset($fields['date'])): ?>
      <input type="date" name="from" value="<?=e($from)?>" aria-label="From date">
      <input type="date" name="to" value="<?=e($to)?>" aria-label="To date">
      <?php endif; ?>
      <button class="btn" type="submit">Filter</button>
      <a class="btn primary" href="?page=edit&m=<?=e($m)?>">+ New <?=e($label)?></a>
    </form>
    <div class="table-wrap"><table><thead><tr><th>ID</th>
    <?php foreach ($fields as $def): ?><th><?=e($def[1])?></th><?php endforeach; ?>
    <?php if (in_array($m, ['sales','purchases','quotations'], true)): ?><th>Total</th><th>Due</th><?php endif; ?>
    <th>Action</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?=(int)$r['id']?></td>
      <?php foreach ($fields as $col => $def): ?><td><?php
        if (str_starts_with($def[0], 'ref:')) echo e(ref_label(substr($def[0], 4), $r[$col] ?? null));
        elseif ($def[0] === 'number') echo e(number_format(num($r[$col] ?? 0), 2));
        else echo e($r[$col] ?? '');
      ?></td><?php endforeach; ?>
      <?php if (in_array($m, ['sales','purchases','quotations'], true)): ?>
      <td><?=money($r['total'] ?? 0)?></td><td><?=money($r['due'] ?? 0)?></td><?php endif; ?>
      <td class="actions">
        <a href="?page=edit&m=<?=e($m)?>&id=<?=(int)$r['id']?>">Edit</a>
        <?php if (in_array($m, ['sales','purchases','quotations','sale_returns','purchase_returns'], true)): ?>
        <a href="?page=print&m=<?=e($m)?>&id=<?=(int)$r['id']?>" target="_blank" rel="noopener">Print</a>
        <?php endif; ?>
        <form method="post" action="?page=delete" class="inline" data-confirm="Delete this record?">
          <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
          <input type="hidden" name="m" value="<?=e($m)?>">
          <input type="hidden" name="id" value="<?=(int)$r['id']?>">
          <button class="link danger" type="submit">Delete</button>
        </form>
      </td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="20" class="muted">No records found.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php layout_foot(); exit;
}

// ---------- Generic edit ----------
if ($page === 'edit') {
    $m = preg_replace('/[^a-z_]/', '', (string)($_GET['m'] ?? ''));
    if (!isset($modules[$m])) { http_response_code(404); exit('Unknown module'); }
    [$label, $group, $table, $fields] = $modules[$m];
    $id = (int)($_GET['id'] ?? 0);
    $row = [];
    if ($id > 0) {
        $st = db()->prepare("SELECT * FROM $table WHERE id=? AND business_id=?");
        $st->execute([$id, bid()]); $row = $st->fetch() ?: [];
        if (!$row) { http_response_code(404); exit('Record not found in your business.'); }
    }
    layout_head(($id ? 'Edit ' : 'New ') . $label, $cfg, $nav, $flash);
    ?>
    <form class="form" method="post" action="?page=save">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
      <input type="hidden" name="m" value="<?=e($m)?>">
      <input type="hidden" name="id" value="<?=$id?>">
      <?php foreach ($fields as $col => $def):
        $val = $row[$col] ?? ($def[0] === 'date' ? today_bd() : '');
        $req = !empty($def[2]) ? 'required' : ''; ?>
      <label><?=e($def[1])?><?php if ($req): ?> *<?php endif; ?>
      <?php if (str_starts_with($def[0], 'ref:')): ?>
        <select name="<?=e($col)?>" <?=$req?>><option value="">— Select —</option>
        <?php foreach (ref_options(substr($def[0], 4)) as $oid => $ol): ?>
        <option value="<?=$oid?>" <?=((int)$val === $oid) ? 'selected' : ''?>><?=e($ol)?></option>
        <?php endforeach; ?></select>
      <?php elseif (str_starts_with($def[0], 'select:')): ?>
        <select name="<?=e($col)?>" <?=$req?>>
        <?php foreach (explode(',', substr($def[0], 7)) as $opt): ?>
        <option value="<?=e($opt)?>" <?=($val === $opt) ? 'selected' : ''?>><?=e(ucfirst($opt))?></option>
        <?php endforeach; ?></select>
      <?php elseif ($def[0] === 'textarea'): ?>
        <textarea name="<?=e($col)?>" rows="3" <?=$req?>><?=e($val)?></textarea>
      <?php elseif ($def[0] === 'number'): ?>
        <input type="number" step="any" min="0" name="<?=e($col)?>" value="<?=e($val)?>" <?=$req?>>
      <?php elseif ($def[0] === 'date'): ?>
        <input type="date" name="<?=e($col)?>" value="<?=e($val)?>" <?=$req?>>
      <?php else: ?>
        <input name="<?=e($col)?>" value="<?=e($val)?>" <?=$req?>>
      <?php endif; ?></label>
      <?php endforeach; ?>
      <?php if (in_array($m, ['sales','purchases','quotations'], true)): ?>
      <p class="muted">Total / VAT / TAX / Due are calculated automatically on save. Stock updates automatically.</p>
      <?php endif; ?>
      <div class="form-actions"><button class="btn primary" type="submit">Save</button>
      <a class="btn" href="?page=list&m=<?=e($m)?>">Back to Record</a></div>
    </form>
    <?php layout_foot(); exit;
}

// ---------- Print invoice ----------
if ($page === 'print') {
    $m = preg_replace('/[^a-z_]/', '', (string)($_GET['m'] ?? ''));
    $id = (int)($_GET['id'] ?? 0);
    if (!isset($modules[$m])) { http_response_code(404); exit('Unknown'); }
    [$label, $group, $table, $fields] = $modules[$m];
    $st = db()->prepare("SELECT * FROM $table WHERE id=? AND business_id=?");
    $st->execute([$id, bid()]); $r = $st->fetch();
    if (!$r) { http_response_code(404); exit('Not found'); }
    $party = isset($r['customer_id']) ? ref_label('customers', $r['customer_id'])
        : (isset($r['supplier_id']) ? ref_label('suppliers', $r['supplier_id']) : '-');
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?=e($label)?> Invoice #<?=$id?></title>
    <link rel="stylesheet" href="assets/css/style.css"></head>
    <body class="print-body"><main class="invoice">
    <h1><?=e($_SESSION['biz_name'] ?: $cfg['company'])?></h1>
    <h2><?=e($label)?> Invoice #<?=$id?></h2>
    <p>Date: <?=e($r['date'] ?? '')?> &nbsp; Party: <?=e($party)?></p>
    <div class="table-wrap"><table><tbody>
    <?php foreach ($fields as $col => $def): ?>
    <tr><th><?=e($def[1])?></th><td><?php
      if (str_starts_with($def[0], 'ref:')) echo e(ref_label(substr($def[0], 4), $r[$col] ?? null));
      else echo e($r[$col] ?? ''); ?></td></tr>
    <?php endforeach; ?>
    <?php foreach (['subtotal','vat_amount','tax_amount','total','paid','due','amount'] as $c):
      if (isset($r[$c])): ?><tr><th><?=e(ucfirst(str_replace('_',' ',$c)))?></th>
      <td><?=money($r[$c])?></td></tr><?php endif; endforeach; ?>
    </tbody></table></div>
    <p class="muted">Thank you. WhatsApp/Telegram: +880 1707-240307</p>
    <button class="btn primary no-print" onclick="window.print()">Print</button>
    </main></body></html><?php exit;
}

// ---------- Reports ----------
if ($page === 'report') {
    $name = preg_replace('/[^a-z_]/', '', (string)($_GET['name'] ?? 'summary'));
    $titles = ['summary'=>'Reports Summary','stock'=>'Stock Report','price_list'=>'Price List',
      'customer_due'=>'Customer Due / Payment','supplier_due'=>'Supplier Due / Payment',
      'customer_history'=>'Customer History','reorder'=>'Reorder List',
      'cheque_pending'=>'Cheque Pending / Reminder','cheque_dishonour'=>'Cheque Dishonour',
      'cheque_paid'=>'Cheque Paid','emp_active'=>'Active Employees',
      'emp_deactive'=>'Deactive Employees','ledger'=>'Product Ledger',
      'barcode'=>'Multi Barcode Print','transfer_received'=>'Transfer Received'];
    layout_head($titles[$name] ?? 'Report', $cfg, $nav, $flash);
    $table = function (array $head, array $rows): void {
        echo '<div class="table-wrap"><table><thead><tr>';
        foreach ($head as $h) echo '<th>' . e($h) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr>';
            foreach ($r as $c) echo '<td>' . e($c) . '</td>';
            echo '</tr>';
        }
        if (!$rows) echo '<tr><td colspan="' . count($head) . '" class="muted">No data.</td></tr>';
        echo '</tbody></table></div>';
    };
    if ($name === 'summary') {
        $table(['Report','Amount / Count'], [
            ['Total Sales', money(sum_col('sales','total'))],
            ['Sales Return', money(sum_col('sale_returns','amount'))],
            ['Quotation Total', money(sum_col('quotations','total'))],
            ['Total Purchase', money(sum_col('purchases','total'))],
            ['Purchase Return', money(sum_col('purchase_returns','amount'))],
            ['Assets', money(sum_col('assets','amount'))],
            ['Income', money(sum_col('incomes','amount'))],
            ['Expense', money(sum_col('expenses','amount'))],
            ['Customer Payments', money(sum_col('customer_payments','amount'))],
            ['Supplier Payments', money(sum_col('supplier_payments','amount'))],
            ['Salary Paid', money(sum_col('salary_payments','net'))],
            ['Damage Amount', money(sum_col('damages','amount'))],
            ['Products', count_rows('products')], ['Customers', count_rows('customers')],
            ['Suppliers', count_rows('suppliers')], ['Employees', count_rows('employees')],
        ]);
    } elseif ($name === 'stock' || $name === 'reorder' || $name === 'price_list') {
        $where = $name === 'reorder' ? 'AND stock <= reorder_level' : '';
        $st = db()->prepare("SELECT name, code, stock, reorder_level, purchase_price, sale_price
            FROM products WHERE business_id=? $where ORDER BY name");
        $st->execute([bid()]); $rows = $st->fetchAll();
        $out = [];
        foreach ($rows as $r) $out[] = [$r['name'], $r['code'], $r['stock'], $r['reorder_level'],
            money($r['purchase_price']), money($r['sale_price'])];
        $table(['Product','Code','Stock','Reorder Level','Purchase Price','Sale Price'], $out);
    } elseif ($name === 'customer_due' || $name === 'supplier_due') {
        $isCust = $name === 'customer_due';
        $partyTable = $isCust ? 'customers' : 'suppliers';
        $txn = $isCust ? 'sales' : 'purchases';
        $pay = $isCust ? 'customer_payments' : 'supplier_payments';
        $fk = $isCust ? 'customer_id' : 'supplier_id';
        $st = db()->prepare("SELECT p.name, p.phone, p.opening_due,
            COALESCE((SELECT SUM(due) FROM $txn t WHERE t.$fk=p.id AND t.business_id=p.business_id),0) AS txn_due,
            COALESCE((SELECT SUM(amount) FROM $pay y WHERE y.$fk=p.id AND y.business_id=p.business_id),0) AS paid
            FROM $partyTable p WHERE p.business_id=? ORDER BY p.name");
        $st->execute([bid()]); $rows = $st->fetchAll();
        $out = [];
        foreach ($rows as $r) $out[] = [$r['name'], $r['phone'],
            money(num($r['opening_due']) + num($r['txn_due']) - num($r['paid'])), money($r['paid'])];
        $table(['Name','Phone','Due','Paid'], $out);
    } elseif ($name === 'customer_history') {
        $cid = (int)($_GET['customer_id'] ?? 0);
        echo '<form class="filters" method="get"><input type="hidden" name="page" value="report">'
           . '<input type="hidden" name="name" value="customer_history"><select name="customer_id">'
           . '<option value="">— Customer —</option>';
        foreach (ref_options('customers') as $oid => $ol)
            echo '<option value="' . $oid . '"' . ($cid === $oid ? ' selected' : '') . '>' . e($ol) . '</option>';
        echo '</select><button class="btn" type="submit">View</button></form>';
        if ($cid) {
            $st = db()->prepare('SELECT date, total, paid, due FROM sales WHERE customer_id=? AND business_id=? ORDER BY date DESC');
            $st->execute([$cid, bid()]); $rows = [];
            foreach ($st->fetchAll() as $r) $rows[] = [$r['date'], money($r['total']), money($r['paid']), money($r['due'])];
            $table(['Date','Total','Paid','Due'], $rows);
        }
    } elseif (str_starts_with($name, 'cheque_')) {
        $status = ['cheque_pending'=>'pending','cheque_dishonour'=>'dishonoured','cheque_paid'=>'paid'][$name];
        $st = db()->prepare('SELECT date, party, bank_name, cheque_no, amount, cheque_date, direction
            FROM cheques WHERE status=? AND business_id=? ORDER BY cheque_date');
        $st->execute([$status, bid()]); $rows = [];
        foreach ($st->fetchAll() as $r) $rows[] = [$r['date'],$r['party'],$r['bank_name'],
            $r['cheque_no'], money($r['amount']), $r['cheque_date'], $r['direction']];
        $table(['Issue Date','Party','Bank','Cheque No','Amount','Cheque Date','Direction'], $rows);
    } elseif ($name === 'emp_active' || $name === 'emp_deactive') {
        $status = $name === 'emp_active' ? 'active' : 'deactive';
        $st = db()->prepare('SELECT name, phone, join_date, basic_salary FROM employees WHERE status=? AND business_id=? ORDER BY name');
        $st->execute([$status, bid()]); $rows = [];
        foreach ($st->fetchAll() as $r) $rows[] = [$r['name'],$r['phone'],$r['join_date'],money($r['basic_salary'])];
        $table(['Name','Phone','Join Date','Basic Salary'], $rows);
    } elseif ($name === 'ledger') {
        $pid = (int)($_GET['product_id'] ?? 0);
        echo '<form class="filters" method="get"><input type="hidden" name="page" value="report">'
           . '<input type="hidden" name="name" value="ledger"><select name="product_id">'
           . '<option value="">— Product —</option>';
        foreach (ref_options('products') as $oid => $ol)
            echo '<option value="' . $oid . '"' . ($pid === $oid ? ' selected' : '') . '>' . e($ol) . '</option>';
        echo '</select><button class="btn" type="submit">View</button></form>';
        if ($pid) {
            $rows = [];
            $sources = [['Sale','sales',-1],['Sale Return','sale_returns',1],['Purchase','purchases',1],
                        ['Purchase Return','purchase_returns',-1],['Damage','damages',-1],['Transfer','transfers',-1]];
            foreach ($sources as [$lbl, $tbl, $sign]) {
                $st = db()->prepare("SELECT date, qty FROM $tbl WHERE product_id=? AND business_id=? ORDER BY date");
                $st->execute([$pid, bid()]);
                foreach ($st->fetchAll() as $r) $rows[] = [$r['date'], $lbl, $sign * num($r['qty'])];
            }
            usort($rows, fn($a, $b) => strcmp((string)$a[0], (string)$b[0]));
            $table(['Date','Type','Qty Change'], $rows);
        }
    } elseif ($name === 'barcode') {
        $pid = (int)($_GET['product_id'] ?? 0);
        $copies = max(1, min(100, (int)($_GET['copies'] ?? 12)));
        echo '<form class="filters no-print" method="get"><input type="hidden" name="page" value="report">'
           . '<input type="hidden" name="name" value="barcode"><select name="product_id">'
           . '<option value="">— Product —</option>';
        foreach (ref_options('products') as $oid => $ol)
            echo '<option value="' . $oid . '"' . ($pid === $oid ? ' selected' : '') . '>' . e($ol) . '</option>';
        echo '</select><input type="number" name="copies" value="' . $copies . '" min="1" max="100">'
           . '<button class="btn" type="submit">Generate</button></form>';
        if ($pid) {
            $st = db()->prepare('SELECT name, code, sale_price FROM products WHERE id=? AND business_id=?');
            $st->execute([$pid, bid()]); $p = $st->fetch();
            if ($p) {
                echo '<div class="labels">';
                for ($i = 0; $i < $copies; $i++) {
                    echo '<div class="label"><strong>' . e($p['name']) . '</strong>'
                       . '<span class="barcode">' . e($p['code'] ?: $pid) . '</span>'
                       . '<span>' . money($p['sale_price']) . '</span></div>';
                }
                echo '</div><button class="btn primary no-print" onclick="window.print()">Print Labels</button>';
            }
        }
    } elseif ($name === 'transfer_received') {
        $st = db()->prepare("SELECT date, product_id, qty, from_branch, to_branch
            FROM transfers WHERE status='received' AND business_id=? ORDER BY date DESC");
        $st->execute([bid()]); $rows = $st->fetchAll();
        $out = [];
        foreach ($rows as $r) $out[] = [$r['date'], ref_label('products', $r['product_id']),
            $r['qty'], $r['from_branch'], $r['to_branch']];
        $table(['Date','Product','Qty','From','To'], $out);
    }
    layout_foot(); exit;
}

// ---------- SaaS Super Admin + Backup ----------
function tenant_tables(): array {
    return ['categories','units','areas','departments','designations','account_heads',
      'bank_accounts','customers','suppliers','products','employees','sales','purchases',
      'quotations','sale_returns','purchase_returns','assets','customer_payments',
      'supplier_payments','expenses','incomes','bank_transactions','cheques',
      'salary_payments','damages','transfers','sms_log'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'saas_save') {
    csrf_check();
    $pdo = db(); $id = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') { $_SESSION['flash']='Business name required.'; redirect('?page=saas'); }
    $plan = ($_POST['plan_type'] ?? 'monthly') === 'permanent' ? 'permanent' : 'monthly';
    $status = ($_POST['status'] ?? 'active') === 'paused' ? 'paused' : 'active';
    $paidUntil = $plan === 'permanent' ? null : (($_POST['paid_until'] ?? '') ?: null);
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $st = $pdo->prepare('UPDATE businesses SET name=?,owner_name=?,phone=?,email=?,address=?,plan_type=?,monthly_fee=?,paid_until=?,status=? WHERE id=?');
            $st->execute([$name,$_POST['owner_name']??'',$_POST['phone']??'',$_POST['email']??'',$_POST['address']??'',$plan,num($_POST['monthly_fee']??0),$paidUntil,$status,$id]);
        } else {
            $st = $pdo->prepare('INSERT INTO businesses (name,owner_name,phone,email,address,plan_type,monthly_fee,paid_until,status) VALUES (?,?,?,?,?,?,?,?,?)');
            $st->execute([$name,$_POST['owner_name']??'',$_POST['phone']??'',$_POST['email']??'',$_POST['address']??'',$plan,num($_POST['monthly_fee']??0),$paidUntil,$status]);
            $id = (int)$pdo->lastInsertId();
            $au = trim((string)($_POST['admin_username'] ?? ''));
            $ap = (string)($_POST['admin_password'] ?? '');
            if ($au === '' || strlen($ap) < 8) throw new RuntimeException('Admin username + password (8+ chars) required for new business.');
            $st = $pdo->prepare("INSERT INTO users (username,password_hash,name,role,business_id) VALUES (?,?,?,'admin',?)");
            $st->execute([$au, password_hash($ap, PASSWORD_DEFAULT), trim((string)($_POST['admin_name'] ?? $au)), $id]);
        }
        $pdo->commit(); $_SESSION['flash'] = 'Business saved.';
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash'] = 'Error: ' . $ex->getMessage();
    }
    redirect('?page=saas');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'saas_action') {
    csrf_check();
    $pdo = db(); $id = (int)($_POST['id'] ?? 0); $act = (string)($_POST['act'] ?? '');
    try {
        if ($act === 'pause') $pdo->prepare("UPDATE businesses SET status='paused' WHERE id=?")->execute([$id]);
        elseif ($act === 'activate') $pdo->prepare("UPDATE businesses SET status='active' WHERE id=?")->execute([$id]);
        elseif ($act === 'permanent') $pdo->prepare("UPDATE businesses SET plan_type='permanent',paid_until=NULL,status='active' WHERE id=?")->execute([$id]);
        elseif ($act === 'payment') {
            $months = max(1, (int)($_POST['months'] ?? 1));
            $st = $pdo->prepare('SELECT * FROM businesses WHERE id=?'); $st->execute([$id]); $b = $st->fetch();
            if (!$b) throw new RuntimeException('Business not found.');
            $base = ($b['paid_until'] && $b['paid_until'] >= today_bd()) ? $b['paid_until'] : today_bd();
            $until = date('Y-m-d', strtotime($base . " +$months month"));
            $pdo->prepare('INSERT INTO business_payments (business_id,amount,method,paid_on,note) VALUES (?,?,?,?,?)')
                ->execute([$id, num($_POST['amount'] ?? 0), $_POST['method'] ?? '', today_bd(), $_POST['note'] ?? '']);
            $pdo->prepare("UPDATE businesses SET plan_type='monthly',paid_until=?,status='active' WHERE id=?")->execute([$until,$id]);
        } elseif ($act === 'reset_admin') {
            $pw = (string)($_POST['admin_password'] ?? '');
            if (strlen($pw) < 8) throw new RuntimeException('Password 8+ chars required.');
            $pdo->prepare("UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE business_id=? AND role='admin'")
                ->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
        } elseif ($act === 'delete') {
            $pdo->beginTransaction();
            foreach (tenant_tables() as $t) $pdo->prepare("DELETE FROM $t WHERE business_id=?")->execute([$id]);
            $pdo->prepare('DELETE FROM business_payments WHERE business_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM users WHERE business_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM businesses WHERE id=?')->execute([$id]);
            $pdo->commit();
        }
        $_SESSION['flash'] = 'Done.';
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash'] = 'Error: ' . $ex->getMessage();
    }
    redirect('?page=saas');
}
if ($page === 'saas') {
    $editId = (int)($_GET['id'] ?? 0); $edit = [];
    if ($editId) { $st=db()->prepare('SELECT * FROM businesses WHERE id=?'); $st->execute([$editId]); $edit=$st->fetch()?:[]; }
    $rows = db()->query("SELECT b.*, (SELECT GROUP_CONCAT(username) FROM users u WHERE u.business_id=b.id) AS admins,
        COALESCE((SELECT SUM(amount) FROM business_payments p WHERE p.business_id=b.id),0) AS paid_total
        FROM businesses b ORDER BY b.id")->fetchAll();
    $income = (float)db()->query('SELECT COALESCE(SUM(amount),0) FROM business_payments')->fetchColumn();
    layout_head('Super Admin — Businesses', $cfg, $nav, $flash);
    echo '<section class="tiles"><article class="tile"><span>Businesses</span><strong>'.count($rows).'</strong></article>'
       . '<article class="tile"><span>SaaS Income</span><strong>'.money($income).'</strong></article></section>';
    ?>
    <h2><?= $editId ? 'Edit' : 'Create' ?> Business + Admin</h2>
    <form class="form" method="post" action="?page=saas_save">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="id" value="<?=$editId?>">
      <label>Business Name *<input name="name" required value="<?=e($edit['name']??'')?>"></label>
      <label>Owner<input name="owner_name" value="<?=e($edit['owner_name']??'')?>"></label>
      <label>Phone<input name="phone" value="<?=e($edit['phone']??'')?>"></label>
      <label>Email<input name="email" value="<?=e($edit['email']??'')?>"></label>
      <label>Address<textarea name="address" rows="2"><?=e($edit['address']??'')?></textarea></label>
      <label>Plan<select name="plan_type"><option value="monthly">Monthly</option>
        <option value="permanent" <?=($edit['plan_type']??'')==='permanent'?'selected':''?>>Permanent (one-time)</option></select></label>
      <label>Monthly Fee<input type="number" step="any" min="0" name="monthly_fee" value="<?=e($edit['monthly_fee']??0)?>"></label>
      <label>Paid Until<input type="date" name="paid_until" value="<?=e($edit['paid_until']??'')?>"></label>
      <label>Status<select name="status"><option value="active">Active</option>
        <option value="paused" <?=($edit['status']??'')==='paused'?'selected':''?>>Paused</option></select></label>
      <?php if (!$editId): ?>
      <label>Admin Username *<input name="admin_username" required></label>
      <label>Admin Name<input name="admin_name"></label>
      <label>Admin Password (8+) *<input type="password" name="admin_password" required minlength="8"></label>
      <?php endif; ?>
      <div class="form-actions"><button class="btn primary" type="submit">Save Business</button>
      <a class="btn" href="?page=saas">Reset</a></div>
    </form>
    <h2>All Businesses</h2><div class="table-wrap"><table><thead><tr>
    <th>ID</th><th>Business</th><th>Admin</th><th>Plan</th><th>Fee</th><th>Paid Until</th><th>Status</th><th>Paid Total</th><th>Action</th>
    </tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?=(int)$r['id']?></td><td><?=e($r['name'])?></td>
    <td><?=e($r['admins']??'')?></td><td><?=e($r['plan_type'])?></td><td><?=money($r['monthly_fee'])?></td>
    <td><?=e($r['paid_until']??'—')?></td><td><?=e($r['status'])?></td><td><?=money($r['paid_total'])?></td>
    <td class="actions"><a href="?page=saas&id=<?=(int)$r['id']?>">Edit</a>
    <form method="post" action="?page=backup" class="inline"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <input type="hidden" name="business_id" value="<?=(int)$r['id']?>"><input type="hidden" name="format" value="sql">
    <button class="link" type="submit">Backup SQL</button></form>
    <?php foreach (['pause'=>'Pause','activate'=>'Activate','permanent'=>'Permanent'] as $a=>$l): ?>
    <form method="post" action="?page=saas_action" class="inline"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="act" value="<?=$a?>">
    <button class="link" type="submit"><?=$l?></button></form><?php endforeach; ?>
    <form method="post" action="?page=saas_action" class="inline" data-confirm="Delete business and ALL its data?">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="id" value="<?=(int)$r['id']?>">
    <input type="hidden" name="act" value="delete"><button class="link danger" type="submit">Delete</button></form>
    <details><summary>Record Payment / Reset Admin</summary>
    <form method="post" action="?page=saas_action"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="act" value="payment">
    <label>Amount<input type="number" step="any" name="amount" value="<?=e($r['monthly_fee'])?>"></label>
    <label>Months<input type="number" name="months" value="1" min="1"></label>
    <label>Method<input name="method" placeholder="bKash / bank / cash"></label>
    <button class="btn" type="submit">Record Payment</button></form>
    <form method="post" action="?page=saas_action"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="act" value="reset_admin">
    <label>New Admin Password<input type="password" name="admin_password" minlength="8" required></label>
    <button class="btn" type="submit">Reset Admin Password</button></form></details>
    </td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php layout_foot(); exit;
}
if ($page === 'backup') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $target = is_super() ? (int)($_POST['business_id'] ?? 0) : bid();
        if ($target <= 0) { http_response_code(403); exit('No business.'); }
        $format = ($_POST['format'] ?? 'sql') === 'json' ? 'json' : 'sql';
        $st = db()->prepare('SELECT * FROM businesses WHERE id=?'); $st->execute([$target]); $biz = $st->fetch();
        if (!$biz) { http_response_code(404); exit('Business not found.'); }
        $data = ['business'=>$biz,'exported_at'=>date('c'),'tables'=>[]];
        foreach (tenant_tables() as $t) {
            $st = db()->prepare("SELECT * FROM $t WHERE business_id=? ORDER BY id");
            $st->execute([$target]); $data['tables'][$t] = $st->fetchAll();
        }
        $st = db()->prepare('SELECT id,username,name,role,business_id,created_at FROM users WHERE business_id=?');
        $st->execute([$target]); $data['users'] = $st->fetchAll(); // password hashes never exported
        $slug = preg_replace('/[^a-z0-9]+/i','-', $biz['name']) . '-' . $target . '-' . date('Ymd-His');
        if ($format === 'json') {
            header('Content-Type: application/json'); header('Content-Disposition: attachment; filename="erp-backup-'.$slug.'.json"');
            echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT); exit;
        }
        header('Content-Type: application/sql'); header('Content-Disposition: attachment; filename="erp-backup-'.$slug.'.sql"');
        echo "-- Enterprise ERP backup: {$biz['name']} (business_id=$target) " . date('c') . "\nSET NAMES utf8mb4;\n";
        $pdo = db();
        foreach ($data['tables'] as $t => $rows) {
            foreach ($rows as $r) {
                $cols = implode(',', array_keys($r));
                $vals = implode(',', array_map(fn($v)=>$v===null?'NULL':$pdo->quote((string)$v), array_values($r)));
                echo "INSERT INTO $t ($cols) VALUES ($vals);\n";
            }
        }
        exit;
    }
    layout_head('My Business Backup', $cfg, $nav, $flash);
    ?>
    <p>শুধু আপনার নিজের business এর data backup হবে, অন্য company এর কোনো তথ্য আসবে না।</p>
    <?php if (is_super()): ?><p>Super Admin: Businesses page থেকে যেকোনো business এর backup নিন।</p><?php endif; ?>
    <form class="form" method="post" action="?page=backup">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
      <?php if (is_super()): ?><label>Business ID<input type="number" name="business_id" required></label><?php endif; ?>
      <label>Format<select name="format"><option value="sql">SQL</option><option value="json">JSON</option></select></label>
      <button class="btn primary" type="submit">Download Backup</button>
    </form>
    <?php layout_foot(); exit;
}

// ---------- Profile ----------
if ($page === 'profile') {
    layout_head('My Profile', $cfg, $nav, $flash);
    ?>
    <p><strong><?=e($_SESSION['uname'] ?? '')?></strong> (<?=e($_SESSION['role'] ?? 'admin')?>)</p>
    <form class="form" method="post" action="?page=profile">
      <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
      <label>Current Password<input type="password" name="current" required></label>
      <label>New Password (8+ chars)<input type="password" name="new" required minlength="8"></label>
      <button class="btn primary" type="submit">Change Password</button>
    </form>
    <?php layout_foot(); exit;
}

redirect('?page=dashboard');
