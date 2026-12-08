# Hacker News Dashboard

A fullscreen Hacker News dashboard with three themes. PHP fetches stories on demand, shares a temporary cache across viewers, and keeps the last edition available during an outage.

## Run locally

Start PHP’s development server from this folder.

```sh
php -S 127.0.0.1:8000
```

Open [Newspaper](http://127.0.0.1:8000/), [Pop Art Comic](http://127.0.0.1:8000/?theme=popart-comic), or [Clouds](http://127.0.0.1:8000/?theme=clouds). Add `feed=new` for newest stories. Newspaper and Pop Art Comic support `qr=lead` for the lead story's QR code. Newspaper also supports `type=large`.

Clouds displays up to five stories for 15 seconds each, alongside the viewer's local date and time. The QR code opens the current story and updates as headlines rotate. Select a story marker to jump to a headline or use Tab to reveal the playback controls. Clouds refreshes the feed in the background. Newspaper and Pop Art Comic reload every minute. Clouds uses the original daytime gradient and cloud texture with adapted sprite generation code from [Clouds using CSS 3D Transforms by Jaume Sánchez (spite)](https://codepen.io/spite/pen/DgQzLv).

## Deploy on Nginx

Put this folder on the server and point Nginx at it. Use your existing PHP-FPM pool with PHP 8.4 or later and the cURL, DOM, mbstring, and PDO SQLite extensions. The server needs outbound web access to fetch stories and previews.

Add this server block to your Nginx configuration. Replace the hostname, folder path, and PHP-FPM socket with yours.

```nginx
server {
    listen 80;
    server_name hn.example.com;
    root /srv/hacker-news-dashboard;

    location = / {
        index index.php;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location /assets/ {
        try_files $uri =404;
    }

    location / {
        return 404;
    }
}
```

Validate and reload Nginx on the server, then open the site. PHP creates the cache on the first request. If you want a persistent cache, set `HN_CACHE_DIR` to a directory outside the site folder that PHP-FPM can write to.

[Nginx FastCGI documentation](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html)

## Tests

Run `php tests.php` to check ranking, caching, outage fallback, and publisher previews with fixtures.
