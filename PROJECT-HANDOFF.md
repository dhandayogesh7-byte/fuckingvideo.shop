# FuckingVideo website handoff

The live site is https://fuckingvideo.shop/. The PHP application runs on HostyCare cPanel, and BigRock manages the domain and DNS. The frontend is plain HTML, CSS and JavaScript. The backend uses PHP 8.2 or later and SQLite.

## What works

- The public catalog supports search, categories, trending, playback and per-video view counts.
- Registered users can upload MP4 or WebM videos up to 500 MiB. The website sends uploads in 8 MiB parts to accommodate the hosting request-size limit.
- New uploads go into the moderation queue. Approved videos can play without signing in. Admins can review pending uploads and reports.
- Uploaded videos are stored in a private Google Drive account using production-mode OAuth with the `drive.file` scope. The website keeps moderation checks in front of the video stream and supports HTTP byte ranges. The database and uploaded thumbnails remain on the hosting account.
- YouTube suggestions show titles and thumbnails after visitor consent. The API key is stored on the server.

## Where to work

| File | Purpose |
| --- | --- |
| `index.html`, `styles.css`, `app.js`, `community.js` | Website interface, player and account workflows |
| `api.php` | Uploads, accounts, moderation, views and API endpoints |
| `platform.php` | SQLite schema, sessions, catalog and media routing |
| `drive.php`, `drive-oauth.php` | Private Drive access, storage and streaming |
| `youtube.php` | YouTube suggestions and cache |
| `migrate-drive.php`, `release-drive-copies.php` | CLI-only migration and checksum-based cleanup |
| `HOSTYCARE.md` | Hosting setup and PHP requirements |

Use a local PHP server and a fresh private directory outside the document root for development. The built-in catalog is available for playback tests. A fresh checkout has no live database, uploaded videos, credentials or tokens. Use a test Google project and test Drive account for storage changes. Keep production configuration outside the repository.

## Next task

Add an admin-only Analytics panel for daily visitors, per-video views and new watch activity for signed-in users. The current system counts views using anonymous session identifiers. Historical views cannot be attributed to individual accounts. Signed-out activity should stay anonymous.

## Collaboration

Make changes on a branch and open a pull request. Review PHP and JavaScript syntax, upload limits, moderation and signed-out playback before deploying. A code collaborator does not need the hosting or Google account password to work locally.
