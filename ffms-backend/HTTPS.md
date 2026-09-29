# HTTPS for FFMS

## What the code already does
| Piece | Behaviour |
|---|---|
| **API** (`api/index.php`) | Sends `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, a locked-down `Content-Security-Policy` and `Cache-Control: no-store` on every response. Over https it also sends **HSTS**. |
| **App pages** (`includes/layout.php`) | Same headers (page-appropriate values) and the same redirect. |
| **`FORCE_HTTPS=true`** | Any plain-http request to the API or an app page gets a `308` redirect to the same address on https (method and body are preserved). |
| **`TRUST_PROXY=true`** | Honour `X-Forwarded-Proto` when a load balancer or reverse proxy terminates TLS. Turn it on **only** if that proxy really exists; otherwise a visitor could fake the header. |
| **Front end** (`js/api.js`) | The API address is taken from the page's own scheme and host, so an https page never calls an http API (browsers block that). Set `window.FFMS_API_BASE` before the script to point elsewhere. |

The redirect is done in PHP, so it covers everything served through the app. **`login.php` and `register.php` are plain pages**, so to force them too use the Apache rules below.

## Try it on your own machine
XAMPP already serves https with a self-signed certificate. Open `https://localhost/projects/ffms-frontend/login.php` and accept the browser warning (that warning is only because the certificate is self-signed). Everything works over https there. This was tested end to end: http gets a 308 to https, https answers normally with HSTS.

## Turning enforcement on
Set the variable in the web server, not in the code.

Apache (`httpd.conf`, the virtual host, or `.htaccess`):
```apache
SetEnv FORCE_HTTPS true
# Behind a reverse proxy / load balancer only:
# SetEnv TRUST_PROXY true
```
Hosting control panels (cPanel, Plesk) have an "environment variables" screen for the same thing.

To force https for **every** file, including the login and register pages, add this to the frontend `.htaccess` (it is included there, commented out):
```apache
RewriteEngine On
RewriteCond %{HTTPS} off
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=308]
```
Also put your https origin in `ALLOWED_ORIGINS` if the front end is on a different host from the API.

## Getting a real certificate (production)
Pick the one that matches where FFMS is hosted:
1. **Shared hosting / cPanel / Plesk**: switch on the free *AutoSSL* or *Let's Encrypt* option for the domain. Nothing to install.
2. **Your own Linux server (Apache or Nginx)**: `sudo certbot --apache` (or `--nginx`). Certbot obtains a free Let's Encrypt certificate and renews it automatically.
3. **Behind Cloudflare or a cloud load balancer**: enable "Full (strict)" TLS, install the provider's origin certificate on the server, and set `TRUST_PROXY=true`.
4. **A Windows/XAMPP machine that is reachable from the internet**: use a tool such as *win-acme* to obtain a Let's Encrypt certificate and point `SSLCertificateFile` / `SSLCertificateKeyFile` in `httpd-ssl.conf` at it.

Then set `FORCE_HTTPS=true`, and check with your browser's padlock. Only after you are sure everything works over https, consider raising the HSTS lifetime or adding `preload`: once a browser has seen HSTS it will refuse plain http for that domain for the whole period.

## Also for production
- Set a strong `JWT_SECRET` in the environment (otherwise one is generated and stored in `api/.jwt_secret`).
- Keep `APP_DEBUG` off.
- Log in tokens live in the browser's storage and are only ever sent to the API; over https they are encrypted in transit. Logout now revokes the token on the server.
