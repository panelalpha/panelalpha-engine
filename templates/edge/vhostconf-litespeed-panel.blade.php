<?php echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"; ?>
{{-- The edge server's catch-all for the bare host IP, the panel and every name no site claims (LiteSpeed): the --}}
{{-- listeners map `fallback *` here, and everything goes to the internal nginx-proxy, which answers a name no site --}}
{{-- claims any more with a 404. --}}
<virtualHostConfig>
  <docRoot>/opt/panelalpha/shared-hosting/webserver-config/document-root</docRoot>
  <security>
    <accessControl>
      <allow>*</allow>
      <deny></deny>
    </accessControl>
  </security>
  <logging>
    <log>
      <useServer>0</useServer>
      <fileName>/opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/fallback/error.log</fileName>
      <logLevel>ERROR</logLevel>
      <rollingSize>100M</rollingSize>
      <keepDays>7</keepDays>
      <compressArchive>1</compressArchive>
    </log>
    <accessLog>
      <useServer>0</useServer>
      <fileName>/opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/fallback/access.log</fileName>
      <logHeaders>3</logHeaders>
      <rollingSize>100M</rollingSize>
      <keepDays>7</keepDays>
      <compressArchive>1</compressArchive>
    </accessLog>
  </logging>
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
  <websocketList>
    <websocket>
      <uri>/</uri>
      <address>{{ $edge_proxy_host }}:{{ $edge_proxy_port }}</address>
    </websocket>
  </websocketList>
  <vhssl>
    <keyFile>{{ $ssl_cert_key_file }}</keyFile>
    <certFile>{{ $ssl_cert_file }}</certFile>
  </vhssl>
</virtualHostConfig>
