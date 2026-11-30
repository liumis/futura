<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Laravel Cloud

1. Create an application in [Laravel Cloud](https://cloud.laravel.com) from this GitHub repository (`liumis/futura`), branch `main`.
2. Set the environment PHP runtime to **8.4** (General settings). Laravel 12 / Filament 5 will not build on 8.1.
3. Attach a MySQL database. Cloud injects `DB_*` — do not set `DB_CONNECTION=sqlite` in production.

### Local SQLite safety

`migrate:fresh`, `migrate:refresh`, and `db:wipe` are **blocked** against on-disk databases unless `ALLOW_DESTRUCTIVE_DB=true` in `.env`. When allowed, a copy is written to `database/backups/` first. Manual backup: `php artisan app:backup-sqlite`. PHPUnit uses `:memory:` and is not blocked.
3. Deploy command: `php artisan app:cloud-deploy-database`  
   This runs migrations, then imports `database/snapshots/prod-bootstrap.sql.gz` (current data as a MySQL dump) if that dump has not been imported yet. To reload a newer dump, set `PROD_BOOTSTRAP_FORCE=true` for one deploy, then remove it.
3b. Frontend theme: panels load `public/css/filament-admin-theme.css` (committed). After editing `resources/css/filament/admin/theme.css`, run `npm run build` (copies into `public/css/`) and commit that file. Do not rely on Cloud’s Vite output for the admin theme.
4. Environment variables:
   - `APP_KEY` — `php artisan key:generate --show`
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_URL` — the Cloud app URL (https)
   - `SESSION_SECURE_COOKIE=true`
   - `INTERNAL_PANEL_DOMAIN` / `CUSTOMER_PANEL_DOMAIN` — if using separate admin and customer hosts
   - `FILESYSTEM_DISK=s3` after attaching object storage (invoices and manual-import files)
5. Enable the **scheduler** and a **queue worker**.
6. Push to `main` deploys automatically. Health check: `/up`

### CI deploy gate (GitHub Actions)

The workflow in `.github/workflows/deploy.yml` runs tests on every push/PR to `main`, then triggers a Laravel Cloud deploy hook when tests pass.

1. In Laravel Cloud → **Settings → Deployments**, enable **Deploy hook** and copy the URL.
2. In GitHub → **liumis/futura → Settings → Secrets and variables → Actions**, add:
   - `LARAVEL_CLOUD_DEPLOY_HOOK` = your deploy hook URL
3. To avoid **double deploys**, disable **Push to deploy** in Cloud and rely on the hook after CI passes.
4. Cloud still runs `php artisan app:cloud-deploy-database` (migrations) as your **Deploy command**.

If the secret is missing, tests still run but deploy is skipped (push-to-deploy can remain enabled until the secret is added).

### Sync color images to production storage (S3)

Swatches are on **futuratextiles.eu** collection pages and can be pulled straight into S3 from Cloud. You also have a full local copy under `storage/app/public/colors/` (145 files).

**On Laravel Cloud** (after attaching object storage and `FILESYSTEM_DISK=s3`):

```bash
php artisan colors:scrape-images --force
```

This downloads ~142/145 swatches directly into the bucket. Three colors are not on the website (agnona 103/108, paloma 107).

To rebuild **small web-safe thumbs** from files already in the bucket (no scrape):

```bash
php artisan colors:regenerate-thumbs
```

To fill **only missing** files (packaged fallbacks + website, no full re-scrape):

```bash
php artisan colors:fill-missing
php artisan colors:regenerate-thumbs
```

**From your PC** (to fill gaps or upload all 145 without scraping), copy Cloud `AWS_*` credentials into local `.env`, then:

```bash
php artisan app:sync-color-images --source-disk=public --target-disk=s3 --prefix=colors --scan-filesystem --only-missing
```

Do **not** run `app:sync-color-images` on Cloud — it has no local files under `storage/app/public`.
