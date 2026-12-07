# outsourced-manufacturing-management

🏭 Integrated Outsourced Manufacturing & Distribution Management System

Develop and verify assigned features on the responsible developer's branch. Avishka uses `work/avishka`, Vismal uses `work/vismal`, and Abishek uses `work/abhishek`. Use an explicitly approved feature branch when needed. Commit and push completed features to the responsible developer's branch after individual review.

Keep the shared authentication and dashboard foundation on `main`. Pull requests into `main` require explicit team approval during final integration. Coordinate shared schema changes and cross-module dependencies with the team, and preserve all approved targeted migrations in version control. Individual feature acceptance and final integration acceptance are separate milestones.

### Local PostgreSQL setup

1. Copy `.env.example` to `.env` if you don't already have one. Set your local PostgreSQL credentials in `.env`.
2. On a fresh database only, import `database/sql/IOMDMS_confirmed_schema.sql`. If your database already has `iomdms.system_users`, don't re-import the schema.
3. Run the targeted migrations by path.

    ```cmd
    php artisan migrate --path=database/migrations/2026_11_17_135029_add_fortify_columns_to_system_users_table.php
    php artisan migrate --path=database/migrations/2026_11_17_164143_create_password_reset_tokens_table.php
    php artisan migrate --path=database/migrations/2026_12_04_000000_add_status_to_net_types_table.php
    php artisan migrate --path=database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php
    php artisan migrate --path=database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php
    php artisan migrate --path=database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php
    php artisan migrate --path=database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php
    ```

Use the targeted paths above for this setup. If the starter migration already created `password_reset_tokens`, keep the existing table and confirm its migration status with the team before running the targeted password-reset migration.

For existing databases, see the [database upgrade instructions](database/sql/README.md), including the [StockItem discrepancy migration](database/sql/README.md#scrum-34-stockitem-discrepancies).
