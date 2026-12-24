# Enterprise ERP

Manual PHP/MySQL ERP by Morning-IT (original code, no CMS).
Modules: Dashboard, Sales (entry/record/return/quotation/stock/price list/customer due & history),
Purchase (entry/record/return/assets/supplier due/reorder), Accounts (expense/income/bank/
customer & supplier payment/heads/bank accounts/cheques pending-dishonour-paid),
HR (salary/employee/designation/department/active-deactive), Reports summary + product ledger,
Administration (SMS log, products, multi-barcode, damage, transfer/received,
customer/supplier/category/unit/area), Profile.

## Deploy (enterprise.morningit.org)
1. Create subdomain + MySQL database/user in hosting panel.
2. Upload files to the subdomain folder.
3. Copy `config/config.example.php` to `config/config.php`, set DB credentials.
4. Visit `install.php` once (idempotent), then **delete install.php**.
5. Login `admin / admin123`, change password in Profile immediately.

Stock updates automatically on sale/purchase/return/damage/transfer.
Totals, VAT/TAX, due and salary net are calculated server-side.
Fully responsive; tables scroll horizontally on mobile, text never breaks layout.
