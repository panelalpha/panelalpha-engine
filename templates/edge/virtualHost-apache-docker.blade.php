{{-- An edge server's vhost for a Docker project: Apache terminates TLS with the project's own certificate and --}}
{{-- forwards everything, WebSocket upgrades included, to the internal nginx-proxy on loopback. --}}
{{-- `upgrade=websocket` relayed Connection/Upgrade on any path; it needs Apache 2.4.47+. --}}
{{-- Without it the upgrade is dropped silently and the app answers 404 to a plain GET. --}}
<VirtualHost @forelse ($ips_v4 as $ip) {{ $ip }}:80 @empty *:80 @endforelse @foreach ($ips_v6 as $ip) [{{ $ip }}]:80 @endforeach>
    ServerName {{ $domain }}
@if (!empty($aliases))
    ServerAlias {{ implode(' ', $aliases) }}
@endif
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
@if (!empty($http_acme_challenges_enabled))
    # The certificate this vhost needs is issued before it can exist: the challenge is answered here, from the same
    # directory the engine's ACME flow writes it to.
    Alias /.well-known/acme-challenge/ {{ $http_acme_challenges_dir }}/
    <Directory {{ $http_acme_challenges_dir }}>
        Require all granted
        Options -Indexes
    </Directory>
@endif
@if (!empty($force_https_redirect))
    RewriteEngine On
@if (!empty($http_acme_challenges_enabled))
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
@endif
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
@else
    {{-- As nginx-proxy's own :80: plain HTTP unless the domain forces HTTPS, so a domain without a certificate yet --}}
    {{-- (or with the redirect off) still answers instead of being sent to a :443 that has no vhost for it. --}}
    ProxyRequests Off
    ProxyPreserveHost On
@if (!empty($http_acme_challenges_enabled))
    ProxyPass        /.well-known/acme-challenge/ !
@endif
    ProxyPass        / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/ upgrade=websocket flushpackets=on connectiontimeout=30 timeout=3600 retry=0
    ProxyPassReverse / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/
    ProxyTimeout 3600
    RequestHeader set X-Forwarded-Proto "http"
    RequestHeader set X-Forwarded-Host  "{{ $domain }}"
    RequestHeader set X-Forwarded-Port  "80"
@endif
</VirtualHost>

@if (!empty($ssl_enabled))
<VirtualHost @forelse ($ips_v4 as $ip) {{ $ip }}:{{ $https_port ?? 443 }} @empty *:{{ $https_port ?? 443 }} @endforelse @foreach ($ips_v6 as $ip) [{{ $ip }}]:{{ $https_port ?? 443 }} @endforeach>
    ServerName {{ $domain }}
@if (!empty($aliases))
    ServerAlias {{ implode(' ', $aliases) }}
@endif
    SSLEngine on
    SSLCertificateFile {{ $ssl_cert_file }}
    SSLCertificateKeyFile {{ $ssl_cert_key_file }}
@if (!empty($ssl_cert_ca_file))
    SSLCertificateChainFile {{ $ssl_cert_ca_file }}
@endif

    # Keep `Host: <domain>` upstream: the internal nginx-proxy routes on it, not on 127.0.0.1:8099.
    ProxyRequests Off
    ProxyPreserveHost On
    # upgrade=websocket tunnels any path after a 101; flushpackets=on stops mod_proxy buffering SSE and chunked bodies.
    ProxyPass        / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/ upgrade=websocket flushpackets=on connectiontimeout=30 timeout=3600 retry=0
    ProxyPassReverse / http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }}/
    ProxyTimeout 3600

    # The headers the internal nginx-proxy is allowed to trust from this hop. mod_proxy appends the peer to
    # X-Forwarded-For itself.
    RequestHeader set X-Forwarded-Proto "https"
    RequestHeader set X-Forwarded-Host  "{{ $domain }}"
    RequestHeader set X-Forwarded-Port  "{{ $https_port ?? 443 }}"
</VirtualHost>
@endif
