<?php
// Module definitions: key => [label, group, table, fields, search columns]
// Field: [type, label, required?]  type: text|number|date|textarea|select:a,b|ref:table
function erp_modules(): array {
    return [
    // Sales
    'sales' => ['Sales Entry','Sales','sales',[
        'date'=>['date','Date',1],'customer_id'=>['ref:customers','Customer',1],
        'product_id'=>['ref:products','Product',1],'qty'=>['number','Qty',1],
        'unit_price'=>['number','Unit Price',1],'discount'=>['number','Discount'],
        'vat_percent'=>['number','VAT %'],'tax_percent'=>['number','TAX %'],
        'transport'=>['number','Transport Cost'],'cash_paid'=>['number','Cash Paid'],
        'bank_paid'=>['number','Bank Paid'],'note'=>['textarea','Note']],['note']],
    'sale_returns' => ['Sales Return','Sales','sale_returns',[
        'date'=>['date','Date',1],'customer_id'=>['ref:customers','Customer',1],
        'product_id'=>['ref:products','Product',1],'qty'=>['number','Qty',1],
        'amount'=>['number','Return Amount',1],'reason'=>['text','Reason']],['reason']],
    'quotations' => ['Quotation','Sales','quotations',[
        'date'=>['date','Date',1],'customer_id'=>['ref:customers','Customer',1],
        'product_id'=>['ref:products','Product',1],'qty'=>['number','Qty',1],
        'unit_price'=>['number','Unit Price',1],'discount'=>['number','Discount'],
        'vat_percent'=>['number','VAT %'],'valid_until'=>['date','Valid Until'],
        'note'=>['textarea','Note']],['note']],
    // Purchase
    'purchases' => ['Purchase Entry','Purchase','purchases',[
        'date'=>['date','Date',1],'supplier_id'=>['ref:suppliers','Supplier',1],
        'product_id'=>['ref:products','Product',1],'qty'=>['number','Qty',1],
        'unit_price'=>['number','Unit Price',1],'discount'=>['number','Discount'],
        'vat_percent'=>['number','VAT %'],'tax_percent'=>['number','TAX %'],
        'transport'=>['number','Transport Cost'],'cash_paid'=>['number','Cash Paid'],
        'bank_paid'=>['number','Bank Paid'],'note'=>['textarea','Note']],['note']],
    'purchase_returns' => ['Purchase Return','Purchase','purchase_returns',[
        'date'=>['date','Date',1],'supplier_id'=>['ref:suppliers','Supplier',1],
        'product_id'=>['ref:products','Product',1],'qty'=>['number','Qty',1],
        'amount'=>['number','Return Amount',1],'reason'=>['text','Reason']],['reason']],
    'assets' => ['Asset Entry','Purchase','assets',[
        'date'=>['date','Date',1],'name'=>['text','Asset Name',1],
        'qty'=>['number','Qty'],'amount'=>['number','Amount',1],
        'supplier_id'=>['ref:suppliers','Supplier'],'note'=>['textarea','Note']],['name']],
    // Accounts
    'expenses' => ['Expense','Accounts','expenses',[
        'date'=>['date','Date',1],'head_id'=>['ref:account_heads','Account Head'],
        'amount'=>['number','Amount',1],'method'=>['select:cash,bank,cheque','Method'],
        'note'=>['textarea','Note']],['note']],
    'incomes' => ['Income','Accounts','incomes',[
        'date'=>['date','Date',1],'head_id'=>['ref:account_heads','Account Head'],
        'amount'=>['number','Amount',1],'method'=>['select:cash,bank,cheque','Method'],
        'note'=>['textarea','Note']],['note']],
    'bank_transactions' => ['Bank Transaction','Accounts','bank_transactions',[
        'date'=>['date','Date',1],'bank_account_id'=>['ref:bank_accounts','Bank Account',1],
        'type'=>['select:deposit,withdraw,transfer','Type',1],
        'amount'=>['number','Amount',1],'note'=>['textarea','Note']],['note']],
    'customer_payments' => ['Customer Payment','Accounts','customer_payments',[
        'date'=>['date','Date',1],'customer_id'=>['ref:customers','Customer',1],
        'amount'=>['number','Amount',1],'method'=>['select:cash,bank,cheque','Method'],
        'note'=>['textarea','Note']],['note']],
    'supplier_payments' => ['Supplier Payment','Accounts','supplier_payments',[
        'date'=>['date','Date',1],'supplier_id'=>['ref:suppliers','Supplier',1],
        'amount'=>['number','Amount',1],'method'=>['select:cash,bank,cheque','Method'],
        'note'=>['textarea','Note']],['note']],
    'account_heads' => ['Account Head','Accounts','account_heads',[
        'name'=>['text','Head Name',1],'type'=>['select:income,expense','Type']],['name']],
    'bank_accounts' => ['Bank Account','Accounts','bank_accounts',[
        'bank_name'=>['text','Bank Name',1],'account_no'=>['text','Account No'],
        'branch'=>['text','Branch'],'opening_balance'=>['number','Opening Balance']],['bank_name','account_no']],
    'cheques' => ['Cheque Entry','Accounts','cheques',[
        'date'=>['date','Issue Date',1],'party'=>['text','Party Name',1],
        'bank_name'=>['text','Bank'],'cheque_no'=>['text','Cheque No'],
        'amount'=>['number','Amount',1],'cheque_date'=>['date','Cheque Date',1],
        'direction'=>['select:received,given','Direction'],
        'status'=>['select:pending,paid,dishonoured','Status']],['party','cheque_no']],
    // HR
    'employees' => ['Employee','HR','employees',[
        'name'=>['text','Name',1],'phone'=>['text','Phone'],'email'=>['text','Email'],
        'department_id'=>['ref:departments','Department'],
        'designation_id'=>['ref:designations','Designation'],
        'join_date'=>['date','Join Date'],'basic_salary'=>['number','Basic Salary'],
        'status'=>['select:active,deactive','Status'],'address'=>['textarea','Address']],['name','phone']],
    'designations' => ['Designation','HR','designations',[
        'name'=>['text','Designation',1]],['name']],
    'departments' => ['Department','HR','departments',[
        'name'=>['text','Department',1]],['name']],
    'salary_payments' => ['Salary Payment','HR','salary_payments',[
        'date'=>['date','Date',1],'employee_id'=>['ref:employees','Employee',1],
        'month'=>['text','Month (YYYY-MM)',1],'basic'=>['number','Basic'],
        'allowance'=>['number','Allowance'],'deduction'=>['number','Deduction'],
        'method'=>['select:cash,bank','Method'],'note'=>['textarea','Note']],['month']],
    // Administration
    'products' => ['Product','Administration','products',[
        'name'=>['text','Product Name',1],'code'=>['text','Code / Barcode'],
        'category_id'=>['ref:categories','Category'],'unit_id'=>['ref:units','Unit'],
        'purchase_price'=>['number','Purchase Price'],'sale_price'=>['number','Sale Price'],
        'stock'=>['number','Stock'],'reorder_level'=>['number','Reorder Level']],['name','code']],
    'categories' => ['Category','Administration','categories',[
        'name'=>['text','Category',1]],['name']],
    'units' => ['Unit','Administration','units',[
        'name'=>['text','Unit',1]],['name']],
    'areas' => ['Area','Administration','areas',[
        'name'=>['text','Area',1]],['name']],
    'customers' => ['Customer','Administration','customers',[
        'name'=>['text','Customer Name',1],'phone'=>['text','Phone'],
        'email'=>['text','Email'],'area_id'=>['ref:areas','Area'],
        'opening_due'=>['number','Opening Due'],'address'=>['textarea','Address']],['name','phone']],
    'suppliers' => ['Supplier','Administration','suppliers',[
        'name'=>['text','Supplier Name',1],'phone'=>['text','Phone'],
        'email'=>['text','Email'],'area_id'=>['ref:areas','Area'],
        'opening_due'=>['number','Opening Due'],'address'=>['textarea','Address']],['name','phone']],
    'damages' => ['Damage Entry','Administration','damages',[
        'date'=>['date','Date',1],'product_id'=>['ref:products','Product',1],
        'qty'=>['number','Qty',1],'amount'=>['number','Amount'],
        'reason'=>['text','Reason']],['reason']],
    'transfers' => ['Stock Transfer','Administration','transfers',[
        'date'=>['date','Date',1],'product_id'=>['ref:products','Product',1],
        'qty'=>['number','Qty',1],'from_branch'=>['text','From Branch'],
        'to_branch'=>['text','To Branch'],
        'status'=>['select:pending,received','Status']],['from_branch','to_branch']],
    'sms_log' => ['SMS','Administration','sms_log',[
        'date'=>['date','Date',1],'phone'=>['text','Phone',1],
        'message'=>['textarea','Message',1],
        'status'=>['select:queued,sent,failed','Status']],['phone','message']],
    ];
}
// Computed columns per module (stored, not in form)
function erp_computed(string $m, array $d): array {
    if ($m === 'sales' || $m === 'purchases') {
        $sub = num($d['qty'] ?? 0) * num($d['unit_price'] ?? 0);
        $vat = $sub * num($d['vat_percent'] ?? 0) / 100;
        $tax = $sub * num($d['tax_percent'] ?? 0) / 100;
        $total = $sub - num($d['discount'] ?? 0) + $vat + $tax + num($d['transport'] ?? 0);
        $paid = num($d['cash_paid'] ?? 0) + num($d['bank_paid'] ?? 0);
        return ['subtotal'=>$sub,'vat_amount'=>$vat,'tax_amount'=>$tax,
                'total'=>max(0,$total),'paid'=>$paid,'due'=>max(0,$total-$paid)];
    }
    if ($m === 'quotations') {
        $sub = num($d['qty'] ?? 0) * num($d['unit_price'] ?? 0);
        $vat = $sub * num($d['vat_percent'] ?? 0) / 100;
        return ['subtotal'=>$sub,'vat_amount'=>$vat,
                'total'=>max(0,$sub - num($d['discount'] ?? 0) + $vat)];
    }
    if ($m === 'salary_payments') {
        return ['net'=>num($d['basic'] ?? 0) + num($d['allowance'] ?? 0) - num($d['deduction'] ?? 0)];
    }
    return [];
}
// Stock delta: module => sign applied to qty (0 = none)
function erp_stock_sign(string $m): int {
    $map = ['sales'=>-1,'sale_returns'=>1,'purchases'=>1,'purchase_returns'=>-1,
            'damages'=>-1,'transfers'=>-1];
    return $map[$m] ?? 0;
}
