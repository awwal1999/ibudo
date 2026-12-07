# Landlord Platform

Laravel 13 + Inertia React app for landlords to manage tenants and collect rent.

Docs: `docs/superpowers/specs/` (design), `docs/superpowers/plans/` (implementation plans).

## Local setup

```bash
docker compose up -d          # Postgres 17 (landlord + landlord_testing)
composer setup                # install, .env, key, migrate, npm build
php artisan db:seed           # demo landlord user
composer dev                  # app + vite + queue + logs
```

Roles are created by a data migration (`php artisan migrate`), not by the seeder.

Seeded login (`db:seed`): phone `08000000001` (`+2348000000001`), password `password`.

The `landlord_testing` DB init script only runs on a fresh volume; run `docker compose down -v` to recreate it.

SMS codes are written to `storage/logs/laravel.log` locally (`SMS_DRIVER=log`).

## Checks

```bash
composer test                 # pint, larastan, phpunit
npm run check && npm run types:check
```
