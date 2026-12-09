# Deploying AL AiN to cPanel (automatic, from GitHub)

Every push to the `main` branch on GitHub runs `.github/workflows/deploy.yml`, which:

1. installs the PHP libraries and applies the PHP 8.2 patch (`dev/deploy/patch-php82.php`),
2. builds the CSS/JS,
3. uploads everything to the server over SSH,
4. runs database updates (`artisan migrate`) and clears caches.

On the server it never touches: `.env`, `storage/`, `public/uploads/`, `themes/`, and cPanel's own files in `public/` (`.htaccess`, `.well-known`, `.user.ini`).

You can watch each deployment in the repository's **Actions** tab. A deploy takes about 2–4 minutes.

---

## One-time setup

Replace `USER` with your cPanel username and `docs.example.com` with your subdomain.

### 1. Create the database (cPanel → MySQL® Databases)

- Create a database, e.g. `USER_alain`.
- Create a user with a strong password, e.g. `USER_alain`.
- Add the user to the database with **ALL PRIVILEGES**.

### 2. Create the subdomain (cPanel → Domains → Create a New Domain / Subdomains)

- Domain: `docs.example.com`
- **Document root: `alain-docs/public`** (this matters: the site must be served from the app's `public` folder)
- Then in **MultiPHP Manager**, set that subdomain to **PHP 8.2**.
- If you have **Select PHP Version** (CloudLinux), make sure these extensions are ticked:
  `curl, dom, fileinfo, gd, mbstring, openssl, pdo_mysql, xml, zip`.
- Run **SSL/TLS Status → Run AutoSSL** so the subdomain gets HTTPS.

The app will live in `/home/USER/alain-docs`. Use a folder used by nothing else: the deploy removes files in it that aren't part of the project.

### 3. Create an SSH key for GitHub (cPanel → SSH Access → Manage SSH Keys)

1. **Generate a New Key** (key type RSA 4096). cPanel requires a password: note it down, it goes into the `SSH_KEY_PASSPHRASE` secret.
2. Back in the list, under *Public Keys*, click **Manage → Authorize**.
3. Under *Private Keys*, click **View/Download** and copy the whole private key text.

Then on GitHub: **repository → Settings → Secrets and variables → Actions → New repository secret**, and add:

| Secret | Value |
|---|---|
| `SSH_HOST` | your server hostname or IP (shown in cPanel's right sidebar, "Shared IP Address" or server name) |
| `SSH_PORT` | *optional*: only if your host's SSH port isn't `22` (some use e.g. `2222`, check with your host) |
| `SSH_KEY_PASSPHRASE` | the key's password, if cPanel made you set one (cPanel usually requires it). The deploy unlocks the key with it. |
| `SSH_USER` | your cPanel username |
| `SSH_PRIVATE_KEY` | the full private key text from step 3 |
| `DEPLOY_PATH` | `/home/USER/alain-docs` (no trailing slash) |

Optional, under the **Variables** tab: `PHP_BIN`. Only needed if your host's PHP 8.2 isn't at `/opt/cpanel/ea-php82/root/usr/bin/php`. You can check this in cPanel → Terminal with `ls /opt/cpanel/ea-php82/root/usr/bin/php`.

### 4. First deploy and the `.env` file

1. Push to `main` (or go to **Actions → Deploy to cPanel → Run workflow**).
   The first run uploads the files and then **stops on purpose** with "No .env file on the server yet".
2. In cPanel → **Terminal**:
   ```bash
   cd ~/alain-docs
   cp .env.example .env
   ```
3. Edit `~/alain-docs/.env` (File Manager → right-click → Edit) and set:
   ```
   APP_URL=https://docs.example.com
   DB_HOST=localhost
   DB_DATABASE=USER_alain
   DB_USERNAME=USER_alain
   DB_PASSWORD=the-password-from-step-1
   ```
   Optional email settings (`MAIL_*`) can be filled in too.
4. (Automatic) The deploy creates the APP_KEY itself on the first run. To do it by hand instead, in cPanel Terminal:
   ```bash
   /opt/cpanel/ea-php82/root/usr/bin/php artisan key:generate --force
   ```
5. On GitHub: **Actions → the failed run → Re-run jobs**. This time it creates the database tables.
6. Open `https://docs.example.com`, log in with `admin@admin.com` / `password`, and **change that email and password immediately** (profile menu → My Account).

---

## Day to day

```bash
git add -A
git commit -m "Describe the change"
git push
```

Then check the **Actions** tab. Green means the change is live.

### Notes

- **Never commit `.env`.** It's already in `.gitignore`. Production settings only live in the server's `.env`.
- **Uploaded images and attachments** live on the server in `public/uploads` and `storage/uploads`. They're not in Git, so back them up along with the database (cPanel → Backup).
- **Running locally (XAMPP):** after any `composer install` or `composer update`, run
  `C:\xampp\php\php.exe dev\deploy\patch-php82.php`.
- **If a deploy fails,** open the failed run in the Actions tab. The red step shows the reason. The site keeps running the previous version unless the failure happened mid-upload.
