#!/usr/bin/env bash
# Creates a fresh Laravel app, installs the packages and copies the Smart Attendance code into it.
# Usage:  ./setup.sh [app-folder-name]
# Needs: PHP 8.3+, Composer, Node 20+, npm. Run it on your own computer (not as root).
set -euo pipefail

APP_DIR="${1:-smart-attendance}"
HERE="$(cd "$(dirname "$0")" && pwd)"

echo "==> Creating Laravel project in ./$APP_DIR"
composer create-project laravel/laravel "$APP_DIR" --prefer-dist --no-interaction
cd "$APP_DIR"

echo "==> Installing Breeze (login, password reset, profile)"
composer require laravel/breeze --dev --no-interaction
php artisan breeze:install blade --no-interaction

echo "==> Installing packages"
composer require spatie/laravel-permission maatwebsite/excel barryvdh/laravel-dompdf simplesoftwareio/simple-qrcode --no-interaction
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --no-interaction

echo "==> Copying Smart Attendance code"
cp -R "$HERE/overlay/." .
cp "$HERE/PROMPT.md" ./PROMPT.md
cp "$HERE/README.md" ./README_SMART_ATTENDANCE.md

echo "==> Configuring .env"
set_env() {
  local key="$1" value="$2"
  if grep -q "^${key}=" .env; then
    sed -i.bak "s|^${key}=.*|${key}=${value}|" .env
  else
    echo "${key}=${value}" >> .env
  fi
}
set_env APP_NAME '"Smart Attendance"'
set_env APP_TIMEZONE 'Asia/Kuala_Lumpur'
set_env SESSION_LIFETIME '43200'   # 30 days, so employees stay logged in between the morning and evening scan
rm -f .env.bak

echo "==> Closing public registration (employees are created by admins only)"
# The GET route spans two lines (->name('register') is on the next line), so delete the range.
sed -i.bak "/Route::get('register'/,/->name('register');/d;/Route::post('register'/d;/RegisteredUserController/d" routes/auth.php
rm -f routes/auth.php.bak app/Http/Controllers/Auth/RegisteredUserController.php resources/views/auth/register.blade.php tests/Feature/Auth/RegistrationTest.php

echo "==> Making APP_TIMEZONE work (Laravel 12 hard-codes UTC in config/app.php)"
sed -i.bak "s/'timezone' => 'UTC',/'timezone' => env('APP_TIMEZONE', 'UTC'),/" config/app.php
rm -f config/app.php.bak
if grep -q "'register'" routes/auth.php; then
  echo "!! Could not remove the register routes automatically. Delete them from routes/auth.php by hand." >&2
fi

echo "==> Migrating and seeding"
php artisan migrate --seed --no-interaction

echo "==> Building assets"
npm install
npm run build

echo
echo "Done. Start it with:  cd $APP_DIR && php artisan serve"
echo "Demo logins (local only, password is 'password'): superadmin@example.com, hr@example.com, manager@example.com, employee@example.com"
echo "Change these passwords before using real data."
