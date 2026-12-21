# Request flow: proxy server → PHP webserver → PHP

Every visit to a site on the engine passes through up to three layers. Each has its own name, and the API, the MCP tools and `webserver.sh` all use these names:

- **`proxy_server`**: the webserver on ports 80 and 443. It is nginx-proxy by default; you can keep your own webserver there instead (`apache`, `nginx`, `litespeed` or `openlitespeed`), which is what engines before Docker projects had. See [Keep your webserver at the edge](#keep-your-webserver-at-the-edge).
- **`php_webserver`**: the webserver that serves PHP sites. It is `account`, `apache`, `nginx`, `litespeed` or `openlitespeed`, and you choose it, except at the edge, where the edge server serves them itself.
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
- **Protection:** ModSecurity (the OWASP rules), site passwords, the page a suspended project shows and the maintenance page all live here.
- **Logs:** it writes the access logs that visitor statistics are made from.
- **Direct routing:** Docker projects, projects deployed from git and the panel go straight from here to their own container. A PHP webserver never touches them.

What it sends on to the PHP webserver is plain HTTP inside the server. It adds the visitor's address (`X-Forwarded-For`) and whether the visit came over HTTPS (`X-Forwarded-Proto`).

## The PHP webserver

`account`, the default, keeps Apache inside each project's own container, so every project runs its own webserver. nginx-proxy sends each PHP site to its project's container.

`apache`, `nginx`, `litespeed` and `openlitespeed` run one shared webserver instead, the `sites-backend` container. It serves every PHP site from the project files in `/home/<project>`, the way Engine 1.0 did. It listens on `127.0.0.1:8098` only, so nothing outside the server can reach it, and it has no TLS and no ModSecurity of its own. It takes two things from nginx-proxy:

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

## Keep your webserver at the edge

`nginx-proxy` is the default proxy server, and it is the one configuration the engine builds and tests end to end. You can instead keep your own webserver on ports 80 and 443, the way engines before Docker projects did:

```bash
bash /opt/panelalpha/shared-hosting/webserver.sh --proxy-server <nginx-proxy|apache|nginx|litespeed|openlitespeed>
```

Over the API, the call is `PUT /api/system/proxy-server` with `{"proxy_server": "apache"}`, and `serial_number` for LiteSpeed. Your assistant uses the tool `system_proxy_server_set`.

What changes:

- **Your webserver holds 80 and 443** and serves each PHP site itself: the files in `/home/<project>`, PHP in the project's container, as the `php_webserver` of the same name would behind nginx-proxy. That is why choosing an edge server sets `php_webserver` to it, and why `webserver.sh --php-webserver` refuses while it is set: there is no separate PHP webserver to choose.
- **Docker projects and the panel** are routed by nginx-proxy, which now runs as the `sites-proxy` container on `127.0.0.1:8099`, plain HTTP. For each Docker project, and for the bare server address, your webserver writes one generic vhost: it ends TLS with that site's certificate and forwards everything, WebSocket upgrades on any path included, to `127.0.0.1:8099`, keeping the `Host` and adding `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` and `X-Forwarded-Port`. nginx-proxy trusts those headers from loopback only.
- **Everything else nginx-proxy listens on stays its own:** the Admin Area on `:8443`, the extra HTTPS ports projects use, and raw TCP/UDP proxy rules. Your webserver does not take those.
- **Site passwords, suspension pages and ModSecurity** for Docker projects stay at nginx-proxy, where they already are. PHP sites get suspension pages and ModSecurity from your webserver, as before. Site passwords and IP access rules are nginx-proxy's alone: the switch to an edge server is refused while a PHP site has either, and a PHP site cannot be given one while your webserver is in front. Maintenance mode is nginx-proxy's alone too, so at the edge it is for Docker projects only.
- **Certificates** are the same files either way: an edge server reads the certificates the engine already holds for each site, and answers the Let's Encrypt HTTP-01 challenge on port 80 from the engine's challenge store.

The choice that nginx-proxy's routing is the tested one still holds for anything your webserver cannot do. Choose `nginx-proxy` again to go back, and your webserver becomes the shared `php_webserver` behind it, so a switch changes no site's files or PHP.

A switch runs in the background and moves the two servers in a fixed order:

1. Before anything moves, a switch to an edge server checks that `127.0.0.1:8099` can be listened on and reached. If another program holds that port, or a firewall rule rejects loopback connections to it, the switch stops there and the current front keeps serving.
2. Both sides' configuration is written before either is started, and every image the switch starts is pulled (or built) while the current front still serves.
3. The inner server starts and is checked: the internal nginx-proxy on `127.0.0.1:8099`, or the shared PHP webserver on `127.0.0.1:8098`.
4. Your webserver stops and the new front starts, and the switch checks that ports 80 and 443 answer.
5. The PHP hosting projects are rebuilt on the PHP their new webserver talks to, one after another. Container projects (the panel, Docker and git projects) keep running as they are, since nothing about them changes.
6. At the edge, the PHP sites are asked over HTTPS through your webserver until they answer, for up to a minute. Any that still answer 502, 503 or 504 are named in the switch's output; the switch itself stands.
7. If any step fails, the host state is put back, the previous front is started again and the switch exits non-zero with the reason. It never reports success after a failed step.

Ports 80 and 443 are unbound for the moment between the two containers: that is the switch's only downtime.

## Switch the PHP webserver

```bash
bash /opt/panelalpha/shared-hosting/webserver.sh --php-webserver <account|apache|nginx|litespeed|openlitespeed>
```

LiteSpeed takes its serial number with `--serial-no=<serial>`; without one it starts on its trial. `--set` is the earlier spelling and still works, and it takes `nginx-proxy` to mean `account`.

Over the API, the call is `PUT /api/system/php-webserver` with `{"php_webserver": "apache"}`, and `serial_number` for LiteSpeed. Your assistant uses the tool `system_php_webserver_set`. The earlier `PUT /api/system/change-webserver` with `new_webserver` (tool `system_webserver_change`) does the same thing and is deprecated.

A switch runs in the background:

1. nginx-proxy stays in front. An engine that still has another webserver on 80/443 gets nginx-proxy first.
2. A first LiteSpeed or OpenLiteSpeed gets its default configuration copied from its image.
3. The new shared webserver's configuration is written for `127.0.0.1:8098`. Its image, and the image the projects move to, are pulled (or built) while the previous one still serves. Then it starts, and the switch waits until it listens. The shared webserver it replaces stops just before, as both use that port.
4. Every project is rebuilt for its new PHP. Each project's sites are pointed at the new webserver as soon as that project is ready, so a site is down only while its own project is rebuilt. Going back to `account`, the shared webserver keeps serving until every project has Apache in its container again.
5. A PHP site is asked through nginx-proxy. When it answers, the switch is done, and the vhosts the previous webserver kept are removed.

How long a site is down depends on what changes for its project. These are measured times for one WordPress site on a fresh Ubuntu 24.04 engine, polled every 2 seconds:

| Switch | A site was down for | Why |
| --- | --- | --- |
| Between Apache and nginx | 2 seconds | Each project's PHP stays the same php-fpm. Only the shared webserver in front of it changes. |
| From nginx to OpenLiteSpeed | 117 seconds, on a host that had never run OpenLiteSpeed | Each project's container changes from php-fpm to lsphp. On that run, the OpenLiteSpeed image was also built after nginx had stopped. The switch now gets that image ready first, so the wait for the image is no longer part of the downtime. The time without it has not been measured yet. |
| From OpenLiteSpeed (or any shared webserver) to `account` | 0 to 2 seconds | The shared webserver keeps serving until every project has Apache in its container again. |
| From `account` to a shared webserver | 3 to 52 seconds | Each project's container is replaced. The longer times were the first switch on a host. |
| A round trip between `account` and Apache, on an updated engine | about 46 and 49 seconds | As above, once each way. |

With more projects, the switch itself takes longer, but each site is down only while its own project is rebuilt.

In `account`, php-fpm listens on a Unix socket inside the project's container, which a shared webserver cannot reach. A shared webserver's project container has no Apache. So a site has nothing to serve it until its own container has been replaced and has started. Shortening this would take php-fpm on TCP in `account` too, which is a change to how every default install is isolated.

If the new webserver does not start, a project rebuild fails, or the PHP site still answers 502, 503 or 504 after a minute, the switch fails with a message saying which. The previous PHP webserver is then put back the same way. `webserver.sh` exits with 1, and `latest_webserver_change` shows the run's exit code.

Docker projects are not affected by a switch. Asking for the PHP webserver that already runs changes nothing. How the last switch ended is in `latest_webserver_change` in `GET /api/system/info`, and its log is in `/opt/panelalpha/log/change-webserver/latest/`.

## An engine whose front was another webserver

Updating an Engine 2.x that has apache, nginx, LiteSpeed or OpenLiteSpeed itself on ports 80 and 443 moves that webserver behind nginx-proxy. That webserver cannot route Docker projects or the panel.

- **The front:** nginx-proxy takes ports 80 and 443. The old compose file is kept beside the new one as `docker-compose.yml-webserver.pre-php-server`.
- **The PHP webserver:** the old webserver keeps serving the PHP sites. It is now on `127.0.0.1:8098`, as the PHP webserver of the same name.
- **The projects:** they keep the PHP they had, so only the front changes.
- **Timing:** the sites are written for nginx-proxy, and the shared webserver is started, right after the update has migrated the engine's database, not at its end.
- **A failed update:** an update that fails after this step puts the old front, and the PHP webserver it had, back with the previous release.

An engine that was already on nginx-proxy keeps `account`.

An Engine 1.0 is not updated in place to 2.x: the installer refuses it before changing anything, and it keeps its own updater. This move only applies to Engine 2.x.

## What changes for LiteSpeed

Behind nginx-proxy, LiteSpeed and OpenLiteSpeed no longer talk to visitors directly. Their own TLS and their HTTP/3 (QUIC) at the edge are gone: visitors get HTTP/1.1 and HTTP/2 from nginx-proxy. LSCache, `.htaccess` and lsphp work as before.

At the edge, LiteSpeed and OpenLiteSpeed do talk to visitors, but only for PHP sites. A Docker project's requests reach them as one proxy vhost, so LiteSpeed's HTTP/3 and LSCache do not apply to Docker projects, and a request for one takes one more local hop.
