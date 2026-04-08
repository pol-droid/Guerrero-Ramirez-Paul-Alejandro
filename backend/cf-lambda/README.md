# cf-lambda — Edge Functions

These Lambda@Edge (AWS CloudFront) functions intercept requests and responses at the CDN edge, enabling the CDN to proxy authenticated requests to Google Drive and OneDrive without exposing OAuth tokens in URLs or requiring a round-trip to the origin server.

## Functions

### Google Drive (GUF — Google User File)

| File | Trigger | Purpose |
|---|---|---|
| `guf_requestor.js` | Viewer request | Rewrites `/_guf/<fileId>` to `googleapis.com/drive/v3/files/<fileId>?alt=media`. Injects the OAuth token (passed reversed in `?ra=`) as an `Authorization: Bearer` header. Falls back to a public API key (`GOOGLE_API_KEY` env var) for unauthenticated files. |
| `guf_responder.js` | Origin response | On 403 from Google (e.g. token expired), redirects the client back to the DriveToWeb origin to refresh the token and retry. |

### OneDrive (OPF — OneDrive Proxy Files)

| File | Trigger | Purpose |
|---|---|---|
| `opf_requestor.js` | Viewer request | Rewrites OPF requests to the Microsoft Graph API with the OAuth token injected. |
| `opf_responder.js` | Origin response | Adds CORS headers to OneDrive responses so browser-side JS can consume them cross-origin. |

## Token Security

OAuth access tokens are never stored in URLs or cache keys. For Google Drive:
- The token is passed reversed (`?ra=token_reversed`) so it is not logged by CDN access logs in plaintext
- `guf_requestor.js` reverses it back and places it in the `Authorization` header before forwarding to Google

## Deployment

Deploy each function as a CloudFront Lambda@Edge function:
- `guf_requestor` / `guf_responder` → attach to the `cdn-of.drv.tw` CloudFront distribution
- Set the `GOOGLE_API_KEY` environment variable to your Google API key (used as fallback for public files)

Each function must be deployed to **us-east-1** (Lambda@Edge requirement).
