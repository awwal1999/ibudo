# Landlord Platform

Laravel 13 + Inertia React app for landlords to manage tenants and collect rent.

Docs: `docs/superpowers/specs/` (design), `docs/superpowers/plans/` (implementation plans).

## Local setup

```bash
docker compose up -d          # Postgres 17 (landlord + landlord_testing)
composer setup                # install, .env, key, migrate, npm build
php artisan db:seed           # roles
composer dev                  # app + vite + queue + logs
```

SMS codes are written to `storage/logs/laravel.log` locally (`SMS_DRIVER=log`).

## Checks

```bash
composer test                 # pint, larastan, phpunit
npm run check && npm run types:check
```
