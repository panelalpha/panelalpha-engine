{{-- An edge server's vhost for a Docker project (OpenLiteSpeed): TLS ends at the listener, and everything goes to the --}}
{{-- internal nginx-proxy on loopback. Two generic entries, no per-path list: `context /` proxies plain HTTP and --}}
{{-- `websocket /` (a trailing slash covers every sub-URI) carries the upgrades; non-upgrade traffic falls through to --}}
{{-- the context. `accessControl` is required: without it every context answers 403. --}}
docRoot                   /opt/panelalpha/shared-hosting/webserver-config/document-root
vhDomain                  {{ $domain }}
@if (!empty($aliases))
vhAliases {{ implode(', ', $aliases) }}
@endif

errorlog /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/error.log {
  logLevel                WARNING
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

accesslog /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/access.log {
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

accessControl  {
  allow                   *
}

@if (!empty($force_https_redirect))
# The same vhost serves :80 and :443, so the redirect is a rewrite on the scheme. A vhost-level rewrite runs before
# `context /` proxies, as nginx-proxy's own :80 redirects before it routes.
rewrite  {
  enable                  1
  logLevel                0
  RewriteCond %{HTTPS} !on
@if (!empty($http_acme_challenges_enabled))
  RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
@endif
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
}

@endif
@if (!empty($ssl_enabled))
# TLS at the listener: without vhssl every name on :443 would answer with the webadmin's self-signed certificate.
vhssl  {
  keyFile                 {{ $ssl_cert_key_file }}
  certFile                {{ $ssl_cert_pem_file }}
}
@endif

@if (!empty($http_acme_challenges_enabled))
# The certificate this vhost needs is issued before it can exist: the challenge is answered here, from the same
# directory the engine's ACME flow writes it to. As the longest prefix it wins over `context /`. `allowBrowse 1` is
# what lets the token file be served; 0 answers 403.
context /.well-known/acme-challenge/ {
  type                    static
  location                {{ $http_acme_challenges_dir }}/
  allowBrowse             1
  addDefaultCharset       off
}
@endif

{{-- The visitor's address goes on in X-Forwarded-For and nothing a client sent does: with the client's copies unset, --}}
{{-- OpenLiteSpeed writes the header with the peer it accepted alone, and the internal proxy sets X-Real-IP from it. --}}
context / {
  type                    proxy
  handler                 proxy-nginx-proxy
  addDefaultCharset       off
  extraHeaders            <<<END_extraHeaders
RequestHeader unset X-Forwarded-For
RequestHeader unset X-Real-IP
  END_extraHeaders
}

# Upgrades on ANY path: the trailing slash covers every sub-URI, and only upgrade requests are routed here.
websocket / {
  address                 {{ $edge_proxy_host }}:{{ $edge_proxy_port }}
}
