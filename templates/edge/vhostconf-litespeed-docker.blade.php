<?php echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"; ?>
{{-- An edge server's vhost for a Docker project (LiteSpeed Enterprise): TLS ends at the listener, and everything goes --}}
{{-- to the internal nginx-proxy on loopback. Same two generic entries as OpenLiteSpeed, in XML: `context /` proxies --}}
{{-- plain HTTP, `websocketList/websocket` with uri `/` carries the upgrades on any path. --}}
<virtualHostConfig>
  <docRoot>/opt/panelalpha/shared-hosting/webserver-config/document-root</docRoot>
@if (!empty($force_https_redirect))
  {{-- The same vhost serves :80 and :443, so the redirect is a rewrite on the scheme, before `context /` proxies. --}}
  <rewrite>
    <enable>1</enable>
    <logLevel>0</logLevel>
    <rules>
RewriteCond %{HTTPS} !on
@if (!empty($http_acme_challenges_enabled))
RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
@endif
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
    </rules>
  </rewrite>
@endif
  <security>
    <accessControl>
      <allow>*</allow>
      <deny></deny>
    </accessControl>
  </security>
  <logging>
    <log>
      <useServer>0</useServer>
      <fileName>/opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/error.log</fileName>
      <logLevel>ERROR</logLevel>
      <rollingSize>100M</rollingSize>
      <keepDays>7</keepDays>
      <compressArchive>1</compressArchive>
    </log>
    <accessLog>
      <useServer>0</useServer>
      <fileName>/opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/access.log</fileName>
      <logHeaders>3</logHeaders>
      <rollingSize>100M</rollingSize>
      <keepDays>7</keepDays>
      <compressArchive>1</compressArchive>
    </accessLog>
  </logging>
@if (!empty($http_acme_challenges_enabled))
  <contextList>
    <context>
      <uri>/.well-known/acme-challenge/</uri>
      <type>static</type>
      <location>{{ $http_acme_challenges_dir }}/</location>
      <allowBrowse>1</allowBrowse>
    </context>
    <context>
      <uri>/</uri>
      <type>proxy</type>
      <handler>proxy-nginx-proxy</handler>
      <addDefaultCharset>0</addDefaultCharset>
      {{-- The visitor's address goes on in X-Forwarded-For and nothing a client sent does: with the client's copies --}}
      {{-- unset, LiteSpeed writes the header with the peer it accepted alone; the internal proxy sets X-Real-IP. --}}
      <extraHeaders>RequestHeader unset X-Forwarded-For
RequestHeader unset X-Real-IP</extraHeaders>
    </context>
  </contextList>
@else
  <contextList>
    <context>
      <uri>/</uri>
      <type>proxy</type>
      <handler>proxy-nginx-proxy</handler>
      <addDefaultCharset>0</addDefaultCharset>
      {{-- The visitor's address goes on in X-Forwarded-For and nothing a client sent does: with the client's copies --}}
      {{-- unset, LiteSpeed writes the header with the peer it accepted alone; the internal proxy sets X-Real-IP. --}}
      <extraHeaders>RequestHeader unset X-Forwarded-For
RequestHeader unset X-Real-IP</extraHeaders>
    </context>
  </contextList>
@endif
  <websocketList>
    <websocket>
      <uri>/</uri>
      <address>{{ $edge_proxy_host }}:{{ $edge_proxy_port }}</address>
    </websocket>
  </websocketList>
@if (!empty($ssl_enabled))
  <vhssl>
    <keyFile>{{ $ssl_cert_key_file }}</keyFile>
    <certFile>{{ $ssl_cert_pem_file }}</certFile>
  </vhssl>
@endif
</virtualHostConfig>
