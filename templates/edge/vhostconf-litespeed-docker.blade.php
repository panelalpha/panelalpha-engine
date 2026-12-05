<?php echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"; ?>
{{-- An edge server's vhost for a Docker project (LiteSpeed Enterprise): TLS ends at the listener, and everything goes --}}
{{-- to the internal nginx-proxy on loopback. Same two generic entries as OpenLiteSpeed, in XML: `context /` proxies --}}
{{-- plain HTTP, `websocketList/websocket` with uri `/` carries the upgrades on any path. --}}
<virtualHostConfig>
  <docRoot>/opt/panelalpha/shared-hosting/webserver-config/document-root</docRoot>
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
    </context>
  </contextList>
@else
  <contextList>
    <context>
      <uri>/</uri>
      <type>proxy</type>
      <handler>proxy-nginx-proxy</handler>
      <addDefaultCharset>0</addDefaultCharset>
    </context>
  </contextList>
@endif
  <websocketList>
    <websocket>
      <uri>/</uri>
      <address>{{ $edge_proxy_host }}:{{ $edge_proxy_port }}</address>
    </websocket>
  </websocketList>
  <security>
    <accessControl>
      <allow>*</allow>
      <deny></deny>
    </accessControl>
  </security>
@if (!empty($ssl_enabled))
  <vhssl>
    <keyFile>{{ $ssl_cert_key_file }}</keyFile>
    <certFile>{{ $ssl_cert_pem_file }}</certFile>
  </vhssl>
@endif
</virtualHostConfig>
