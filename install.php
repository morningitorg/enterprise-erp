<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';
// Idempotent installer: safe to re-run. Delete this file after deployment.
header('Content-Type: text/plain; charset=utf-8');
try {
    $pdo = db();
    $sql = file_get_contents(__DIR__ . '/database/schema.sql');
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (str_starts_with($stmt, '--')) {
            $lines = array_filter(explode("\n", $stmt),
                fn($l) => !str_starts_with(trim($l), '--'));
            $stmt = trim(implode("\n", $lines));
            if ($stmt === '') continue;
        }
        $pdo->exec($stmt);
    }
    // Admin user (only if missing — never resets an existing password)
    $st = $pdo->prepare('SELECT id FROM users WHERE username=?');
    $st->execute(['admin']);
    if (!$st->fetch()) {
        $st = $pdo->prepare('INSERT INTO users (username,password_hash,name,role) VALUES (?,?,?,?)');
        $st->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT), 'Admin', 'admin']);
        echo "Admin created: admin / admin123 (change it after first login)\n";
    } else {
        echo "Admin already exists, password unchanged.\n";
    }
    // Demo seed (only when tables are empty)
    $seed = function (string $table, array $row) use ($pdo): int {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        if ($n > 0) return 0;
        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $st = $pdo->prepare("INSERT INTO $table ($cols) VALUES ($marks)");
        $st->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    };
    $today = today_bd();
    $cat = $seed('categories', ['name' => 'General']);
    $unit = $seed('units', ['name' => 'Pcs']);
    $seed('areas', ['name' => 'Rohanpur']);
    $seed('departments', ['name' => 'Sales']);
    $seed('designations', ['name' => 'Manager']);
    $seed('account_heads', ['name' => 'Office Expense', 'type' => 'expense']);
    $seed('bank_accounts', ['bank_name' => 'Demo Bank', 'account_no' => '0000000000',
        'branch' => 'Rohanpur', 'opening_balance' => 0]);
    $cust = $seed('customers', ['name' => 'Demo Customer', 'phone' => '01700000000',
        'opening_due' => 0, 'address' => 'Rohanpur']);
    $supp = $seed('suppliers', ['name' => 'Demo Supplier', 'phone' => '01800000000',
        'opening_due' => 0, 'address' => 'Dhaka']);
    $prod = $seed('products', ['name' => 'Demo Product', 'code' => 'DEMO-001',
        'category_id' => $cat ?: null, 'unit_id' => $unit ?: null,
        'purchase_price' => 800, 'sale_price' => 1000, 'stock' => 100, 'reorder_level' => 10]);
    $seed('employees', ['name' => 'Demo Employee', 'phone' => '01900000000',
        'join_date' => $today, 'basic_salary' => 20000, 'status' => 'active']);
    if ($cust && $prod) {
        $seed('sales', ['date' => $today, 'customer_id' => $cust, 'product_id' => $prod,
            'qty' => 2, 'unit_price' => 1000, 'discount' => 0, 'vat_percent' => 0,
            'tax_percent' => 0, 'transport' => 0, 'cash_paid' => 1500, 'bank_paid' => 0,
            'subtotal' => 2000, 'vat_amount' => 0, 'tax_amount' => 0,
            'total' => 2000, 'paid' => 1500, 'due' => 500, 'note' => 'Demo sale']);
        $pdo->exec('UPDATE products SET stock = stock - 2 WHERE id = ' . (int)$prod);
    }
    if ($supp && $prod) {
        $seed('purchases', ['date' => $today, 'supplier_id' => $supp, 'product_id' => $prod,
            'qty' => 10, 'unit_price' => 800, 'discount' => 0, 'vat_percent' => 0,
            'tax_percent' => 0, 'transport' => 0, 'cash_paid' => 8000, 'bank_paid' => 0,
            'subtotal' => 8000, 'vat_amount' => 0, 'tax_amount' => 0,
            'total' => 8000, 'paid' => 8000, 'due' => 0, 'note' => 'Demo purchase']);
        $pdo->exec('UPDATE products SET stock = stock + 10 WHERE id = ' . (int)$prod);
    }
    echo "Install complete. DELETE install.php now, then open index.php\n";
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Install failed: ' . $ex->getMessage() . "\n";
    echo "Check config/config.php database credentials first.\n";
}
