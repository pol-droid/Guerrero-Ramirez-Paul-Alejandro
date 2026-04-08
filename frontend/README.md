# Frontend

The static landing site served at `www.drv.tw`, hosted on Azure Static Web Apps.

## Directory Structure

```
frontend/
└── www.drv.tw/
    ├── index.html           # Landing page
    ├── admin-sample.html    # Sample admin page reference
    ├── supportus.html       # Donation page (PayPal — configure YOUR_PAYPAL_CLIENT_ID)
    ├── tos.html             # Terms of Service
    ├── privacy.html         # Privacy Policy
    ├── skin-config.html     # Theme configuration
    ├── robots.txt
    ├── favicon.ico
    ├── staticwebapp.config.json  # Azure Static Web Apps routing rules
    ├── img/                 # Logo and service icons
    └── inc/
        ├── admin.js         # Admin dashboard JavaScript
        ├── wd.js / wd.css   # DriveToWeb client-side widget
        ├── wd-s.css         # Mobile styles
        ├── style.css        # Main stylesheet
        ├── bootstrap.min.css
        ├── font-awesome.css
        ├── animate.css
        ├── punycode-2.1.0.min.js
        ├── sd/              # Showdown Markdown renderer
        ├── jq/              # jQuery UI and chart libraries
        └── theme/           # Inspinia admin theme JS
```

## Deployment

This site is deployed automatically via GitHub Actions to Azure Static Web Apps on push to the main branch. See `.github/workflows/` for the workflow.

To deploy to your own Azure Static Web App:
1. Create a Static Web App resource in the Azure portal
2. Connect it to your fork of this repository
3. Azure will generate a GitHub Actions workflow with a deployment token

## Configuration

**PayPal donations** (`supportus.html`): Replace `YOUR_PAYPAL_CLIENT_ID` with your own PayPal client ID, or remove the page entirely if you don't need a donation page.

**Branding**: Update `index.html` with your own service name, domain, and description before deploying.

## Admin Dashboard (`admin.js`)

The admin dashboard (`admin.html`, served dynamically by the backend at `api.your.domain/.b/gd/` or `/.b/od/`) uses `admin.js` to:

1. Complete the OAuth implicit flow (token in URL hash)
2. Fetch the user's site name from the API (`?a=siteName`)
3. Display file listing from Google Drive or OneDrive via the backend

The admin page is served from the backend (`inline/admin.html`), not from the static frontend, but shares the same `admin.js` and CSS assets.
