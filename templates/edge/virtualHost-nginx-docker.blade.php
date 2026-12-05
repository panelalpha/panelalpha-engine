{{-- An edge server's vhost for a Docker project: nginx terminates TLS with the project's own certificate and forwards --}}
{{-- everything, WebSocket upgrades included, to the internal nginx-proxy on loopback. Nothing here is per path: one --}}
{{-- generic location covers `/`, `/ws`, `/socket.io/` and any other path exactly as before Docker projects existed. --}}
server {
@forelse ($ips_v4 as $ip)
    listen {{ $ip }}:80;
@empty
    listen 80;
@endforelse
@foreach ($ips_v6 as $ip)
    listen [{{ $ip }}]:80;
@endforeach
    server_name  {{ $domain }}@if (!empty($aliases)) {{ implode(' ', $aliases) }}@endif;
    access_log /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/access.log;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/error.log error;
@if (!empty($http_acme_challenges_enabled))
    # The certificate this vhost needs is issued before it can exist: the challenge is answered here, from the same
    # directory the engine's ACME flow writes it to.
    location ^~ /.well-known/acme-challenge/ {
        alias {{ $http_acme_challenges_dir }}/;
        default_type text/plain;
    }
@endif
@if (!empty($force_https_redirect))
    location / {
        return 301 https://$host$request_uri;
    }
@else
    {{-- As nginx-proxy's own :80: plain HTTP unless the domain forces HTTPS, so a domain without a certificate yet --}}
    {{-- (or with the redirect off) still answers instead of being sent to a :443 that has no vhost for it. --}}
    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }
    location / {
        proxy_pass http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }};
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $pa_connection_upgrade;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
@endif
}

@if (!empty($ssl_enabled))
server {
@foreach ($https_ports ?? [443] as $https_port)
@forelse ($ips_v4 as $ip)
    listen {{ $ip }}:{{ $https_port }} ssl;
@empty
    listen {{ $https_port }} ssl;
@endforelse
@foreach ($ips_v6 as $ip)
    listen [{{ $ip }}]:{{ $https_port }} ssl;
@endforeach
@endforeach
    http2 on;
    server_name  {{ $domain }}@if (!empty($aliases)) {{ implode(' ', $aliases) }}@endif;
@foreach ($trusted_fronts ?? [] as $front)
    set_real_ip_from {{ $front }};
@endforeach
@if (!empty($trusted_fronts))
    real_ip_header X-Forwarded-For;
@endif
    ssl_certificate {{ $ssl_cert_pem_file }};
    ssl_certificate_key {{ $ssl_cert_key_file }};
    access_log /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/access.log;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/{{ $slug }}/{{ $domain }}/error.log error;

    # Connection: upgrade only when the client asked to upgrade. Set per server, not in a main-config map, so a vhost
    # never needs a newer nginx.conf.
    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }

    location / {
        proxy_pass http://{{ $edge_proxy_host }}:{{ $edge_proxy_port }};
        proxy_http_version 1.1;
        # What makes the upgrade generic: without these two the app receives a plain GET and answers 404, silently.
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $pa_connection_upgrade;
        # Host is what the internal nginx-proxy routes on; the rest is the visitor, for the app and its logs.
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port $server_port;
        # Server-sent events and chunked answers must leave as they arrive; nginx buffers them by default.
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
}
@endif
