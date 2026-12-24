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

## SaaS Multi-Tenant (Super Admin)
- Super Admin `superadmin / super123` (change immediately): creates businesses + their Admin
  accounts, monthly plan (fee + paid-until, record payment extends), permanent one-time plan,
  pause/activate, reset admin password, delete business, SaaS income, any-business backup.
- Each business Admin sees ONLY own data: every table has `business_id`, every query
  (list/edit/save/delete/print/reports/dashboard/ref-dropdowns/stock) is server-side scoped,
  and referenced records (customer/product/…) must belong to the same business.
- Paused/expired monthly business: login refused + existing sessions kicked on next request.
- Per-business backup: Admin → Backup downloads own SQL/JSON only (password hashes excluded);
  Super Admin can download any business from the Businesses page.
- Existing live DB upgrade: upload new files, run `install.php` once (idempotent migration:
  adds businesses/business_payments + business_id columns, backfills existing data to
  Business 1 permanent, seeds superadmin + demo paused Business 2/admin2), then delete install.php.
- Demo: Business 1 admin/admin123 (permanent), Business 2 admin2/admin123 (paused — login refused).
