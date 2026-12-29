# Deploying UPI Gateway to Render

This project is configured for one-click deployment on [Render](https://render.com) using Docker (`Dockerfile`) and a Render Blueprint (`render.yaml`).

## What is included
- **`Dockerfile`**: PHP 8.3 FPM (Alpine) + Nginx + Supervisor + Node asset build (`npm run build`), with `pdo_pgsql`, `pdo_mysql`, `pdo_sqlite`, `gd`, `intl`, `zip`, `bcmath`, `pcntl`, and `opcache`.
- **`docker/supervisord.conf`**: Runs Nginx, PHP-FPM, `php artisan queue:work`, and `php artisan schedule:run` (every 60s) in a single container.
- **`docker/entrypoint.sh`**: Configures `$PORT`, prepares `storage/`, runs `php artisan migrate --force`, optionally bootstraps your admin user (`ADMIN_EMAIL` / `ADMIN_PASSWORD`), and caches Laravel config/routes/views.
- **`render.yaml`**: Blueprint provisioning a Docker Web Service (`/up` health check) and a managed PostgreSQL database.

## Option 1: Deploy with Render Blueprint (`render.yaml`)
1. Push this repository to GitHub or GitLab.
2. In the Render Dashboard, click **New + -> Blueprint** and select your repository.
3. Render will detect `render.yaml` and prompt you for:
   - `ADMIN_EMAIL` (your admin login email)
   - `ADMIN_PASSWORD` (at least 10 characters)
4. Click **Apply**. Render will build the Docker image, create the PostgreSQL database, run migrations, create your admin account, and bring the app live at `https://<your-service>.onrender.com`.

## Option 2: Manual Web Service (SQLite on Persistent Disk or External MySQL)
If you prefer SQLite instead of PostgreSQL:
1. Create a **Web Service** -> **Docker** pointing to your repo.
2. Attach a **Persistent Disk** mounted at `/var/data` (requires a paid Starter instance or higher).
3. Set `DB_CONNECTION=sqlite` and `DB_DATABASE=/var/data/database.sqlite`.
4. Set `APP_KEY` (run `php artisan key:generate --show` locally or let Render generate one).

## After Deploying: Update Cloudflare Email Worker
Once your Render URL is live (for example `https://upi-gateway.onrender.com`), update `ENDPOINT` in your Cloudflare Worker (`fampay-webhook`) to:
```js
const ENDPOINT = "https://upi-gateway.onrender.com/api/v1/fampay/email/1";
```
> **Note on Render Free Tier:** Free web services spin down after 15 minutes of inactivity (cold start ~30-50s on the first request). For instant webhook verification 24/7, use Render's Starter plan or keep the service warm.
