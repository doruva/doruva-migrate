<p align="center"><a href="https://doruva.com/en/products/wordpress-plugins/doruva-migrate/"><img src=".github/assets/social-preview.png" alt="Doruva Migrate" width="100%"></a></p>

<h1 align="center"><img src=".github/assets/icon.svg" alt="" width="40" height="40" align="top"> Doruva Migrate</h1>

<p align="center">Back up and move WordPress sites in one click. Smart URL and path replacement, chunked uploads of any size, scheduled backups and WP-CLI.</p>

<p align="center"><a href="https://github.com/doruva/doruva-migrate/releases/latest"><img alt="version 1.0.6" src="https://img.shields.io/badge/version-1.0.6-0e7a57?style=flat-square"></a> <img alt="WordPress 6.4+" src="https://img.shields.io/badge/WordPress-6.4%2B-21759b?style=flat-square"> <img alt="tested up to 7.2" src="https://img.shields.io/badge/tested_up_to-7.2-21759b?style=flat-square"> <img alt="PHP 7.4+" src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?style=flat-square"> <a href="LICENSE"><img alt="license GPLv2+" src="https://img.shields.io/badge/license-GPLv2%2B-0b0f14?style=flat-square"></a></p>

<p align="center"><a href="https://github.com/doruva/doruva-migrate/releases/latest"><b>Download the latest release</b></a> · <a href="https://doruva.com/en/products/wordpress-plugins/doruva-migrate/">Product page</a> · Made by <a href="https://doruva.com">Doruva</a></p>

## Description

Doruva Migrate exports your whole site – database, media, themes and plugins – into a single `.doruva` archive and imports it anywhere. Agencies use it to move a site from a local development install to the client's domain, to clone staging sites and to keep restorable backups.

Everything runs in short, resumable steps, so large sites work on ordinary shared hosting: there is no PHP time limit to hit and no upload limit to raise.

### Export

* One click: database, media library, themes, plugins, must-use plugins and other wp-content folders.
* Exclude media, themes, plugins, inactive plugins or themes, spam comments, post revisions, cache folders or your own path patterns. Database only or files only.
* Your backup folder, cache folders, `.git` and `node_modules` are always skipped.
* Optional find & replace inside the exported database (the live site is never changed).
* Optional password protection with AES-256 (when OpenSSL is available).
* Live progress: stage, percentage, file count, archive size, elapsed and remaining time, cancel button.

### Import and migrate

* Chunked upload of archives of any size – `upload_max_filesize` does not matter.
* Choose an archive from the backups list or import from a URL (off by default).
* Every block of the archive is checksummed and verified **before** anything on the site is touched. Truncated or corrupted files are rejected.
* The database is imported into temporary tables and swapped in at the very end (atomic `RENAME TABLE` on MySQL/MariaDB). If anything fails before that point, your database is unchanged.
* Table prefix conversion, including the `user_roles` option and user capability keys.
* Your site URL, home URL and database credentials are kept. Doruva Migrate stays active.
* Afterwards permalinks are regenerated (and `.htaccess` on Apache), caches and transients are cleared, Elementor CSS is regenerated and the database is upgraded when the archive came from an older WordPress.

### Smart URL and path replacement

The old site URL is replaced in every form it can appear in:

* `http://`, `https://` and protocol-relative `//`, with and without `www`;
* JSON-escaped (`http:\/\/old.test`) – Elementor data, block attributes, plugin settings;
* URL-encoded and double URL-encoded;
* inside PHP serialized data, including nested serialized strings. String lengths are recalculated by a byte-level parser; objects are never instantiated. Values that cannot be processed safely are left untouched and reported.

Absolute server paths (ABSPATH, wp-content, uploads) are replaced with forward slashes, back slashes and escaped variants. Moving between a subfolder and the domain root, between http and https, from `localhost:port` to a real domain, or between Windows and Linux servers works the same way.

### Backups

* List with date, size, contents, source site and labels; rename, download, restore and delete.
* Downloads are streamed through an authenticated handler. The backup folder has a random name and is protected with `index.php`, `.htaccess` and `web.config`.
* nginx does not read `.htaccess`. There the random folder name and the empty index files keep archives private; to block the folder completely, add `location ~* ^/wp-content/doruva-migrate- { deny all; }` to the server block.
* Encrypted archives use AES-256 with a key derived from your password (PBKDF2-SHA256, 100,000 iterations). Encryption keeps the content private; the checksums detect damaged files but are not a signature, so only import archives from sources you trust.
* Scheduled backups (daily, weekly, monthly) with WP-Cron, keeping the last N.

### Find & Replace

Serialization-safe search and replace for the current database with a dry run that shows the number of matches per table and column. Smart mode generates all URL and path variants automatically.

### Emergency restore script

Generate a standalone `doruva-restore-<key>.php`, protected by a one-time password, for when the admin area of a site cannot be reached. Upload it with an archive to the WordPress folder, open it in the browser and it restores files and database with the database settings of the existing `wp-config.php`, replaces URLs and paths and deletes itself. It does not change `wp-config.php` or `.htaccess` and does not download anything. Its progress and the temporary database dump are kept in a protected folder in `wp-content/uploads` that is removed at the end. Until then it can only be used with the password, and repeated wrong passwords lock it for 15 minutes. Delete the script and the archive yourself if you do not finish a restore.

### WP-CLI

`wp doruva-migrate export`, `wp doruva-migrate import <file>`, `wp doruva-migrate list` and `wp doruva-migrate search-replace <old> <new> [--dry-run]`.

### Privacy

Doruva Migrate does not contact any external service. Import from a URL is disabled by default and only downloads the URL an administrator enters.

## Installation

1. Upload the `doruva-migrate` folder to `/wp-content/plugins/` or install it from the Plugins screen.
2. Activate it.
3. Open **Doruva Migrate** in the admin menu: Export on the source site, Import on the destination.

## Frequently Asked Questions

### My wp-config.php defines WP_HOME / WP_SITEURL (Docker, reverse proxy, tunnel, Local, Bedrock). Is that a problem?

No. Doruva Migrate records both the address in the constant and the address stored in the database, and replaces both. The Export screen warns when they differ. After an import the result screen counts how many rows still contain an old address and offers a one-click replacement if any are left.

### Why was I logged out after an import?

The user table now comes from the archive. Log in with a username and password of the source site.

### Does it work with large sites?

Yes. Export, upload and import run in short steps (8 seconds by default) and use about 1 MB blocks of memory. Archives larger than 2 GB need 64-bit PHP.

### Which databases are supported?

MySQL and MariaDB. Sites running on SQLite through the SQLite Database Integration plugin can be exported and imported as well, also across engines (MySQL ↔ SQLite) for WordPress core tables and typical plugin tables.

### Is multisite supported?

Not in version 1.0. Multisite networks are detected and refused with a clear message.

### What is not replaced?

Base64 encoded data and root-relative links such as `/old-subfolder/page` are not changed. Custom serialized objects (`C:` format) are left untouched and reported.

### Where are the backups stored?

In `wp-content/doruva-migrate-<random>/` on your server. The storage layer is built for additional (cloud) providers in the future.

### Is the archive format open?

Yes. It is a simple documented, append-only container (see `includes/engine/class-archive-format.php`) with per-block CRC32 checksums and a chained SHA-1 digest.

## Screenshots

**Export: one click, with pre-flight server checks.**

<img src=".github/assets/screenshots/screenshot-1.png" alt="Export: one click, with pre-flight server checks." width="100%">

**Import: drop a .doruva archive or pick an existing backup; nothing changes until you confirm.**

<img src=".github/assets/screenshots/screenshot-2.png" alt="Import: drop a .doruva archive or pick an existing backup; nothing changes until you confirm." width="100%">

**Backups list with labels, contents, downloads, scheduled backups and the emergency restore script.**

<img src=".github/assets/screenshots/screenshot-3.png" alt="Backups list with labels, contents, downloads, scheduled backups and the emergency restore script." width="100%">

**Find & Replace with a dry run per table and column.**

<img src=".github/assets/screenshots/screenshot-4.png" alt="Find & Replace with a dry run per table and column." width="100%">

**Settings: scheduled backups, exclusions and performance.**

<img src=".github/assets/screenshots/screenshot-5.png" alt="Settings: scheduled backups, exclusions and performance." width="100%">

## Changelog

### 1.0.7

* Security: archive paths with "." segments are rejected, so no entry can reach a protected file such as wp-config.php.
* Security: the emergency restore script keeps its progress and the temporary database dump as non-executable data in a protected folder in wp-content/uploads, removed when the restore ends. The archive key in it is encrypted.
* Change: the emergency restore script restores over an existing WordPress installation and reads the database settings from its wp-config.php. It no longer writes wp-config.php or .htaccess and no longer downloads WordPress.
* Change: all database statements run through $wpdb.
* Change: plugins and themes stored outside wp-content (WP_PLUGIN_DIR, custom theme root) are exported from and restored to their configured folders.
* Change: translations are delivered by translate.wordpress.org.

### 1.0.6

* Fix: after the database was activated, a security or connector plugin of the imported site could reject the remaining import requests (for example "invalid key" or "not connected" errors) and the import stopped at 97% with an error, although the site had already been moved. Requests that carry the valid one-time import key now reach the import even when another plugin blocks REST requests without a login.
* Fix: if the last step still cannot run, the import screen now says that the site was imported and asks you to log in, instead of showing a failure. The last step (permalinks and caches) then finishes automatically on the first admin page you open.

### 1.0.5

* Fix: on sites that define WP_HOME / WP_SITEURL in wp-config.php (Docker, reverse proxies, Cloudflare tunnels, Local, Bedrock, multi-domain setups) the links in the content kept the address stored in the database, because only the address of the export request was replaced. The archive now records the stored address as well and both are replaced.
* Fix: archives made with 1.0.4 and earlier are migrated completely too: the stored home and site address are read from the imported database before the replacement starts. Works in the plugin and in the emergency restore script.
* New: the Export screen warns when WP_HOME / WP_SITEURL differ from the stored address.
* New: after an import, the number of rows that still contain an old address is counted in post content, GUIDs, post meta and options, with a one-click replacement on the Find & Replace screen when any are left.
* New: frequent hosts in post GUIDs that are not an address of the source site (for example an old staging domain) are listed as suggestions; they are replaced only if you tick them.
* WP-CLI: export warns about WP_HOME / WP_SITEURL; import prints the check and the command to fix what is left.

### 1.0.4

* Security: database import now accepts only the statements Doruva Migrate itself writes (DROP TABLE, CREATE TABLE, INSERT) for tables with the site's prefix; anything else stops the import before the database is touched.
* Security: archives containing unsafe file paths are rejected as a whole before anything is written.
* Security: decompression and manifest size limits; protected files and folders are now matched case-insensitively.
* Security: import from URL checks free disk space while downloading and cannot fill the disk.
* Fix: the emergency restore script wrote an invalid line into a newly created wp-config.php.
* Hardening: the restore script validates the site address, downloads WordPress core over HTTPS only, and generated scripts that were never downloaded are removed after one hour.
* Readme: added the nginx rule for the backup folder and clarified what archive encryption protects.

### 1.0.3

* Links: the plugin page link now points to the new doruva.com product page (English, with the Turkish page in the Turkish translation).

### 1.0.2

* Brand: the emergency restore page now shows the official Doruva mark.

### 1.0.1

* Brand: the admin menu icon and page header now use the official Doruva mark.
* Brand: the admin interface accent colour is now Doruva green (#0e7a57, WCAG AA with white text).

### 1.0.0

* First release.

## Upgrade Notice

### 1.0.0

First release.

## Installation from this repository

The easiest way is the ready-to-install ZIP on the [latest release](https://github.com/doruva/doruva-migrate/releases/latest) page: upload it under **Plugins → Add New → Upload Plugin** and activate it.

To use the source instead, clone the repository into `wp-content/plugins/doruva-migrate` (the folder must be named `doruva-migrate`) and activate the plugin.

## License

GPLv2 or later. See [LICENSE](LICENSE).
