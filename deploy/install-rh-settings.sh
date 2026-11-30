#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060001_create_rh_rules.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060002_create_rh_records.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060003_create_rh_payroll.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060004_link_rh_employees_to_users.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060005_create_rh_payroll_periods.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060006_create_rh_holiday_calendars.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060007_add_rh_contract_review.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060008_queue_existing_rh_leave_review.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060009_create_rh_integrations.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_27_060010_add_rh_employee_profile.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_30_180001_add_rh_branch_registration.php" --force
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T api-preview php artisan migrate --path="database/migrations/2026_11_30_190001_create_rh_contract_types.php" --force
