Negros Power — Inventory System
=================================

Overview
--------
This repository contains the web-based Inventory system used by Negros Power (an electric company in the Philippines). It is a lightweight PHP/MySQL application intended to track items, issued records, and administrative actions.

Quick Start (XAMPP)
--------------------
1. Install XAMPP (Apache + PHP + MySQL) and start Apache & MySQL.
2. Copy the entire NegrosPower folder into your XAMPP `htdocs` directory.
3. Import the database schema and seed data using the SQL files in the `sql/` folder. A typical order:
   - `sql/001_create_tables.sql`
   - `sql/003_create_admins.sql` (if present)
   - `sql/002_seed_issued.sql` and/or `sql/negrospower2.sql` for sample data
4. Update database credentials in `config.php` to match your local MySQL user.
5. Open a browser and visit: `http://localhost/NegrosPower/` (or the folder name you used).

Files of Interest
-----------------
- `config.php`: Database connection and basic config.
- `index.php`, `login.php`, `dashboard.php`: Entry points and main UI.
- `sql/`: Database creation and seed scripts.
- `inc/`: Included helpers and session handling.
- `tools/`: Utilities and maintenance scripts used by administrators.

Basic Usage
-----------
- Admins can log in via `login.php` and manage items, issued records, and admin logs.
- Use `tools/` scripts sparingly and only when you understand their purpose — some modify the database.

Development Notes
-----------------
- PHP 7.4+ or PHP 8.x is recommended.
- Keep regular backups of the `sql/` exports and the `uploads/` directory.
- Application logs are in the `logs/` folder. Check them if something fails.
 - Note: In `issued_actions.php` the variable `$det` may be undefined on some code paths by design; it is produced only when `detect_cat_view()` runs. It's used for logging and redirect decisions, so avoid removing or changing it without reviewing the detection logic. See [issued_actions.php](issued_actions.php#L1479-L1485).

Support & Contribution
----------------------
For questions or changes, contact the internal IT/Inventory team owner responsible for Negros Power. This repository is intended for internal use — coordinate with your admin before pushing changes to production.

License
-------
Proprietary — internal use for Negros Power.

Change Log
----------
See the `sql/` folder and `tools/` scripts for utility changes. Update this README when making structural or configuration changes.
