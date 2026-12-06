{{-- The edge server's catch-all for the bare host IP, the panel and every name no site claims (OpenLiteSpeed): the --}}
{{-- listeners map `fallback *` here, and everything goes to the internal nginx-proxy, which routes the panel exactly --}}
{{-- as it did when nginx-proxy held 80/443 itself; a name no site claims any more gets nginx-proxy's 404. --}}
docRoot                   /opt/panelalpha/shared-hosting/webserver-config/document-root

errorlog /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/fallback/error.log {
  logLevel                WARNING
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

accesslog /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/fallback/access.log {
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}

accessControl  {
  allow                   *
}

# The engine's own certificate: the bare host IP and every name no site claims answer with it.
vhssl  {
  keyFile                 {{ $ssl_cert_key_file }}
  certFile                {{ $ssl_cert_file }}
}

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

websocket / {
  address                 {{ $edge_proxy_host }}:{{ $edge_proxy_port }}
}
