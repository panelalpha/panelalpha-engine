# Domains and HTTPS

Every project has at least one hostname, the address visitors type. This page is about making that a name you own, with a working padlock.

> **Two different certificates, do not confuse them.** Your *sites* have certificates, and *the engine itself* has one for its API and its connection to your AI assistant. This page is about site certificates. The engine's own is on [Install](../02-getting-started/install.md#if-connecting-asks-you-to-trust-a-certificate). A common source of confusion is a site working perfectly in a browser while an assistant still cannot connect, or vice versa: different certificates, different problems.

## Adding your own domain

**Point DNS at your VPS first.** Let's Encrypt issues a certificate by checking that it really reaches your VPS at that name. If the name does not resolve here yet, the request fails, and there is nothing the engine can do about it.

1. At your DNS provider, create an **A record** for the name (for example `shop.example.com`) pointing to your VPS's public IPv4 address.
2. Wait for it to take effect. Check with `nslookup shop.example.com`. It should return your VPS's address. This can take minutes or, on some providers, hours.
3. Then ask your assistant:

```text
Add the domain shop.example.com to this project and request a Let's Encrypt
certificate for it.
```

Open `https://shop.example.com/` in a browser. You want a padlock with no warning.

A name below a domain another project on this server holds is refused, as an addon domain, as an alias and as the domain of a new project, a clone or a staging copy, with the code `domain_in_other_project`: while another project has `example.com`, only that project can add `shop.example.com`. A live project and its staging copies count as one project here.

A name under `panelalpha.online` is refused as an addon domain, and as the name given to a clone or a staging copy, with the code `domain_proxy_zone`: only PanelAlpha Online registers and serves those names. Add it as a tunnel of an existing domain instead.

### The certificate comes by itself

A domain starts on a certificate the engine signs itself, so adding it never waits for Let's Encrypt. Every five minutes the engine looks for domains still on that certificate, and once a domain resolves to this server and answers on port 80, it requests a Let's Encrypt certificate for it, the same one a manual request gets. A domain added before its DNS was ready gets one minutes after the DNS takes effect, with nobody pressing anything.

A domain that does not resolve here yet is checked again after 5 minutes, then 10, 20 and so on, up to once a day, so a name whose DNS never moves here costs nothing and spends no Let's Encrypt allowance. A domain under a zone every engine shares (`panelalpha.online`, `panelalpha.direct`, `sslip.io`, `nip.io`) is left on the self-signed certificate while `ssl_shared_zone_issuance` is off ([below](#troubleshooting)). A certificate you installed yourself is never replaced. `pae ssl:project-cert:auto` runs the check now; `pae settings:set ssl_auto_issuance 0` turns it off for the whole server, and an operator who does that requests each certificate with `pae ssl:project-cert:request`.

## The name you get if you do not supply one

If you create a project without naming a domain, the engine picks the best public name it can. It tries, in order:

1. **`<project>.<your base domain>`**, if you have configured a base domain for sites. The best option: you control it.
2. **A `panelalpha.online` name**, if your VPS has a public IPv4. Works immediately with no DNS setup from you. Skipped when the engine is set to give new projects its own names instead (below).
3. **A name derived from the engine's own certificate.**
4. **`<project>.local`**, which resolves nowhere.

**A `.local` name is not a public website.** The application built and started correctly; it has no address the world can reach. This is why such deploys are marked `partial`. Attach a domain you control before putting more work into the site.

A `panelalpha.online` name is yours for as long as the project exists, and is released again when you remove it. A domain that is itself such a name answers only through it: removing that tunnel takes the site off the internet, so the engine asks for `confirm` first and refuses the removal without it (`confirm_required`). The same goes for a staging copy or clone that got a name of its own there, and for a create or copy that fails: the name it was given is released with it.

PanelAlpha Online serves those names through its own proxy, which passes a request on without a `multipart/form-data` body; pages, downloads and a form that posts only plain fields are unaffected, while **every upload sent through such a name fails**: a file in phpMyAdmin, a media file in WordPress ([phpMyAdmin](../05-capabilities/databases.md#troubleshooting)). A name that points straight at the server takes the same upload at once.

The server operator can switch the `panelalpha.online` step off for every new project. With the engine setting `default_tunnel` set to `none`, a project created without a name gets step 1 or step 3 above, and nothing is registered at PanelAlpha Online. The value `panelalpha`, or no value, keeps the order above. A request that names `panelalpha` or `none` itself always wins over the setting. Change it with `pae settings:set default_tunnel none`, or with `pae configure address`: [CLI commands](../06-commands/pae-cli.md#configuring-the-engine).

## Extra names for an app that needs them

Some applications answer on a few fixed names next to their main one, for example an API on its own hostname. On a `panelalpha.online` name, a project can add a few sibling names beside its own, such as `api-shop.panelalpha.online` next to `shop.panelalpha.online`. Each one has a trusted certificate, reaches the same site, and arrives with the name the visitor typed, so the application can tell them apart:

```text
Add api-shop.panelalpha.online as an extra name for shop.panelalpha.online.
```

This works for applications that let you choose those names (an `API_DOMAIN` setting or similar). An application that insists on a name *under* its own, such as `api.shop.panelalpha.online`, cannot get one on `panelalpha.online`. Give it a domain of your own, point its DNS at this server, and add the extra names (`api.shop.example.com`, ...) to the project as well, as addon domains, each with its own certificate.

## A preview address

To show a site before its domain points here, ask for a preview address. It is a `panelalpha.online` name that opens the site over HTTPS, and it stops working when its time is up, to within a few seconds: after 24 hours, unless you ask for another time (5 minutes up to 30 days):

```text
Give shop a preview address that lasts 3 days.
```

If you do not name the address, the engine picks one that starts with `preview-`. The site answers as itself, so an application tied to its real domain, WordPress for example, does not send visitors off to that domain. The browser stays on the preview name.

## Reach a site through Cloudflare

Instead of pointing a DNS record at this VPS, you can have visitors reach a repository-deployed site through Cloudflare, with Cloudflare providing HTTPS. You save a Cloudflare API token on the project, then ask the assistant to attach the hostname:

```text
Attach shop.example.com to this project through a Cloudflare tunnel.
```

The full process, including the exact token permissions, what the engine does automatically, and how to check and remove it, is on its own page: [Cloudflare](cloudflare.md).

## PHP version, on traditional PHP hosting

Repository deploys pick their PHP version from your `composer.json`, so this does not apply to them. On traditional PHP hosting, you set it per domain. If the assistant cannot change it, see [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

```text
List the available PHP versions, then set shop.example.com to PHP 8.2.
```

## PHP settings, on traditional PHP hosting

The same limit applies: repository deploys do not use these. On traditional PHP hosting, each domain can have its own PHP settings, such as `memory_limit`.

```text
Show the PHP settings for shop.example.com.
Set memory_limit to 256M on shop.example.com, and keep the other PHP settings
that are already there.
```

Saving replaces the whole set for that domain. If you name only `memory_limit`, the other settings on that domain are removed. Asking to clear them removes the set. A saved set reaches the site within a few seconds: PHP keeps a directory's settings in a cache the engine limits to three seconds, so nothing is restarted and the requests already running finish on the settings they started with. A project whose PHP handler has not started again since an engine update still caches those settings for five minutes; there the engine tells that handler's workers to quit on a save: each finishes the request it is running, and the next request gets a fresh worker with the saved set.

This is not the project's own PHP settings. Those belong to the project and, like these, apply only to traditional PHP hosting: [Change the PHP version](wordpress-and-apps.md#change-the-php-version).

## Extra routes

The engine already sends HTTP and HTTPS for your project hostnames to the right site. A **proxy rule** is extra routing on that public webserver: send a hostname or a port to a specific destination. Most sites never need one.

```text
List the proxy rules on this engine.
```

Do not add a rule that opens a public port for an application that already has a hostname. Traffic is supposed to arrive at the engine's webserver, which routes it into the right project: [Security](security.md#the-firewall). An application that needs a port of its own says so in its `panelalpha.yaml`: [Ports and the server's name an application asks for](#ports-and-the-servers-name-an-application-asks-for).

Two rules cannot serve the same hostname on the same port, and two TCP or UDP rules cannot listen on the same address and port: the second one is refused, also when it was saved switched off and is switched on later. A rule that belongs to a project can only send traffic to that project's own app, named by the project's name. The engine refuses any other destination: another project, an address, the engine's own services (its database server, its API, its image registries) or the server itself. Its hostname, if it has one, must be one of the project's own domains or aliases: a project cannot answer for another project's site, on any port. A rule that belongs to the engine (a system rule) is yours as the server's administrator and may point anywhere the server reaches, the engine's own services included. Its port is opened in the firewall like any other, so a system rule to the database server puts that database on the internet.

On port 443 a rule named after a container project's domain is served with that domain's certificate. Any other HTTPS rule, a wildcard such as `*.example.com` included, is served with a publicly trusted certificate the server's administrator put on the server, when one covers its name: a Let's Encrypt certificate in `/etc/letsencrypt/live` (for a wildcard, one from `certbot certonly` with a DNS-01 challenge), or the engine's own certificate. The one naming the rule exactly wins, then the one that expires last. A certificate installed on a project's domain is never used for such a rule, since any project can install one for any name. The rule follows that certificate: the engine checks every hour, so a renewed certificate is served, and one that is removed, expires or stops covering the rule gives way to another that covers it, or to the default one. `pae proxy:rule:refresh-certificates` applies a change at once. A rule without a hostname, or one no such certificate covers, is served with the server's default self-signed certificate, so visitors get a certificate warning. So is a rule named after a container project's domain that was added without SSL (`no_ssl`): that domain's site has no HTTPS server to carry it. A rule named after an alias, or after a domain of a traditional PHP project, is never served, because that site answers for the name itself; a rule named after a container project's domain serves its aliases too. The answer that creates or switches on any of these rules says so in `warnings`, and `pae proxy:rule:create` and `pae proxy:rule:update` print the same warning.

A rule named after a domain is served by that domain's own site, which takes it only under the domain's name and only in a container project; it then serves the domain's aliases too. A rule named after an alias, or after a domain or alias of a traditional PHP project, is refused, whoever owns it: that site already answers for the name, so the rule would never be served.

## Ports and the server's name an application asks for

An application can say in its `panelalpha.yaml` that it needs more than a hostname: a TCP or UDP port on the server (a game server, MQTT, SMTP), or the server's own name instead of a name of its own (a control panel that should answer on the address the server is known by).

```yaml
domain: host               # the server's own name; leave it out for a name of the project's own
public_ports:
  - { listen: 8081, to: 3000, transport: tcp }
  - { listen: 27015, transport: udp }     # to defaults to listen, transport to tcp
```

`listen` is the port on the server. `to` is the port the application listens on in its project. `port:` is unchanged: it is still where the project's hostname sends HTTP. Ports 80 and 443 and the engine's own ports cannot be listed. The file's other settings: [panelalpha.yaml](../07-supported-projects/panelalpha-yaml.md).

Nothing happens until you allow it, because whoever writes the repository would otherwise be opening ports on your server:

```bash
pae system:public-routing:allow <project> --ports --host-domain
```

- **Ports** open at once, as proxy rules belonging to the project, and the firewall opens with them. Removing a line from the file closes its port on the next deploy. A port another project or a service on the server already uses is skipped, with a warning in the deploy log, and the deploy carries on.
- **The server's own name** is the one the engine's certificate is issued for (`cert_domain`). The first deploy allowed to makes it the project's main domain, served with that certificate, and keeps the name the project had. That happens once: afterwards the project's domains are its own to change ([moving to another domain](#moving-a-project-to-another-domain-or-https-port)), and no later deploy moves it back, whether the file still asks or not. A project whose permission you take back leaves the name at once, back on the name it had. Only one project can hold the server's name, and without the permission no project can take it through the API either, as a main domain, an addon or an alias. An engine with no name of its own (installed without `--domain`) has none to give.
- `pae system:public-routing:deny <project>` takes both back at once. `pae system:public-routing:list` shows who is allowed what, and what each project's last deploy applied.

The project's `public_routing` says the same once a deploy has read the file: what it asks for, what you allowed, and each port's state, `open`, `refused` or `not_allowed`, with the reason.

A project on the server's name shares cookies with the engine's own `:2011`, since cookies ignore ports. Allow it only for an application you trust as much as the engine.

## Moving a project to another domain or HTTPS port

Every domain of a container project answers with its application, not only the main one. The main domain is the address the application is told (`PA_PUBLIC_URL`). Moving to another name takes three steps, and the old address keeps working until the last one:

1. **Add** the new domain and request its certificate.
2. **Make it the main domain.** The old main domain becomes an addon domain and keeps answering. The project is redeployed so the application is told its new address. An env var you set to the old address (`APP_URL=https://shop.panelalpha.online`, or another port or path on that name) follows to the new one; any other value stays as you set it.
3. **Delete** the old domain. Its name is free for another project.

```text
Make shop.example.com the main domain of shop. Once https://shop.example.com/
works, delete shop.panelalpha.online.
```

The new main domain has to be an addon domain: a subdomain is refused (add the name as an addon first). On traditional PHP hosting the switch works the same way and takes a moment: each domain keeps its own document root and certificate, so the site under each name stays what it was, nothing is redeployed and no certificate is requested. Only what the project counts as its main site follows the new main domain: the address it is listed under, the default folder of `pae git:connect` and of WP-CLI when WordPress was not installed by the engine, and the PHP version WP-CLI runs with. A WordPress site keeps the address saved in its settings; change that with a search-replace if the site should move to the new name. Of two changes of the main domain made at once, a switch or a rename, the first goes through and the other is refused with 409 (`project_busy`) and changes nothing. Without the assistant: `pae project:domain:main shop.example.com --project=shop`.

Ports work the same way. A domain of a container project answers HTTPS on 443 unless you give it other ports: add the port, make it the domain's main port, then remove 443 if it should stop answering there.

```bash
pae project:domain:https-ports shop.example.com --project=shop --ports=443,8443
pae project:domain:https-ports shop.example.com --project=shop --main=8443
pae project:domain:https-ports shop.example.com --project=shop --ports=8443
```

- The main domain's main port is part of the address the application is told: `PA_PUBLIC_URL` becomes `https://shop.example.com:8443`, and `PA_PUBLIC_HOST` `shop.example.com:8443`, as a browser sends it. Changing it redeploys the project.
- A port other than 443 needs the operator's permission (`pae system:public-routing:allow <project> --ports`). The firewall opens with the port and closes when no domain uses it any more. Taking the permission back puts every domain of the project on 443 again.
- Projects share a port by name, as they share 443. A port a proxy rule or another service on the server uses is refused.
- Once 443 is not one of a domain's ports, plain HTTP on port 80 redirects to the main port.
- A name never answers for two projects on two ports: cookies ignore ports, so the two would share them. To give a name to another project, the first one leaves it completely.

## Removing and renaming a domain

Every deploy routes all of a container project's domains to its application again, so a domain you added is served without further steps.

A project's main domain cannot be deleted. To change it, make another domain the main one first ([above](#moving-a-project-to-another-domain-or-https-port)), or ask for it to be renamed. A rename redeploys a container project so the application is told its new address, and is refused while a deploy of it is queued or running: ask again once that has ended. If the rename fails part way, the engine puts the routing back as it was. A name given with `www.` is taken as the name under it, the way adding a domain takes it: renaming to `www.shop.example.com` makes `shop.example.com` the main domain and keeps `www.shop.example.com` answering as its alias, never `www.www.shop.example.com`. The old main domain's own `www.` alias moves to the new name and its other aliases stay. A rename keeps the certificate of the old name for ten minutes: add that name again as a domain, or rename the main domain to it, within them, and it keeps the certificate it had. Added any later, the name gets a certificate of its own, never the one it had before. Deleting a domain removes its certificate and private key at once, so a name deleted and added again always gets a certificate of its own. A main domain is not renamed to a name under `panelalpha.online`: add that name as a tunnel instead. Renaming a main domain that is a `panelalpha.online` name releases that name on PanelAlpha Online; any other tunnel of the main domain has to be deleted before the rename. A subdomain remembers the domain it belongs to, so the domain above it cannot be removed while the subdomain exists: remove the subdomain first.

A name no project holds any more, once it is deleted, renamed or its project is gone, answers 404 on ports 80 and 443. It does not show the panel. The panel answers there only on the server's own addresses (any IP address in the `Host`), `localhost`, the host name in the engine's `APP_URL` and the engine's own name (`cert_domain`, else its `.panelalpha.direct` name), as well as on its own domains. Once the panel has a domain of its own, the host name in `APP_URL` and the engine's own name redirect to the panel's address instead, so a panel moved off the server's own name by Change Domain does not keep answering there. This holds whichever webserver is at the edge: Apache, nginx, LiteSpeed and OpenLiteSpeed forward such names to nginx-proxy, which decides.

Deleting a domain keeps its files. Its folder (`~/<domain>`) and its document root stay in the project home, because they may hold the site's files or be shared with another domain. The answer lists them in `files_kept`. Delete them with the file tools or over SFTP when you no longer need them.

## Cookies between projects under one parent name

Projects named under one parent name, such as the `panelalpha.online` names or the base domain you gave the engine for sites, are different sites to you but the same site to a browser, which lets them share cookies. The engine keeps them apart. A cookie one project sets for the parent name is narrowed to that project's own name, and a request that comes from a neighbouring project's page loses its cookies unless it is a plain link the visitor followed. Nothing is set up. A login that relies on a cookie shared between such projects stops working, by design.

Where LiteSpeed or OpenLiteSpeed serves the PHP sites, the project's own PHP does this before the site's code runs, from `.panelalpha-cookie-isolation.php` at the top of the project home. A prepend the site sets itself, such as a firewall plugin's `auto_prepend_file`, still runs after it. What the site reads through `getallheaders()` still carries the cookies, and a site whose PHP settings give an `open_basedir` that leaves out the top of the home runs without it. One the site writes into its own `.user.ini` or `.htaccess` is seen when the domain is next written, so its PHP answers 500 until then: `pae project:domain:rebuild --project=<name>` does it at once. Because it runs inside the site's own PHP, it keeps ordinary sites apart but does not stop code written to get around it, which can still set a cookie for the parent name.

## Notices on every page

A banner, a notice or a script can be written into every page the engine serves, for all projects or for one: [Overlays](projects.md#overlays).

## Mail from a domain

Mail a site sends ends up in spam when its domain does not vouch for the server that sent it. The engine lists the SPF, DKIM, DMARC and MX records a domain needs for mail sent through this host, and checks which of them are published:

```text
Check the mail DNS records for shop.example.com.
```

Each record comes back as ok, missing, wrong or unknown, with the value to publish where the engine knows it. The records belong to the domain itself: a project sends mail only from its own domains and their subdomains, and the relay refuses any other sender ([sending mail](projects.md#sending-mail-through-the-server)).

The engine does not sign mail itself. A DKIM signature comes from a relay (SendGrid, Amazon SES, MailChannels or your own SMTP server) that signs for the domain. Give the assistant the relay's DKIM selector to check that record too.

## Removing an installed certificate

A certificate you install on a domain yourself (`install-ssl-cert`, or the panel's Custom Certificate) replaces the one the engine gave the site, and the engine keeps no copy of what it replaced. The way back is the way forward: `DELETE /projects/{username}/domains/{domain}/installed-ssl-cert` and `pae ssl:project-cert:remove shop.example.com` (or `ssl_cert_remove` for the assistant) drop the installed certificate and give the domain the one it would get if it were added now: the server's own where that covers the name, otherwise the one this engine is set to issue, self-signed on a stock engine. It works for a main domain, an addon domain and a subdomain alike.

The new certificate replaces all four files of the domain's (`crt`, `key`, `ca`, `pem`), so the installed key is gone, and any ACME challenge state of the name is forgotten. The webserver is reloaded and the answer is the certificate the domain carries now, the same shape `installed-ssl-cert` returns. A domain already on a certificate the engine made (one it issued, its self-signed one or the server's own) keeps it: the call answers with it and nothing is issued again, so repeating it spends no Let's Encrypt rate limit. A domain with SSL turned off has no certificate to put back and is refused.

A self-signed certificate is what browsers warn about, and `ssl:project-cert:renew` leaves a self-signed certificate alone: once the name resolves here, the engine requests a trusted one by itself within its next checks ([the certificate comes by itself](#the-certificate-comes-by-itself)), and `pae ssl:project-cert:request shop.example.com` gets one at once.

## Checking what visitors really get

The installed certificate is the file the webserver was told to load. What a browser receives can differ: DNS may point somewhere else, a CDN may sit in front, or a renewal may be waiting for a webserver reload. `ssl_check` (or `pae ssl:check shop.example.com`) connects to the site over HTTPS, as a browser does, and reads the certificate it is given:

- **public** is the server the domain's DNS points to, which is what visitors get. Its verdict is the overall `status`: `trusted`, `self_signed`, `untrusted_issuer`, `expired`, `not_yet_valid`, `domain_mismatch` or `unreadable`; or `not_resolving`, `unreachable` and `refused_address` when there was no certificate to judge.
- **engine** is this server, whatever DNS says. `serves_installed: false` means it serves something other than the installed certificate.
- **dns** shows where the name points and whether that is this server (`points_here`).

The top of the answer repeats what matters most about the certificate visitors get: `issuer`, `signer` (the authority's name, organization and country), `valid_from`, `expires_at` and `days_remaining`. Each certificate also carries its serial number, signature algorithm, key type and size, SHA-256 fingerprint and the `chain` of certificates the server sent with it.

`refused_address` means DNS points at a private or reserved address that is not this server's. The engine does not connect there.

`ssl_disabled` means the domain was added without SSL (`no_ssl`): it has no HTTPS site, so nothing is checked.

Each check waits up to a few seconds on a handshake, so the engine runs only a few at once; one more answers 429 with `Retry-After`.

```text
Is the certificate on shop.example.com really working for visitors?
```

Mode: read. Tools: `ssl_check`. Check: `status` is `trusted`, `dns.points_here` is true, `engine.serves_installed` is true, and the assistant names the signer and the expiry date. On a project's `panelalpha.online` name, `dns.points_here` is false and `engine.serves_installed` is null: that name resolves to the PanelAlpha proxy and HTTPS ends there, so check a domain of your own for these two.

## Troubleshooting

**The certificate request fails with a DNS error.**
The A record is not pointing here yet. Confirm with `nslookup shop.example.com` from somewhere other than your VPS. Also check nothing is blocking port 80, because Let's Encrypt uses it to verify ownership, even though your site will run on 443.

**The certificate request fails with `Timeout during connect (likely firewall problem)`.**
DNS is fine, but Let's Encrypt cannot reach port 80 on the VPS. Most often a firewall in your provider's control panel lets only some addresses in, so the site opens for you and not for Let's Encrypt. Port 80 has to be open to everyone, also later for automatic renewals. See [A firewall in front of the VPS](../02-getting-started/install.md#a-firewall-in-front-of-the-vps).

**The browser warns that the connection is not private.**
Either DNS is not pointing here yet, or the certificate was never issued. Ask the assistant to run `ssl_check` on the domain: `dns.points_here` answers the first, `engine.certificate.status` the second. Then ask it to request the certificate again.

**The browser trusts my site, but my AI assistant still cannot connect.**
Different certificates. Your site has a good one; the engine itself does not. See [Install](../02-getting-started/install.md#if-connecting-asks-you-to-trust-a-certificate).

**Visitors see a different certificate than the one on the project.**
Normal when the site is reached through a `panelalpha.online` name or through Cloudflare. HTTPS terminates at that layer, so the project's own certificate is not the one visitors see.

**A certificate request for a `panelalpha.online` name is refused.**
Visitors to that name already get HTTPS from PanelAlpha Online (see the previous entry), so it rarely needs one of its own. The engine refuses to request one while the engine setting `ssl_shared_zone_issuance` is off, which is the default: `panelalpha.online`, `panelalpha.direct`, `sslip.io` and `nip.io` are each one registered domain shared by every engine, and Let's Encrypt allows 50 new certificates a week per registered domain. To request one anyway, turn it on with `pae settings:set ssl_shared_zone_issuance 1`, or have the assistant call `system_ssl_config_set` with `shared_zone_issuance` true. A domain you own is not affected.

**Anything about Cloudflare tunnels or the Cloudflare token.**
Covered on the [Cloudflare](cloudflare.md#troubleshooting) page.

**"Let's Encrypt rate limit."**
Let's Encrypt caps how many new certificates you can get per week. If you have been retrying a failing request, stop, fix the DNS and wait. Retrying burns the allowance without getting you a certificate.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Replace `shop.example.com` with a name whose DNS already points at the test engine. Examples assume a project named `tshop`.

**Add a domain and get the padlock**

```text
Add the domain shop.example.com to tshop and request a Let's Encrypt
certificate for it.
```

Mode: modify. Tools: `domain_create`, `ssl_cert_request`, `ssl_cert_get`. Check: the domain is listed, the certificate is installed, and `https://shop.example.com/` opens with no warning.

**Dry run before the real request**

```text
Try the certificate request for shop.example.com against Let's Encrypt staging
first, without installing anything. Then do the real one.
```

Mode: modify. Tools: `ssl_cert_request` with `staging` or `dry_run`. Check: neither installs anything (a staging request answers `installed: false` and the domain keeps its certificate), and the real request follows only after it passes. A name that does not resolve here fails with a DNS reason, and the assistant stops retrying (rate limit).

**Domain details and search**

```text
List the domains of tshop. Show the details of shop.example.com. Which project
owns the name www.shop.example.com, if any?
```

Mode: read. Tools: `domain_list`, `domain_get`, `domain_find`. Check: `domain_find` answers for the whole engine, not one project.

**Redirects, document root, aliases**

```text
On shop.example.com: force HTTPS, add the alias www.shop.example.com, and
redirect all other requests to https://www.shop.example.com.
```

Mode: modify. Tools: `domain_update` with `force_https_redirect`, `aliases`, `redirect_enabled`, `redirect_url`. Check: a request over plain HTTP is redirected, and the new setting reads back from `domain_get`.

**Subdomain and addon domain**

```text
Add the subdomain blog.shop.example.com to tshop, and the separate domain
second-example.com as an addon domain, without requesting certificates yet.
```

Mode: modify. Tools: `domain_create` with `type`, `parent_domain`, `no_ssl`. Check: both are listed with the right type, and neither has a certificate yet (`ssl_cert_list`).

**Certificates in one view**

```text
Which domains of tshop have a certificate, who issued it, and when does it
expire?
```

Mode: read. Tools: `ssl_cert_list`, `ssl_cert_get`. Check: one row per domain, with the expiry date.

**Your own certificate**

```text
Install my own certificate on shop.example.com. The certificate, the key and
the chain are the files in /project/certs of tshop.
```

Mode: modify. Tools: `file_download`, `ssl_cert_install` with `cert`, `key`, `ca`, `ssl_cert_get`. Check: the key is not echoed back in the answer, and `ssl_cert_get` shows the new certificate.

To keep the private key out of the chat, ask for a paste link for it first (`vault_secret_create` with type `key`), paste the key on that page, and install the certificate with the `vault:<key>` reference in place of the key.

**Name under panelalpha.online, with sibling names**

```text
Give tshop a public panelalpha.online name with a trusted certificate, then add
api-tshop as an extra name beside it. Show me both.
```

Mode: modify. Tools: `tunnel_create` with `provider` panelalpha, `tunnel_list`. Check: both names open over HTTPS, and removing the extra name with `tunnel_delete` releases it so the label can be taken again.

**Preview address**

```text
Give tshop a preview address. Then show its tunnels, and when the preview
stops working.
```

Mode: modify. Tools: `tunnel_create` with `provider` panelalpha, `purpose` preview and optionally `ttl_minutes`, `tunnel_list`. Check: the name starts with `preview-`, the answer gives `valid_until` about 24 hours ahead when no lifetime was named, and the site opens on that name without redirecting to its own domain.

**HTTP-01 challenges by hand**

```text
For shop.example.com, create an HTTP-01 challenge with token test-token and
content test-content. List them, read that one, delete it, then delete all of
them.
```

Mode: full. Tools: `acme_challenge_create`, `acme_challenge_list`, `acme_challenge_get`, `acme_challenge_delete`, `acme_challenge_delete_all`. Check: each call reads back, and `acme_challenge_list` is empty at the end.

**Mail DNS**

```text
Check the mail DNS records for shop.example.com. My relay's DKIM selector is
s1.
```

Mode: read. Tools: `domain_mail_dns_get` with `check` and `dkim_selector`. Check: each of SPF, DKIM, DMARC and MX is reported as ok, missing, wrong or unknown, with the value to publish where the engine knows it. The engine does not claim to sign mail itself.

**PHP version and settings (traditional PHP hosting)**

```text
List the PHP versions available. Set shop.example.com to PHP 8.2, show its PHP
settings, set memory_limit to 256M while keeping the others, then read the
project's own PHP settings for PHP 8.2.
```

Mode: modify. Tools: `php_version_list`, `domain_php_version_get`, `domain_php_version_set`, `domain_php_directives_get`, `domain_php_directives_set`, `php_ini_get`, `php_ini_set`. Check: `php_ini_get` and `php_ini_set` need a `php_version` (here 8.2), so name it in the request. Saving the directives with only `memory_limit` would drop the others, so the assistant sends the full set. On a container project the project-level PHP settings answer is a refusal with the reason.

**Extra routes**

```text
List the proxy rules on this engine. Add one that sends port 8081 to the
project tshop's app, change it to point at port 3000, and delete it.
```

Mode: full. Tools: `proxy_rule_list`, `proxy_rule_create`, `proxy_rule_get`, `proxy_rule_update`, `proxy_rule_delete`. Check: a rule that belongs to a project can only point at that project's own app, and any other destination is refused. The rule's port is opened in the firewall and removed again with the rule.

**Switch the main domain**

```text
Make shop.example.com the main domain of tshop. When https://shop.example.com/
works, delete the old main domain.
```

Mode: full. Tools: `domain_update` with `main`, `task_get`, `domain_delete`. Check: the old main domain stays as an addon and answers until it is deleted. The project is redeployed so the app learns its new address; a project on PHP hosting is not redeployed, and each domain keeps serving its own document root. Deleting the main domain before the switch is refused. A subdomain cannot become the main domain.

**HTTPS on another port**

```text
Let shop.example.com on tshop answer HTTPS on port 8443 as well as 443, and
make 8443 the port in the project's public address.
```

Mode: full. Tools: `domain_update` with `https_ports` and `https_port`, `task_get`. Check: without the operator's permission for ports the change is refused and the assistant tells you to run `pae system:public-routing:allow tshop --ports` on the server. Afterwards `https://shop.example.com:8443/` opens and the app is told that address. Skip it where the operator has not allowed ports.

**Remove a domain**

```text
Remove www.shop.example.com from tshop.
```

Mode: full. Tools: `domain_delete`, `domain_list`. Check: the domain is gone and the main domain is untouched. Asking to delete the main domain, or a domain that still has subdomains, is refused with the reason.

## From the server

Adding hostnames, requesting certificates and attaching tunnels: [CLI commands](../06-commands/pae-cli.md#domains-and-https).
