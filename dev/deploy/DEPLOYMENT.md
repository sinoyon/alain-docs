# Deploying AL AiN to cPanel (automatic, from GitHub)

Every push to the `main` branch on GitHub runs `.github/workflows/deploy.yml`, which:

1. installs the PHP libraries and applies the PHP 8.2 patch (`dev/deploy/patch-php82.php`),
2. builds the CSS/JS,
3. packs everything into one `release.zip` and uploads it by **FTP** to `alain-docs/deploy/`,
4. calls `https://docs.alaintesting.com.my/deploy-hook.php` (`public/deploy-hook.php`), which unpacks the
   zip over the app, creates the APP_KEY on the first run, runs database updates and clears caches.

SSH isn't used because the host's SSH port isn't reachable from GitHub.

The hook never overwrites `.env` or cPanel's files in `public/` (`.htaccess`, `.user.ini`, `php.ini`).
`storage/` and `public/uploads/` (user uploads) are not in the zip, except for their empty folder structure.

You can watch each deployment in the repository's **Actions** tab.

---

## Server layout

| What | Where |
|---|---|
| App folder | `/home/alaintes/alain-docs` |
| Subdomain `docs.alaintesting.com.my` document root | `alain-docs/public` |
| Settings (database etc.) | `/home/alaintes/alain-docs/.env` (only on the server, never in Git) |
| PHP version (MultiPHP Manager / Select PHP Version) | 8.2, with the `zip`, `gd`, `mbstring`, `pdo_mysql`, `fileinfo`, `curl`, `dom`, `xml` extensions |

## One-time setup

1. **Database:** cPanel → MySQL® Databases: create the database and user, and give the user ALL PRIVILEGES.
2. **Subdomain:** document root `alain-docs/public`.
3. **FTP account:** cPanel → FTP Accounts → Add FTP Account:
   - Log in: e.g. `deploy` (cPanel makes it `deploy@alaintesting.com.my`)
   - Password: a strong one
   - **Directory: `alain-docs`** (this folder becomes the FTP account's home, which the workflow relies on)
4. **Deploy token:** create a long random password (e.g. with cPanel's Password Generator, 30+ characters).
   It goes in two places, identical:
   - the server's `.env`: `DEPLOY_HOOK_TOKEN=the-token`
   - the GitHub secret `DEPLOY_HOOK_TOKEN`
5. **`.env`** in `/home/alaintes/alain-docs/`:
   ```
   APP_KEY=SomeRandomString
   APP_URL=https://docs.alaintesting.com.my

   DB_HOST=localhost
   DB_DATABASE=alaintes_...
   DB_USERNAME=alaintes_...
   DB_PASSWORD="..."

   STORAGE_TYPE=local
   MAIL_DRIVER=smtp
   MAIL_FROM_NAME="AL AiN"
   MAIL_FROM=noreply@alaintesting.com.my
   MAIL_HOST=localhost
   MAIL_PORT=587

   DEPLOY_HOOK_TOKEN=the-token
   ```
   `APP_KEY` is replaced with a real key automatically on the first deploy.
6. **GitHub secrets:** repository → Settings → Secrets and variables → Actions:

   | Secret | Value |
   |---|---|
   | `FTP_SERVER` | `ftp.alaintesting.com.my`, or the server IP `110.4.45.167` |
   | `FTP_USERNAME` | the full FTP login, e.g. `deploy@alaintesting.com.my` |
   | `FTP_PASSWORD` | the FTP account's password |
   | `DEPLOY_HOOK_TOKEN` | the same token as in `.env` |

   The old `SSH_*` and `DEPLOY_PATH` secrets are no longer used and can be deleted.
7. Run **Actions → Deploy to cPanel → Run workflow**. Then open the site and log in with
   `admin@admin.com` / `password`, and **change them immediately**.

---

## Day to day

Never push to `main` directly: every change goes through a pull request (see the README's
*Development workflow*).

```bash
git checkout main
git pull
git checkout -b fix/short-description
# ...make and test the change...
git add -A
git commit -m "Describe the change"
git push -u origin fix/short-description
```

Open a pull request into `main`, wait for the **PR build check** and one approval, then merge.
The merge starts the deploy: check the **Actions** tab. Green means the change is live.

### Notes

- **Never commit `.env`.** It's already in `.gitignore`.
- **Back up uploads and the database** with cPanel → Backup. `public/uploads` and `storage/uploads` aren't in Git.
- **Old files:** files deleted from the project are not removed from the server automatically, which is harmless in practice.
- **Running locally (XAMPP):** after `composer install` or `composer update`, run
  `php dev\deploy\patch-php82.php` (or the full path to XAMPP's PHP, e.g. `C:\xampp\php\php.exe`,
  if `php` isn't on your PATH).
- **If a deploy fails,** open the failed run in the Actions tab. The last step prints the server's answer.
