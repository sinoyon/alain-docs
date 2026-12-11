# AL AiN Docs

AL AiN's internal documentation platform, live at **https://docs.alaintesting.com.my**.

Content is organised as **Shelves → Books → Chapters → Pages**. It has a WYSIWYG and a Markdown editor,
page revisions, search, tags, comments, attachments, roles and permissions, and exports (PDF, HTML, Markdown).

It is built on the open-source [BookStack](https://www.bookstackapp.com) (MIT licence, see [LICENSE](LICENSE)),
with the in-house changes listed [below](#in-house-changes).

---

## Tech stack

| Part | Technology |
|---|---|
| Backend | PHP 8.2, Laravel 13 |
| Database | MySQL / MariaDB |
| Frontend | TypeScript / JavaScript (esbuild), SCSS (sass), CodeMirror |
| Hosting | cPanel (MSC Hosting), deployed automatically by GitHub Actions |

## Run it locally (XAMPP)

Requirements: XAMPP with PHP 8.2 and MySQL/MariaDB running, Node.js 22+, and Composer
(`composer.phar` works too: `C:\xampp\php\php.exe composer.phar ...`).

**Quick way:** with MySQL running in XAMPP, run this from the project folder. It does steps 1–4 below,
finds XAMPP on C: or D:, and is safe to run again (it never overwrites your `.env`):

```powershell
powershell -ExecutionPolicy Bypass -File dev\setup-local.ps1
```

Add `-WithTestDb` to also prepare the test database. That needs PHP 8.3+ for the tests
(e.g. unzipped to `D:\php83`, see the script's help). Then run the tests with
`D:\php83\php.exe vendor\bin\phpunit`. A few tests fail only on Windows (line endings, file locks);
the PR check runs them on Linux.

Or do it by hand:
1. **Create a database**, e.g. `bookstack_local` (utf8mb4), in phpMyAdmin or MySQL.
2. **Install and configure:**
   ```bash
   composer install --ignore-platform-reqs
   C:\xampp\php\php.exe dev\deploy\patch-php82.php
   npm install
   npm run build
   copy .env.example .env
   ```
3. **Edit `.env`:** set `APP_URL=http://localhost:8000` and the `DB_*` values
   (XAMPP default: `DB_USERNAME=root`, empty `DB_PASSWORD`).
4. **Set up the app:**
   ```bash
   C:\xampp\php\php.exe artisan key:generate
   C:\xampp\php\php.exe artisan migrate
   C:\xampp\php\php.exe artisan serve
   ```
5. Open **http://localhost:8000** and log in with `admin@admin.com` / `password`.
   Use exactly the address in `APP_URL`: `artisan serve` prints `http://127.0.0.1:8000`, but logging in there
   just returns you to the login page, because the browser treats the two addresses as different sites.

Use `npm run dev` to rebuild CSS/JS automatically while you work.

**Troubleshooting**

- XAMPP installed somewhere else (e.g. `D:\xampp`)? Use that path, or just `php` if it's on your PATH.
- PowerShell says *running scripts is disabled* for `npm`? Use `npm.cmd` instead (e.g. `npm.cmd install`).
- `npm install` changed `package-lock.json`? Don't commit that: run `git restore package-lock.json`,
  or install with `npm ci`, which never changes it.
- *Access denied for user 'forge'*: there's no `.env` file yet (step 2).
- Errors are logged in `storage/logs/laravel.log`.

> **After every `composer install` or `composer update`, run `dev\deploy\patch-php82.php` again.**
> The libraries target PHP 8.3. The patch makes them run on PHP 8.2 (see [In-house changes](#in-house-changes)).

## Development workflow

`main` is protected and **every merge into `main` deploys to production automatically**.

1. Create a branch from `main`: `git checkout -b feature/short-description`
2. Commit your changes and push the branch.
3. Open a **pull request** into `main`. The **PR build check** runs automatically: it builds the app
   and verifies it runs on PHP 8.2.
4. Get **one approval** from a reviewer.
5. **Merge.** The **Deploy to cPanel** workflow publishes it, usually within 2–3 minutes.
   Check the **Actions** tab: green means it's live.

To undo a change that broke production, revert its merge commit in a new PR and merge it.

**Code only goes through Git.** Content (books, pages, users, uploaded images) lives in each environment's
own database and upload folders. Local and production content are separate.

## Deployment

Merges into `main` run [.github/workflows/deploy.yml](.github/workflows/deploy.yml):

1. Build: `composer install --no-dev`, the PHP 8.2 patch, `npm run production`.
2. Pack everything into `release.zip` and upload it by FTP.
3. Call `public/deploy-hook.php` (protected by `DEPLOY_HOOK_TOKEN`). It unpacks the release, runs database
   migrations and clears caches.

The server's `.env`, `storage/` and `public/uploads/` are never overwritten.
Server setup, secrets and troubleshooting: **[dev/deploy/DEPLOYMENT.md](dev/deploy/DEPLOYMENT.md)**.

## Project structure

| Path | Contents |
|---|---|
| `app/` | PHP application code, grouped by area (Entities, Permissions, Access, Api, Search, Exports, Uploads, Users, Settings, ...) |
| `routes/` | `web.php` (UI) and `api.php` (REST API) |
| `resources/views/` | Blade templates |
| `resources/js/`, `resources/sass/` | Frontend source (built into `public/dist/`, which isn't committed) |
| `lang/` | Translations (all UI text) |
| `database/` | Migrations, factories and seeders |
| `tests/` | PHPUnit and Jest tests |
| `dev/deploy/` | Deployment guide and the PHP 8.2 patch script |
| `dev/docs/` | Technical docs: JavaScript, testing, theme system and more |
| `.github/workflows/` | `deploy.yml` (production deploy) and `pr-check.yml` (PR build check) |

## In-house changes

Keep these in mind when pulling in a newer BookStack version.

- **Branding:** the visible name is "AL AiN". This covers the default app name (`app/Config/setting-defaults.php`),
  the mail sender name (`app/Config/mail.php`), the UI text in every `lang/*` language, and some views.
  Internal code namespaces (`BookStack\...`) are unchanged on purpose.
- **PHP 8.2 support:** `dev/deploy/patch-php82.php` removes PHP 8.3 typed class constants from `vendor/`.
  The app's own code needs no changes.
- **Deployment:** `public/deploy-hook.php`, `.github/workflows/`, `dev/deploy/`.
- **Removed:** upstream community files (Forgejo CI, issue templates, funding, translation sync, Docker dev setup, release tooling).

## Security notes

- Never commit `.env`. It's in `.gitignore`, and production settings exist only on the server.
- This repository is **public**, so never put passwords or keys in code. Use GitHub secrets or the server's `.env`.
- Change the default `admin@admin.com` / `password` account on any new install immediately.

## Licence

Based on BookStack, © Dan Brown and the BookStack project contributors, released under the MIT licence.
See [LICENSE](LICENSE). BookStack® is a UK registered trade mark of Daniel Brown.
