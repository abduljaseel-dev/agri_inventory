# Agriculture Inventory Management System

A web-based inventory management application designed to manage agricultural input stocks across the Agriculture Department, Zones, and Sub-depots.

## About the Project

The Agriculture Inventory Management System helps manage agricultural stock records, monthly stock submissions, stock movements, expiry monitoring, and inventory alerts.

The system provides role-based access for administrators, Zone users, and Sub-depot users to improve inventory tracking, reporting, and accountability.

## Key Features

### 1. Admin Module
- Admin dashboard and inventory overview.
- Manage Zones and monitor submissions.
- View monthly stock reports.
- Monitor low-stock alerts.
- Configure minimum stock thresholds.
- View audit logs and notifications.
- Monitor expiry alerts.
- Generate inventory reports and exports.
- Manage submission reopening.

### 2. Zone Module
- Zone dashboard.
- Manage Sub-depot accounts.
- Set initial Sub-depot passwords.
- Monitor Sub-depot stock submissions.
- Submit monthly stock reports.
- Track stock expiry.
- Review and manage expiry-related requests.
- Request reopening of submitted reports.

### 3. Sub-depot Module
- Sub-depot dashboard.
- Submit monthly stock details.
- View previous submissions.
- Track expiry-related stock alerts.
- Request authorised resolution of expired stock.
- Change account password.

### 4. Inventory Management
- Monthly opening and closing stock tracking.
- Automatic carry-forward of previous closing balances.
- FIFO (First In, First Out) stock batch tracking.
- Expiry date monitoring.
- Low-stock notifications.
- Expired and soon-to-expire stock identification.
- Stock reconciliation and reporting.

## Technology Stack

- **Backend:** PHP
- **Database:** MySQL / MariaDB
- **Frontend:** HTML5, CSS3, JavaScript
- **Development Environment:** XAMPP
- **Database Management:** phpMyAdmin
- **Version Control:** Git and GitHub

## Project Structure

```text
agri_inventory/
│
├── admin/
├── auth/
├── config/
├── database/
├── includes/
├── scripts/
├── storage/
├── sub_depo/
├── zone/
│
├── expiry_service.php
├── stock_batch_service.php
├── sub_depot_stock_batch_service.php
├── zone_stock_batch_service.php
├── stock_row_style.php
├── cron-expiry-reminders.php
├── index.php
└── README.md
```

## Installation and Setup

1. Install XAMPP on your computer.
2. Clone or download this repository into the XAMPP `htdocs` directory.
3. Create a MySQL database named `agri_inventory`.
4. Import your separately maintained database SQL backup.
5. Configure the database connection in `config/db.php`.
6. Start Apache and MySQL from the XAMPP Control Panel.
7. Open the application in your browser:

```text
http://localhost/agri_inventory/
```

## Security Notes

- Database credentials and backup keys should never be committed to GitHub.
- Database backups and private data should be stored securely.
- Configure appropriate user permissions and access controls.

## Project Status

**Development and Testing**

The system is being developed and tested in a local XAMPP environment.

## Developer

**Abdul Jaseel**

GitHub: https://github.com/abduljaseel-dev

---

*Agriculture Inventory Management System — PHP & MySQL*
