# ParcelFlow — Parcel Delivery and Shipment Tracking

ParcelFlow is a PHP/MySQL prototype for the Regional Courier Company scenario in the IT30 midterm brief. It replaces a flat shipment sheet with linked sender, shipment, parcel, recipient, and tracking-event records; riders are represented as user accounts.

## What is included

- Rider registration, sign-in, and sign-out.
- Rider profile IDs and active status are stored directly in `users`; shipments reference the rider account.
- One sign-in form for admins and riders; the account role is recognized after authentication.
- Rider dashboard limited to active shipments assigned to that rider.
- Admin operations dashboard with shipment totals, latest shipment status, and shipment creation.
- Multiple parcels per shipment.
- A chronological, append-only tracking timeline; the latest scan determines the displayed status.
- A public project overview with the assigned business problem, five business rules, and a privacy-conscious preview of the six supplied sample shipments.
- A step-by-step UNF, 1NF, 2NF, and 3NF walkthrough with primary keys, foreign keys, and an example based on TRK-101.
- A simple, beginner-friendly layout using basic colors, readable forms, and plain tables.
- Admin-only tracking updates. A `Delivered` event is final.
- Prepared SQL statements, password hashing, CSRF protection, session ID rotation, output escaping, and server-side role checks.
- The six sample shipments from the supplied spreadsheet.
- Database design, 3NF explanation, ERD, and presentation-ready slide outline in `docs/`.

This is a class prototype, not a production courier platform. It does not include live GPS, payment processing, SMS/email notifications, or production hosting controls.

## Run locally with XAMPP

1. Start Apache and MySQL from the XAMPP Control Panel.
2. Open phpMyAdmin at `http://localhost/phpmyadmin`.
3. For a fresh install, import `database/schema.sql`; it creates or uses the `try4` database and inserts the sample shipments.
4. Import `database/advanced-sql.sql` after the base schema (and any rider migrations) to add the audit tables, stored procedures, functions, and tracking/business-rule triggers.
5. For an existing install, do not re-import the schema. Run `database/rider-role-migration.sql` once to add rider accounts, then `database/rider-user-migration.sql` once to move rider profiles into `users`. If you already ran the first migration, run only the second.
6. If your local MySQL root account uses a password or a different host, update the constants in `config.php`.
7. Open `http://localhost/Try/` (or the matching folder URL if you placed this project elsewhere).

The application targets PHP 8.0+ and MySQL/MariaDB with PDO MySQL enabled.

## Deploy on Railway

The included `Dockerfile` builds the PHP app with PDO MySQL and configures Apache to listen on Railway's `PORT`.

1. Create a Railway project with a MySQL service, then deploy this project as a separate service.
2. In the app service, add references to the MySQL service's `MYSQLHOST`, `MYSQLPORT`, `MYSQLDATABASE`, `MYSQLUSER`, and `MYSQLPASSWORD` variables. `config.php` reads these automatically; local XAMPP defaults remain available when they are unset.
3. Import your existing database into the Railway MySQL service using Railway's database connection details. Export/import the database directly; do not commit a database dump or paste database credentials into source files.
4. If setting up a fresh database instead, import `database/schema.sql` followed by `database/advanced-sql.sql`. The schema script creates the `try4` database; ensure the Railway MySQL user can create it and that `MYSQLDATABASE` is set to `try4`.
5. Before making the app public, replace the demonstration account passwords and remove any data you do not intend to publish.

Railway deployment and database import are manual: this project has not been uploaded, and no database data or credentials have been sent to Railway.

## Demo accounts

| Role | Email | Password |
|---|---|---|
| Operations admin | `admin@gmail.com` | `12345678` |
| Rider — Ian Teo | `ian@rider.test` | `Demo123!` |
| Rider — Kira Paz | `kira@rider.test` | `Demo123!` |
| Rider — Oli Cruz | `oli@rider.test` | `Demo123!` |

These are local demonstration credentials only. Remove or change them before sharing the application or deploying it.

## Try the prototype

1. Use the shared **Sign in** form with the admin account `admin@gmail.com`.
2. Open a shipment such as `TRK-101` to see the scan history.
3. Add a newer scan; try `Delivered` to see the final-delivery behavior.
4. Create a shipment by typing the sender name, destination, and rider, plus one or more comma-separated parcel weights. Sender records are created automatically; parcel IDs are generated automatically too.
5. Sign out and use the same sign-in form with a rider account. Riders see only their assigned, undelivered shipments.
6. Register a rider account to try the signup flow. An admin can assign shipments to the new rider.

Sample rows are based on the provided spreadsheet. The admin and rider dashboards calculate current status from the newest event, rather than storing a second status value that can become inconsistent. Existing customer accounts are retained as legacy database records by the migration and are no longer able to sign in.

## Database files

- `database/schema.sql` creates the normalized schema and demo data.
- `database/advanced-sql.sql` adds stored procedures, SQL functions, audit tables, and tracking-enforcement triggers.
- `database/rider-role-migration.sql` upgrades an older database to rider accounts and assignments.
- `database/rider-user-migration.sql` moves rider profiles into `users` and removes the separate `riders` table.
- `docs/project-design.md` contains the business rules, normalization walkthrough, ERD, and security/RBAC notes.
- `docs/delivery-design.md` adds a delivery-focused product design covering goals, workflow, architecture, and rollout.
- `docs/presentation.md` contains slide-ready content for the requested PowerPoint presentation.
