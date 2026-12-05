{{-- The edge server's catch-all vhost: the bare host IP, the 2.x panel behind it, and every name no site claims. --}}
{{-- It terminates TLS with the engine's own certificate and forwards everything, WebSocket upgrades included, to the --}}
{{-- internal nginx-proxy, so the panel is routed exactly as it was when nginx-proxy held 80/443 itself. --}}
{{-- Written to app-lite.conf, which Apache reads first: an unmatched name must not land on the first site's vhost. --}}
<VirtualHost *:80>
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
    ProxyRequests Off
    ProxyPreserveHost On
    ProxyPass        / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/ upgrade=websocket flushpackets=on connectiontimeout=30 timeout=3600 retry=0
    ProxyPassReverse / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/
    ProxyTimeout 3600
    RequestHeader set X-Forwarded-Proto "http"
    RequestHeader set X-Forwarded-Port  "80"
</VirtualHost>

<VirtualHost *:{{ $https_port ?? 443 }}>
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
    SSLEngine on
    SSLCertificateFile {{ $ssl_cert_file }}
    SSLCertificateKeyFile {{ $ssl_cert_key_file }}
    ProxyRequests Off
    ProxyPreserveHost On
    ProxyPass        / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/ upgrade=websocket flushpackets=on connectiontimeout=30 timeout=3600 retry=0
    ProxyPassReverse / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/
    ProxyTimeout 3600
    RequestHeader set X-Forwarded-Proto "https"
    RequestHeader set X-Forwarded-Port  "{{ $https_port ?? 443 }}"
</VirtualHost>
