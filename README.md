# Safe HTML Viewer

[![License: AGPL v3](https://img.shields.io/badge/License-AGPL%20v3-blue.svg)](https://www.gnu.org/licenses/agpl-3.0)

Nextcloud app to **safely preview HTML files** stored in your instance.

- Opens `.html` / `text/html` files via a dedicated route under strict **CSP sandbox** (`sandbox allow-scripts allow-popups`, **no `allow-same-origin`**).
- Applies **best-effort redaction** of emails, phone numbers, private IPs/URLs, and credential-like strings at *display time only*.
- The original file is **never modified**.
- Respects Nextcloud ACLs (only files you can see are served).

Intended as a **"best-effort safe preview"** helper to lower the chance of accidental secret leaks when sharing or viewing HTML documents inside Nextcloud. It is **not** a full DLP or security product.

## Features (MVP)

- File action on HTML files: click the file, or right-click → "Safe HTML preview"
- Sandboxed rendering (scripts inside the previewed HTML can run, but the preview page cannot access your Nextcloud cookies or same-origin APIs)
- Redaction rules (applied on the fly):
  - Email addresses
  - Phone-like numbers
  - IPv4 addresses
  - Private network URLs (`192.168.x.x`, `10.x`, `localhost`, etc.)
  - Common secret patterns (`password=`, `token=`, `api_key=`, `Bearer` tokens, passwords in URLs, long base64-ish strings)
- Clean separation: redaction happens in the viewer layer only

## Limitations (important)

- Redaction is heuristic-based and best-effort. Sophisticated or obfuscated secrets can still leak.
- If a rule cannot finish scanning a piece of text (a regex engine limit), that whole text is shown as `[REDACTED-UNSCANNABLE]` instead of unredacted.
- Redaction covers visible text and the attributes `href`, `src`, `data-src`, `data-href`, `data-url`, `value`, `title`, `alt`, `placeholder` and `label`. The code inside `<script>` and `<style>`, HTML comments and other attributes (for example `aria-label`, or a page embedded with `<iframe srcdoc>`) are normally left as written, so a secret in there is not removed.
- JavaScript inside the viewed HTML runs inside the sandbox. Malicious HTML can still attempt other things (popups, etc.).
- The sandbox does not block the network. Like any web page, the previewed HTML can load images, fonts and scripts from other servers and send what it contains to them. The notice above the preview says so.
- Files larger than 5 MB and public share links have no preview.
- A file shared with "allow download" turned off still has a preview by default, because Nextcloud lets such files be viewed. It has no preview only where the administrator has also turned off viewing without download.
- Not a replacement for proper secret management or access control.
- Only HTML is supported in v0.x. Markdown, PDF, Office formats are out of scope for initial release.

See [SECURITY.md](./SECURITY.md) for reporting and more details.

## Installation

### From the Nextcloud App Store (recommended)

1. Sign in to Nextcloud as an administrator and open **Apps**.
2. Search for **Safe HTML Viewer** and click **Download and enable**.

Or run this on the server, as the web server user:

```sh
cd /path/to/nextcloud
php occ app:install safe_html_viewer
```

App Store page: https://apps.nextcloud.com/apps/safe_html_viewer

The store also offers v0.1.6 to Nextcloud 28 – 32, but **Safe HTML preview** does not appear in the Files app there. Use Nextcloud 33 – 35.

### From GitHub Release (manual install)

1. Go to Releases and download the `safe_html_viewer-vX.Y.Z.tar.gz`. It holds the files the app runs on (plus the bundle source, licences and notices); the build files, tests and docs are in this repository.
2. Extract to your Nextcloud `apps/` directory as `safe_html_viewer/`.
3. Run:
   ```sh
   cd /path/to/nextcloud
   php occ app:enable safe_html_viewer
   ```
4. (Optional) For production, run `php occ maintenance:repair` and clear caches if needed.

### From source (developers)

```sh
git clone https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer.git safe_html_viewer
cd safe_html_viewer
npm install
npm run build   # produces js/main.js
```

Place the folder under `apps/safe_html_viewer` of your Nextcloud and enable the app.

Requires:
- Nextcloud 33 – 35
- PHP 8.2+ (Nextcloud 35 itself needs 8.3+)

## Usage

1. Upload an `.html` file.
2. In the Files app, click the file, or right-click it → **Safe HTML preview**.
3. A new tab opens and shows the notice outside a frame. The sandboxed and redacted file itself is inside the frame. Scripts inside the previewed HTML can run, but the preview page cannot access your Nextcloud cookies or same-origin APIs.

Example before/after (fictional data):

**Original snippet**
```html
<p>Admin contact: admin@example.com</p>
<p>Local admin: http://localhost:8080/admin?tab=users</p>
<p>API endpoint: https://api.example.com/v1?token=example-token</p>
```

**After redaction (what the viewer shows)**
```html
<p>Admin contact: [REDACTED-EMAIL]</p>
<p>Local admin: [REDACTED-PRIVATE-URL]</p>
<p>API endpoint: https://api.example.com/v1?token=[REDACTED]</p>
```

## Configuration

Currently no admin UI or per-user settings (MVP).

Redaction rules are fixed in `lib/Service/RedactionService.php`. Pull requests to improve heuristics are welcome.

## Development

See `CLAUDE.md` in the repository (not shipped in releases).

Build the frontend:
```sh
npm install
npm run build
```

Run unit tests (after `composer install`):
```sh
vendor/bin/phpunit
```

## License

AGPL-3.0-or-later

Copyright (C) 2026 Hiroshi Ishizaka (ishizakahiroshi)

[LICENSE](./LICENSE) carries the full text of the GNU Affero General Public License,
version 3. The "source code" of this app means every PHP, JavaScript, CSS and other
file required to build and run it.

`js/main.js` is a webpack bundle, so the release tarball also contains third-party code
under its own licenses. Those are listed in [NOTICES.md](./NOTICES.md) (regenerate with
`npm run notices`), and the license banners webpack extracted ship next to the bundle in
`js/main.js.LICENSE.txt`.

## Security

See [SECURITY.md](./SECURITY.md).

## Contributing

Issues and PRs welcome on GitHub.

When contributing, remember:
- Never include real customer data, domains, or credentials in examples or tests.
- Keep the sandbox strict (`allow-same-origin` must stay disabled).
- Redaction must remain display-time only.
