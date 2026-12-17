# Converter Studio for OpenPanel

An official-format, MIT-licensed [OpenPanel](https://openpanel.com/) (v2.0.35+) user-panel plugin that brings on-demand media, document, OCR, and data file conversion directly into each hosting user's isolated `{php}` container via the public [Converter Studio](https://converter.studio) REST API.

- **Homepage:** [https://converter.studio](https://converter.studio)
- **Developer & API Documentation:** [https://converter.studio/developers](https://converter.studio/developers)
- **License:** MIT

![Converter Studio in the OpenPanel user panel](screenshot.png)

## Built for OpenPanel's Container-Isolated Plugin Model

OpenPanel isolates each hosting tenant inside dedicated Podman/Docker containers (`{php}`, `{webserver}`, `{mysql}`). Rather than bloating every user container image with LibreOffice, FFmpeg, Ghostscript, ImageMagick codecs, or Tesseract OCR packs, **Converter Studio for OpenPanel** runs a zero-dependency PHP 8.1+ CLI client inside the user's `{php}` container and calls the public Converter Studio REST API over HTTPS.

### Key Workflows
- **Modern web imagery:** Convert uploaded HEIC, camera RAW (`DNG`, `CR2`, `NEF`, `ARW`), TIFF, PNG, or JPG assets inside `/var/www/html` into `WebP`, `AVIF`, or web-ready `JPG`.
- **Documents & OCR:** Convert PDFs to `DOCX`, `XLSX`, or `Markdown` (with optional OCR + language selection), render Office documents to PDF, and compress oversized PDFs.
- **Structured data & video:** Convert `CSV`, `XLSX`, and `JSON` files on disk (without touching MySQL/MariaDB), or compress bulky videos to web-ready `MP4`.

## Security & Confinement Guarantees

- **Zero shell execution:** Every backend command in `actions.json` is an explicit argument array (`["php", "..."]`) executed directly inside the user's `{php}` container with strict RE2/PCRE regex parameter validation—rejecting `..`, `;`, `|`, `$()`, backticks, quotes, and leading `-`.
- **Strict `/var/www/html` sandbox:** `scripts/converter_cli.php` resolves `realpath('/var/www/html')`, rejects path traversal (`..`), blocks hidden dotfiles, walks every path component with `lstat()` to refuse symlinks, and unconditionally blocks writing executable or sensitive extensions (`.php`, `.phtml`, `.phar`, `.htaccess`, `.sh`, `.cgi`, `.env`, `.key`, `.pem`) into `/var/www/html`.
- **Zero database connections:** Never reads database credentials, never connects to `{mysql}`, and never executes SQL.
- **0600 API key storage outside webroot:** Saves per-user settings (`config.json`, `0600`, inside a `0700` folder) in `/var/www/html/.converter-studio/`. OpenPanel never allows `/var/www/html` itself as a document root, so the folder is not web-served, and it sits on the persistent volume so the key survives container recreation and PHP version changes. The plugin's own file browser and conversions refuse dot paths. Alternatively, pass `CONVERTER_STUDIO_API_KEY` as a container environment variable so no key is written to disk.
- **Atomic writes & no silent overwrite:** Downloads stream into a `0600` temp file and commit atomically (`0640`), refusing to overwrite existing files unless explicitly requested.
- **HTTPS enforced:** Refuses plain `http://` base URLs for remote hosts (`http://127.0.0.1` / `http://localhost` allowed only for local tests).

## Plugin Layout

```text
converter-studio/
├── readme.txt                 # OpenPanel metadata, Menu Label, Menu Section, Pages
├── actions.src.json           # Action definitions, edit this one
├── actions.json               # Generated: actions.src.json with converter_cli.php inlined as php -r
├── scripts/
│   └── converter_cli.php      # Standalone PHP 8.1+ REST client (cURL + stream fallback)
├── templates/
│   ├── index.html             # Go html/template: Convert Files page
│   └── settings.html          # Go html/template: API Settings page
└── static/
    ├── app.js                 # CSRF-authenticated action runner (XSS-safe DOM updates)
    └── icon.svg               # Sidebar menu icon
```

## Installation

### Option 1: OpenAdmin Plugin Catalog
1. In **OpenAdmin**, navigate to **Settings > Modules > Add plugin**.
2. Select **Converter Studio** (listed from `openpanel-configuration/openpanel/plugins/plugins.yml`) and install.
3. Enable `converter-studio` in **Feature Manager** for the hosting plans that should see **Plugins > File Converter**.

### Option 2: Manual Installation

```bash
mkdir -p /etc/openpanel/openpanel/plugins/converter-studio
curl -fsSL https://github.com/tariksucu/openpanel-converter-studio/releases/download/v1.0.1/openpanel-converter-studio-1.0.1.tar.gz \
  | tar xz --strip-components=1 -C /etc/openpanel/openpanel/plugins/converter-studio
```

No extra mounts are needed: OpenPanel does not mount the plugin folder into user containers, so `actions.json` carries `scripts/converter_cli.php` inlined and every action runs as `php -r <code> -- <command>` in the user's own PHP container.

### Option 3: Build Release Archive From Source

After changing `scripts/converter_cli.php` or `actions.src.json`, regenerate `actions.json` and commit it (CI fails when it is stale):

```bash
php tools/build-actions.php
./tools/build.sh
# Produces dist/openpanel-converter-studio-1.0.1.tar.gz
```

## Public API Calls

Every API call goes to the public [Converter Studio REST API](https://converter.studio/developers) with the client header `X-Converter-Studio-Client: openpanel/1.0.0`:

- `GET /v1/formats` — discover available source and target formats
- `GET /v1/account` — retrieve plan and remaining credits
- `POST /v1/convert?to=<fmt>&fileName=<name>&maxCredits=<n>...` — raw binary file body (never `multipart/form-data`), receives `202 Accepted`
- `GET /v1/conversions/:id/result?wait=10` — poll until `200 OK` binary result (surfaces `409` quoted jobs cleanly with an explicit confirmation prompt)
- `POST /v1/conversions/:id/confirm` — confirm an explicitly approved quoted job

## Running Tests

Runs `php -l`, validates `readme.txt` headers, fuzz-tests every `actions.json` regex against injection payloads (`..`, `;`, `|`, `$()`, backticks, leading `-`), runs live local HTTP mock API tests against `scripts/converter_cli.php` (verifying `X-Converter-Studio-Client: openpanel/1.0.0`, cURL + stream fallback, 409 quoted/confirm, 422/401/402/413/429, `/var/www/html` confinement, symlink rejection, and `0600` config isolation), and verifies `tools/build.sh`:

```bash
php tests/run.php
```

## License

MIT License — see [LICENSE](LICENSE).
