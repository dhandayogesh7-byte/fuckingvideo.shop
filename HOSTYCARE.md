# FuckingVideo on HostyCare

The upload package contains the PHP application, the orange theme, and the demo video catalog. Existing WordPress files under `/wp` are outside the application.

## Hosting requirements

- A valid HTTPS certificate for the domain and `www`.
- PHP 8.2 or newer with `pdo_sqlite` and `fileinfo` enabled and SQLite 3.35 or newer.
- For 500 MB videos with optional 5 MB posters, set `upload_max_filesize` to at least `500M`, `post_max_size` to at least `520M`, and allow HTTP request bodies of at least 520 MB. Allow enough input time for uploads over slower connections.
- A writable private directory beside `public_html`. The application creates `fuckingvideo-private` there by default. Set `FVIDEO_DATA_DIR` to an absolute path if the hosting layout differs. Back up this directory for accounts, moderation history, and uploaded media.

## First deployment

1. Extract the ZIP in the domain document root so `index.html` and `api.php` sit beside the `assets` directory. Move the ZIP outside the public directory after extraction.
2. Run `php create-admin.php YOUR_USERNAME YOUR_EMAIL` from the site directory in cPanel Terminal and enter the password on standard input. For a shell with Bash, the following keeps the password out of the command arguments and shell history and hides it while typing.

   ```bash
   read -rs -p "New admin password: " admin_password
   printf '\n'
   printf '%s\n' "$admin_password" | php create-admin.php YOUR_USERNAME YOUR_EMAIL
   unset admin_password
   ```

3. Sign in over HTTPS. The **Admin** button opens the upload and report queues. A new upload stays private until approved. The account owner can see its status on their profile.

Users can upload MP4 or WebM files for direct browser playback. Use a browser-compatible encoding, such as MP4 with H.264 video and AAC audio, or WebM with VP9 video and Opus audio. Uploaded files retain their original encoding. Trending weighs views, likes, and visible comments from the past seven days.

## One-time setup on the live site

When a one-time setup code has been provided, open [the HTTPS admin setup page](https://fuckingvideo.shop/setup-admin.php). Enter the code there and choose your own username, email, and password. The code expires after 24 hours and is consumed when the first administrator is created. The setup page signs in the new administrator and closes further web setup. The **Admin** button is then available in the header.

## YouTube suggestions

Enable YouTube Data API v3 in Google Cloud, then restrict the API key to that API. On the live site, sign in as an administrator and open **Admin → YouTube suggestions**. Paste the key into that form and save it. The site validates the key with Google before storing it in `youtube-api.key` in the private directory, outside the web root. Google receives the key from the server, and visitors receive only public video titles and thumbnail URLs.

The section shows up to eight entries from YouTube’s India popular chart and refreshes the cache every 30 minutes when requested. The visitor chooses whether to load the section. Cards link to YouTube.
