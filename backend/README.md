# Backend

The PHP application server that handles all routing, OAuth, content serving, and caching.

## Directory Structure

```
backend/
├── html/
│   ├── index.php                  # Main router and application logic (~3500 lines)
│   ├── PHPMailer/                 # PHPMailer library (LGPL-2.1)
│   ├── drvtw_private/
│   │   ├── drvtw_creds.example.php  # Credentials template — copy and fill in
│   │   ├── drvtw_blacklist.php      # Phishing/malware content patterns
│   │   └── drvtw_log.php            # Logging helpers
│   ├── inline/                    # HTML templates served inline by index.php
│   │   ├── admin.html             # User dashboard
│   │   ├── backroom.html          # Operator log viewer
│   │   ├── 403*.html              # Access denied pages
│   │   ├── 404.html               # Not found page
│   │   └── ...
│   └── www.drv.tw/                # Static files for the landing site (served locally)
├── cf-lambda/                     # Cloudflare/CloudFront Lambda@Edge functions
├── nginx_drvtw                    # Nginx config for the application server
├── nginx_proxy                    # Nginx config for the caching proxy
├── nginx_drvpx                    # Nginx config for the CDN proxy
└── setup/
    ├── DrvTWServerInstallation.txt  # Step-by-step server setup guide
    ├── ProxyServerInstallation.txt  # Proxy server setup guide
    ├── logrotate.d/d2w              # Log rotation config
    └── mongod/                      # MongoDB setup and backup scripts
```

## Server Setup

### Prerequisites

- Ubuntu 20.04
- Nginx + PHP-FPM 8.x
- PHP extensions: `php-mongodb`, `php-mbstring`, `php-curl`, `php-dom`
- MongoDB Community Edition 4.4+
- acme.sh (for SSL)

See `setup/DrvTWServerInstallation.txt` for step-by-step instructions.

### Credentials

Copy the credentials template and fill in your values:

```bash
cp html/drvtw_private/drvtw_creds.example.php \
   html/drvtw_private/drvtw_creds.php
```

You will need:
- **Google OAuth** credentials from [Google Cloud Console](https://console.cloud.google.com/)
- **Microsoft OAuth** credentials from [Azure App Registrations](https://portal.azure.com/)
- **MongoDB** connection strings (local socket + optional Atlas)
- **SMTP** credentials for email-based site authentication

### Nginx

Symlink the appropriate config into `/etc/nginx/sites-enabled/`:

```bash
# Application server
sudo ln -s /var/www/drv_tw/nginx_drvtw /etc/nginx/sites-enabled/

# Caching proxy (separate machine or same)
sudo ln -s /var/www/drv_tw/nginx_proxy /etc/nginx/sites-enabled/
```

Update hostnames, SSL certificate paths, and upstream IPs in the config files to match your deployment.

## URL Routing

`index.php` routes based on hostname:

| Hostname | Purpose |
|---|---|
| `www.drv.tw` | Landing page |
| `api.drv.tw` | OAuth callbacks, user admin API |
| `sitename.on.drv.tw` | Serve user's hosted site |
| `cdn-of.drv.tw` | CDN file proxy (Google Drive) |
| Custom domain | Resolved via DNS TXT/CNAME to a site name |

## Operator Tools

Two internal endpoints are available on `api.drv.tw` (require HTTPS):

- `@@backroom` — real-time log viewer dashboard
- `@@log.csv` — raw log stream (used by backroom)

These are protected by a time-based hash (`@@tok`) that rotates every 60 minutes.

## Phishing Blacklist

`html/drvtw_private/drvtw_blacklist.php` contains content patterns used to detect and block phishing pages before they are served. It has been maintained continuously since 2017 and covers hundreds of known phishing patterns (PayPal, Microsoft, Facebook, banking institutions, etc.).

To add a new rule, add a pattern entry and commit. The format is documented in the file itself.

## cf-lambda

See [cf-lambda/README.md](cf-lambda/README.md).
