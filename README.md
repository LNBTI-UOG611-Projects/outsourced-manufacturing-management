# outsourced-manufacturing-management

🏭 Integrated Outsourced Manufacturing & Distribution Management System

Team members should make changes on their own branches and open a pull request into `main` when ready for review.

### Local PostgreSQL setup for authentication

1. Copy `.env.example` to `.env` if you don't already have one. Set your local PostgreSQL credentials in `.env`.
2. On a fresh database only, import `database/sql/IOMDMS_confirmed_schema.sql`. If your database already has `iomdms.system_users`, don't re-import the schema.
3. Run the seven targeted migrations by path:

    ```cmd
    php artisan migrate --path=database/migrations/2026_11_17_135029_add_fortify_columns_to_system_users_table.php
    php artisan migrate --path=database/migrations/2026_11_17_164143_create_password_reset_tokens_table.php
    php artisan migrate --path=database/migrations/2026_12_04_000000_add_status_to_net_types_table.php
    php artisan migrate --path=database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php
    php artisan migrate --path=database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php
    php artisan migrate --path=database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php
    php artisan migrate --path=database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php
    ```

For this setup, don't run plain `php artisan migrate`. The original Laravel starter migration also creates `password_reset_tokens`. If that table already exists because you previously ran the starter migration, don't run the second command or drop the table. Check with the team first.
