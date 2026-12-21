@if(!empty($suspended))
docRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
errorpage 503 {
  url /account-suspended.html
}
rewrite  {
  enable 1
  logLevel 0
@if (!empty($http_acme_challenges_enabled))
  RewriteRule ^/(?!account-suspended.html)(?!\.well-known/acme-challenge/).*$ - [R=503,L]
@else
  RewriteRule ^/(?!account-suspended.html).*$ - [R=503,L]
@endif
}
@endif
docRoot                   /home/{{ $user }}{{ $relative_document_root }}
vhDomain                  {{ $domain }}
@if (!empty($aliases))
vhAliases {{ implode(', ', $aliases) }}
@endif
enableGzip                1

errorlog /opt/panelalpha/shared-hosting/webserver-logs/openlitespeed/{{ $domain }}/error.log {
  logLevel                WARNING
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

accesslog /opt/panelalpha/shared-hosting/webserver-logs/openlitespeed/{{ $domain }}/access.log {
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

index  {
  useServer               0
  indexFiles              index.php, index.html
  autoIndex               0
  autoIndexURI            /_autoindex/default.php
}

errorpage 403 {
  url                     /{{ $user }}-error-pages/403.html
}
errorpage 404 {
  url                     /{{ $user }}-error-pages/404.html
}
errorpage 500 {
  url                     /{{ $user }}-error-pages/500.html
}
errorpage 502 {
  url                     /{{ $user }}-error-pages/502.html
}
errorpage 503 {
  url                     /{{ $user }}-error-pages/503.html
}

scripthandler  {
  add                     lsapi:{{ $user }}-{{ $domain }} php
}
@if (!empty($cookie_isolation_php_prepend))

phpIniOverride  {
  php_admin_value auto_prepend_file {{ $cookie_isolation_php_prepend }}
}
@endif

expires  {
  enableExpires           1
}

accessControl  {
  allow                   *
}

extprocessor {{ $user }}-{{ $domain }} {
  type                    lsapi
  address                 {{ $user }}:{{ $php_port }}
  maxConns                {{ $lsphp_max_conns ?? 35 }}
  initTimeout             1
  retryTimeout            1
  respBuffer              0
  autoStart               0
}

extprocessor {{ $user }}-phpmyadmin {
  type                    proxy
  address                 http://phpmyadmin-users.shared-hosting.palocal:80
  maxConns                10
  initTimeout             5
  retryTimeout            5
  respBuffer              0
}

@if (!empty($http_acme_challenges_enabled))
context /.well-known/acme-challenge/ {
  type                    static
  location                {{ $http_acme_challenges_dir }}/
  allowBrowse             1
  addDefaultCharset       off
}
@endif

context / {
  location                $DOC_ROOT/
  allowBrowse             1
  rewrite  {
    enable                  1
    logLevel                0
    RewriteEngine On
    RewriteBase /
    RewriteFile .htaccess{{-- First: after the front controller below, a .htaccess redirect of a URL that is not a file
     never ran, as every missing path had already gone to /index.php. --}}
    RewriteRule ^index\\.php$ - [L]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule . /index.php [L,QSA]
  }
}

context /{{ $user }}-error-pages/ {{{-- OpenLiteSpeed serves an error page as a request for its URL, and the site's
     own rewrites (its .htaccess included) would send that to the application's index.php, a path not under the document
     root: the 404 of the deny rule below came back as WordPress's answer, a 301 to `debug.log/`. --}}
  location                /opt/panelalpha/shared-hosting/webserver-config/error-pages/
  allowBrowse             1
  rewrite  {
    enable                  0
  }
}

rewrite  {
  enable                  1
  autoLoadHtaccess        1
  logLevel                0
  RewriteEngine On
  # Never served: the per-domain PHP settings, and logs, database dumps, backups, editor leftovers, .env files and VCS folders left in the document root.
  RewriteRule (?:\.(?:log|sql|bak|save|orig|swp|swo)|\.sql\.[^/]+|/wp-config\.php[^/]+|[^/]~|/\.user\.ini|/\.env(?:[._-][^/]*)?|/\.(?:git|svn|hg)(?:/.*)?)\.*$ - [NC,R=404,L]
@if (!empty($behind_front))
  # PHP sees the port the visitor used (the front's X-Forwarded-Port), not this server's own 8098.
  RewriteCond %{HTTP:X-Forwarded-Port} ^[0-9]+$
  RewriteRule .* - [E=SERVER_PORT:%{HTTP:X-Forwarded-Port}]
@endif
@if (!empty($cookie_isolation_rewrite))
{!! $cookie_isolation_rewrite !!}
@endif
@if (empty($suspended) && !empty($redirect_url))
  RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
  {{-- A % in the target is a backreference to the rewrite engine; \% is the literal one. --}}
  RewriteRule ^ {!! str_replace('%', '\\%', $redirect_url) !!} [R=301,L]
@elseif (empty($suspended) && !empty($force_https_redirect))
  RewriteCond %{HTTPS} !on
  RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
@endif
  RewriteCond %{QUERY_STRING} pmassotoken=
  RewriteRule .* - [E=pmapass:1]
  RewriteCond %{HTTP_COOKIE} PMASignonSession
  RewriteRule .* - [E=pmapass:1]
  RewriteCond %{REQUEST_URI} ^/phpmyadmin$
  RewriteRule ^ /phpmyadmin/ [R=301,L]
  RewriteCond %{REQUEST_URI} ^/phpmyadmin/
  RewriteCond %{ENV:pmapass} =1
@if (!empty($cookie_isolation_proxy_gate))
{!! $cookie_isolation_proxy_gate !!}
@endif
  RewriteRule ^/phpmyadmin/(.*)$ http://{{ $user }}-phpmyadmin/$1 [P,L]
}

@if (!empty($ssl_enabled))
vhssl  {
  keyFile                 {{ $ssl_cert_key_file }}
  certFile                {{ $ssl_cert_pem_file }}
}
@endif

module cache {{{-- LSCache keeps what the application marks cacheable (X-LiteSpeed-Cache-Control, as the LiteSpeed
     Cache plugin sends), never every response: with the policy on, a PHP page without Cache-Control headers was kept
     for an hour per visitor and twelve publicly, so a changed site, PHP setting or logged-in page showed the old one. --}}
  storagePath {{ $cache_store_path }}
  checkPrivateCache 1
  checkPublicCache 1
  maxCacheObjSize 10000000
  maxStaleAge 0
  qsCache 1
  reqCookieCache 1
  respCookieCache 1
  ignoreReqCacheCtrl 0
  ignoreRespCacheCtrl 0
  enableCache 0
  expireInSeconds 43200
  enablePrivateCache 0
  privateExpireInSeconds 3600
  ls_enabled {{ $cache_enabled }}
}