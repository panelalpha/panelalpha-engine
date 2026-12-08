{{-- The edge server's catch-all vhost: the bare host IP, the 2.x panel behind it, and every name no site claims. --}}
{{-- It terminates TLS with the engine's own certificate and forwards everything, WebSocket upgrades included, to the --}}
{{-- internal nginx-proxy, so the panel is routed exactly as it was when nginx-proxy held 80/443 itself: the host's --}}
{{-- addresses and own names reach the panel, and a name no site claims any more gets nginx-proxy's 404. --}}
{{-- Rendered into httpd.conf ahead of the vhosts directory: an unmatched name must not land on the first site's vhost. --}}
<VirtualHost @forelse ($ips_v4 as $ip) {{ $ip }}:80 @empty *:80 @endforelse @foreach ($ips_v6 as $ip) [{{ $ip }}]:80 @endforeach>
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
    ProxyRequests Off
    ProxyPreserveHost On
    ProxyPass        / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/ upgrade=websocket flushpackets=on connectiontimeout=30 timeout=3600 retry=0
    ProxyPassReverse / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/
    ProxyTimeout 3600
    RequestHeader set X-Forwarded-Proto "http"
    RequestHeader set X-Forwarded-Port  "80"
</VirtualHost>

<VirtualHost @forelse ($ips_v4 as $ip) {{ $ip }}:{{ $https_port ?? 443 }} @empty *:{{ $https_port ?? 443 }} @endforelse @foreach ($ips_v6 as $ip) [{{ $ip }}]:{{ $https_port ?? 443 }} @endforeach>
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
