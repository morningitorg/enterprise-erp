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
                        session_regenerate_id(true);
                        $_SESSION['uid'] = (int)$user['id'];
                        $_SESSION['uname'] = $user['name'] ?: $user['username'];
                        $_SESSION['role'] = $user['role'];
                        unset($_SESSION['captcha_a'], $_SESSION['captcha_b']);
                        redirect('?page=dashboard');
                    }
                    $st = db()->prepare('INSERT INTO login_attempts (username, ip) VALUES (?,?)');
                    $st->execute([$u, $_SERVER['REMOTE_ADDR'] ?? '']);
                    $error = 'Wrong username or password.';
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

// ---------- Helpers ----------
function ref_options(string $table): array {
    $allowed = ['customers','suppliers','products','categories','units','areas',
        'departments','designations','employees','account_heads','bank_accounts'];
    if (!in_array($table, $allowed, true)) return [];
    $label = $table === 'bank_accounts' ? 'bank_name' : 'name';
    $rows = db()->query("SELECT id, $label AS label FROM $table ORDER BY $label")->fetchAll();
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
        return (float)db()->query("SELECT COALESCE(SUM($col),0) FROM $table WHERE $where")->fetchColumn();
    } catch (Throwable $ex) { return 0; }
}
function count_rows(string $table, string $where = '1=1'): int {
    try { return (int)db()->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn(); }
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
            $st = $pdo->prepare("SELECT product_id, qty FROM $table WHERE id=?");
            $st->execute([$id]); $old = $st->fetch();
            if ($old && $old['product_id']) {
                $st = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id=?');
                $st->execute([$sign * num($old['qty']), (int)$old['product_id']]);
            }
        }
        if ($page === 'delete') {
            $st = $pdo->prepare("DELETE FROM $table WHERE id=?");
            $st->execute([$id]);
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
        $data = array_merge($data, erp_computed($m, $data));
        if ($id > 0) {
            $set = implode(', ', array_map(fn($c) => "$c=?", array_keys($data)));
            $st = $pdo->prepare("UPDATE $table SET $set WHERE id=?");
            $st->execute([...array_values($data), $id]);
        } else {
            $cols = implode(', ', array_keys($data));
            $marks = implode(', ', array_fill(0, count($data), '?'));
            $st = $pdo->prepare("INSERT INTO $table ($cols) VALUES ($marks)");
            $st->execute(array_values($data));
            $id = (int)$pdo->lastInsertId();
        }
        if ($sign !== 0 && !empty($data['product_id'])) {
            $st = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id=?');
            $st->execute([$sign * num($data['qty'] ?? 0), (int)$data['product_id']]);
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
 'Profile' => ['profile'=>'My Profile','logout'=>'Logout'],
];
function layout_head(string $title, array $cfg, array $nav, $flash): void { ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($title)?> — <?=e($cfg['app_name'])?></title>
<link rel="stylesheet" href="assets/css/style.css"></head><body>
<header class="topbar"><button class="burger" id="burger" aria-label="Menu">☰</button>
<strong><?=e($cfg['app_name'])?></strong><span class="muted"><?=e($_SESSION['uname'] ?? '')?></span>
<a class="btn small" href="?page=logout">Logout</a></header>
<div class="shell"><nav class="sidebar" id="sidebar">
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
    $where = []; $params = [];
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
        $st = db()->prepare("SELECT * FROM $table WHERE id=?");
        $st->execute([$id]); $row = $st->fetch() ?: [];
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
    $st = db()->prepare("SELECT * FROM $table WHERE id=?");
    $st->execute([$id]); $r = $st->fetch();
    if (!$r) { http_response_code(404); exit('Not found'); }
    $party = isset($r['customer_id']) ? ref_label('customers', $r['customer_id'])
        : (isset($r['supplier_id']) ? ref_label('suppliers', $r['supplier_id']) : '-');
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?=e($label)?> Invoice #<?=$id?></title>
    <link rel="stylesheet" href="assets/css/style.css"></head>
    <body class="print-body"><main class="invoice">
    <h1><?=e($cfg['company'])?></h1>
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
        $where = $name === 'reorder' ? 'WHERE stock <= reorder_level' : '';
        $rows = db()->query("SELECT name, code, stock, reorder_level, purchase_price, sale_price
            FROM products $where ORDER BY name")->fetchAll();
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
        $rows = db()->query("SELECT p.name, p.phone, p.opening_due,
            COALESCE((SELECT SUM(due) FROM $txn t WHERE t.$fk=p.id),0) AS txn_due,
            COALESCE((SELECT SUM(amount) FROM $pay y WHERE y.$fk=p.id),0) AS paid
            FROM $partyTable p ORDER BY p.name")->fetchAll();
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
            $st = db()->prepare('SELECT date, total, paid, due FROM sales WHERE customer_id=? ORDER BY date DESC');
            $st->execute([$cid]); $rows = [];
            foreach ($st->fetchAll() as $r) $rows[] = [$r['date'], money($r['total']), money($r['paid']), money($r['due'])];
            $table(['Date','Total','Paid','Due'], $rows);
        }
    } elseif (str_starts_with($name, 'cheque_')) {
        $status = ['cheque_pending'=>'pending','cheque_dishonour'=>'dishonoured','cheque_paid'=>'paid'][$name];
        $st = db()->prepare('SELECT date, party, bank_name, cheque_no, amount, cheque_date, direction
            FROM cheques WHERE status=? ORDER BY cheque_date');
        $st->execute([$status]); $rows = [];
        foreach ($st->fetchAll() as $r) $rows[] = [$r['date'],$r['party'],$r['bank_name'],
            $r['cheque_no'], money($r['amount']), $r['cheque_date'], $r['direction']];
        $table(['Issue Date','Party','Bank','Cheque No','Amount','Cheque Date','Direction'], $rows);
    } elseif ($name === 'emp_active' || $name === 'emp_deactive') {
        $status = $name === 'emp_active' ? 'active' : 'deactive';
        $st = db()->prepare('SELECT name, phone, join_date, basic_salary FROM employees WHERE status=? ORDER BY name');
        $st->execute([$status]); $rows = [];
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
                $st = db()->prepare("SELECT date, qty FROM $tbl WHERE product_id=? ORDER BY date");
                $st->execute([$pid]);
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
            $st = db()->prepare('SELECT name, code, sale_price FROM products WHERE id=?');
            $st->execute([$pid]); $p = $st->fetch();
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
        $rows = db()->query("SELECT date, product_id, qty, from_branch, to_branch
            FROM transfers WHERE status='received' ORDER BY date DESC")->fetchAll();
        $out = [];
        foreach ($rows as $r) $out[] = [$r['date'], ref_label('products', $r['product_id']),
            $r['qty'], $r['from_branch'], $r['to_branch']];
        $table(['Date','Product','Qty','From','To'], $out);
    }
    layout_foot(); exit;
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
