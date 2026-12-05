# Request flow: proxy server → PHP webserver → PHP

Every visit to a site on the engine passes through up to three layers. Each has its own name, and the API, the MCP tools and `webserver.sh` all use these names:

- **`proxy_server`**: the webserver on ports 80 and 443. It is always nginx-proxy and cannot be changed.
- **`php_webserver`**: the webserver behind it that serves PHP sites. It is `account`, `apache`, `nginx`, `litespeed` or `openlitespeed`, and you choose it.
- **`php`**: what runs the PHP code inside the project's container. That is php-fpm, or lsphp behind LiteSpeed and OpenLiteSpeed.

```text
                     visitor
                        │  HTTP / HTTPS (80, 443)
                        ▼
┌──────────────────────────────────────────────────────────────────────────┐
│ proxy server: nginx-proxy                                                │
│   TLS and certificates (Let's Encrypt), ModSecurity, site passwords,     │
│   suspension pages, access logs and visitor statistics                   │
└──────┬──────────────────────────┬─────────────────────────────┬──────────┘
       │ Docker / git project     │ the panel                   │ PHP site
       ▼                          ▼                             ▼
  its own container         panel container       ┌─────────────────────────────────────┐
  (routed directly)         (routed directly)     │ PHP webserver                       │
                                                  │                                     │
                                                  │ account (default):                  │
                                                  │   Apache inside each project's      │
                                                  │   own container                     │
                                                  │                                     │
                                                  │ apache | nginx | litespeed |        │
                                                  │ openlitespeed:                      │
                                                  │   one shared webserver,             │
                                                  │   sites-backend on 127.0.0.1:8098,  │
                                                  │   serving /home/<project> for every │
                                                  │   PHP site                          │
                                                  └──────────────────┬──────────────────┘
                                                                     │ FastCGI / lsphp
                                                                     ▼
                                                  ┌─────────────────────────────────────┐
                                                  │ PHP, in the project's container     │
                                                  │   php-fpm (account, apache, nginx)  │
                                                  │   lsphp (litespeed, openlitespeed)  │
                                                  └─────────────────────────────────────┘
```

## The proxy server

nginx-proxy is the only thing listening on ports 80 and 443. Whatever PHP webserver you choose, it does the following for every site:

- **Encryption:** it ends TLS, using the site's own certificate, and gets certificates from Let's Encrypt.
- **Protection:** ModSecurity (the OWASP rules), site passwords and the page a suspended project shows all live here.
- **Logs:** it writes the access logs that visitor statistics are made from.
- **Direct routing:** Docker projects, projects deployed from git and the panel go straight from here to their own container. A PHP webserver never touches them.

What it sends on to the PHP webserver is plain HTTP inside the server. It adds the visitor's address (`X-Forwarded-For`) and whether the visit came over HTTPS (`X-Forwarded-Proto`).

## The PHP webserver

`account`, the default, keeps Apache inside each project's own container, so every project runs its own webserver. nginx-proxy sends each PHP site to its project's container.

`apache`, `nginx`, `litespeed` and `openlitespeed` run one shared webserver instead, the `sites-backend` container. It serves every PHP site from the project files in `/home/<project>`, the way engines before 2.5 did. It listens on `127.0.0.1:8098` only, so nothing outside the server can reach it, and it has no TLS and no ModSecurity of its own. It takes two things from nginx-proxy:

- **The visitor's real address,** read from `X-Forwarded-For`. This header is trusted only when it comes from nginx-proxy at `127.0.0.1`, so logs and PHP's `REMOTE_ADDR` show the visitor and not the proxy.
- **Whether the visit was over HTTPS,** read from `X-Forwarded-Proto`. Apache and nginx set `HTTPS=on` for PHP, so applications such as WordPress build `https://` links.

Pick `apache` for `.htaccess` rules, and `litespeed` or `openlitespeed` for LSCache.

## PHP

PHP always runs inside the project's own container, with the PHP version chosen for each site. Behind `account`, `apache` and `nginx` it is php-fpm, reached over FastCGI. Behind `litespeed` and `openlitespeed` it is lsphp. Changing the PHP webserver rebuilds every project's container, so each one gets the PHP its new webserver talks to.

## See what runs now

On the server:

```bash
bash /opt/panelalpha/shared-hosting/webserver.sh
```

It prints the proxy server, the PHP webserver and PHP. Over the API, `GET /api/system/webserver` answers the same with `proxy_server`, `php_webserver` and `php` (`runtime`, and the PHP `versions` a project can choose). `GET /api/system/info` carries the same values under `webserver`. Your assistant uses the tool `system_webserver_get`.

## Switch the PHP webserver

```bash
bash /opt/panelalpha/shared-hosting/webserver.sh --php-webserver <account|apache|nginx|litespeed|openlitespeed>
```

LiteSpeed takes its serial number with `--serial-no=<serial>`; without one it starts on its trial. `--set` is the earlier spelling and still works, and it takes `nginx-proxy` to mean `account`.

Over the API, the call is `PUT /api/system/php-webserver` with `{"php_webserver": "apache"}`, and `serial_number` for LiteSpeed. Your assistant uses the tool `system_php_webserver_set`. The earlier `PUT /api/system/change-webserver` with `new_webserver` (tool `system_webserver_change`) does the same thing and is deprecated.

A switch runs in the background:

1. The old shared webserver stops.
2. nginx-proxy stays in front. An engine that still has another webserver on 80/443 gets nginx-proxy first.
3. Every project is rebuilt for its new PHP, and every site's configuration is written again.
4. The new shared webserver starts. A first LiteSpeed or OpenLiteSpeed starts once before the configuration is written, so it can create its default files.

PHP sites are unavailable for a short time while their projects are rebuilt; Docker projects are not affected. Asking for the PHP webserver that already runs changes nothing. How the last switch ended is in `latest_webserver_change` in `GET /api/system/info`, and its log is in `/opt/panelalpha/log/change-webserver/latest/`.

## Engines from before 2.5

Before 2.5, an engine could have apache, nginx, LiteSpeed or OpenLiteSpeed itself on ports 80 and 443. That webserver cannot route Docker projects or the panel. Updating such an engine moves it behind nginx-proxy:

- **The front:** nginx-proxy takes ports 80 and 443. The old compose file is kept beside the new one as `docker-compose.yml-webserver.pre-php-server`.
- **The PHP webserver:** the old webserver keeps serving the PHP sites. It is now on `127.0.0.1:8098`, as the PHP webserver of the same name.
- **The projects:** they keep the PHP they had, so only the front changes. The shared webserver starts only after its configuration has been written for `127.0.0.1:8098`, so an old configuration never competes with nginx-proxy for ports 80 and 443.

An engine that was already on nginx-proxy keeps `account`.

## What changes for LiteSpeed

Behind nginx-proxy, LiteSpeed and OpenLiteSpeed no longer talk to visitors directly. Their own TLS and their HTTP/3 (QUIC) at the edge are gone: visitors get HTTP/1.1 and HTTP/2 from nginx-proxy. LSCache, `.htaccess` and lsphp work as before.
