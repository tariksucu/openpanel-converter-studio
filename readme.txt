Plugin Name: Converter Studio
Plugin URI: https://converter.studio
Author: Converter Studio
Author URI: https://converter.studio
Version: 1.0.0
License: MIT
License URI: https://github.com/tariksucu/openpanel-converter-studio/blob/main/LICENSE
Description: Convert website media (HEIC/RAW/PNG/JPG to WebP/AVIF), PDF/Office/OCR documents, and structured data files right inside OpenPanel via the Converter Studio REST API.
Menu Label: File Converter
Menu Section: Plugins
Pages: index=Convert Files, settings=API Settings

== Description ==

Converter Studio for OpenPanel lets container-isolated hosting users convert images, PDFs, Office files, OCR scans, compressed videos, and structured data exports directly inside their OpenPanel user interface—without installing LibreOffice, FFmpeg, ImageMagick, or Tesseract in user containers.

All actions execute inside the user's own `{php}` container via whitelisted `actions.json` definitions without invoking a shell, strictly confined to `/var/www/html`, with zero database credentials and owner-only (`0600`) API key storage outside the webroot.

* Homepage: https://converter.studio
* Developer & API Documentation: https://converter.studio/developers

== Installation ==

1. Install via OpenAdmin under Settings > Modules > Add plugin, or extract the release archive into `/etc/openpanel/openpanel/plugins/converter-studio`.
2. Enable the `converter-studio` module in OpenAdmin and assign it to hosting plan feature sets.
3. Open **Plugins > File Converter > API Settings** in OpenPanel and add your API key from https://converter.studio/account#api-keys (free accounts include daily credits).

== Changelog ==

= 1.0.0 =
* Initial MIT open-source release for OpenPanel 2.0.35+.
* Supports image optimization (HEIC/RAW/PNG/JPG -> WebP/AVIF/JPG), PDF <-> DOCX/XLSX/Markdown with OCR, PDF/video compression, and file-based data conversions.
* Strict `/var/www/html` path confinement, symlink escape rejection, atomic writes, and 0600 configuration storage outside webroot.
