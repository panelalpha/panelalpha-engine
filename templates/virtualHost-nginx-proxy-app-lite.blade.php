@if ($client_area)
upstream upstream-{{ $ca_proxy_host }}-{{ $ca_proxy_port }} {
  resolver 127.0.0.54 valid=30s;
  zone upstreams 64k;
  server {{ $ca_proxy_host }}:{{ $ca_proxy_port }} resolve;
}

server {
@forelse ($ips_v4 as $ip)
@if ($ca_port)
    listen {{ $ip }}:{{ $ca_port }} ssl;
@else
    listen {{ $ip }}:80;
    listen {{ $ip }}:443 ssl;
@endif
@empty
@if ($ca_port)
    listen {{ $ca_port }} ssl;
@else
    listen 80;
    listen 443 ssl;
@endif
@endforelse
@foreach ($ips_v6 as $ip)
@if ($ca_port)
    listen [{{ $ip }}]:{{ $ca_port }} ssl;
@else
    listen [{{ $ip }}]:80;
    listen [{{ $ip }}]:443 ssl;
@endif
@endforeach
    http2 on;
    server_name {{ $ca_server_name }};
    ssl_certificate {{ $ssl_cert_file }};
    ssl_certificate_key {{ $ssl_cert_key_file }};
    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/app-lite/access.log combined;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/app-lite/error.log error;
@if ($ca_port)
    error_page 497 https://$host:{{ $ca_port }}$request_uri;
@endif

    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }

    location / {
        resolver 127.0.0.54 valid=30s;
        proxy_http_version 1.1;
        # With its port (:8443): the panel refuses a write whose Origin is not its own host[:port].
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $pa_connection_upgrade;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_ssl_server_name on;
        proxy_ssl_name $host;
        proxy_pass http://upstream-{{ $ca_proxy_host }}-{{ $ca_proxy_port }};
    }
}
@endif

@if ($admin_area)
{{-- The Admin Area answers every name on its port: the default server there (the main config leaves that port's 404 default out). --}}
{{-- The panel's own names come after it, each with its domain's certificate, so a browser on https://<name>:8443 gets that name's. --}}
upstream upstream-{{ $aa_proxy_host }}-{{ $aa_proxy_port }} {
  resolver 127.0.0.54 valid=30s;
  zone upstreams 64k;
  server {{ $aa_proxy_host }}:{{ $aa_proxy_port }} resolve;
}
@php($aa_servers ??= [['server_name' => $aa_server_name, 'cert' => $ssl_cert_file, 'key' => $ssl_cert_key_file, 'default' => true]])
@foreach ($aa_servers as $aa_server)

server {
@forelse ($ips_v4 as $ip)
@if ($aa_port)
    listen {{ $ip }}:{{ $aa_port }} ssl{{ $aa_server['default'] ? ' default_server' : '' }};
@else
    listen {{ $ip }}:80;
    listen {{ $ip }}:443 ssl;
@endif
@empty
@if ($aa_port)
    listen {{ $aa_port }} ssl{{ $aa_server['default'] ? ' default_server' : '' }};
@else
    listen 80;
    listen 443 ssl;
@endif
@endforelse
@foreach ($ips_v6 as $ip)
@if ($aa_port)
    listen [{{ $ip }}]:{{ $aa_port }} ssl{{ $aa_server['default'] ? ' default_server' : '' }};
@else
    listen [{{ $ip }}]:80;
    listen [{{ $ip }}]:443 ssl;
@endif
@endforeach
    http2 on;
    server_name {{ $aa_server['server_name'] }};
    ssl_certificate {{ $aa_server['cert'] }};
    ssl_certificate_key {{ $aa_server['key'] }};
    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/app-lite/access.log combined;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/app-lite/error.log error;
@if ($aa_port)
    error_page 497 https://$host:{{ $aa_port }}$request_uri;
@endif

    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }

    location / {
        resolver 127.0.0.54 valid=30s;
        proxy_http_version 1.1;
        # With its port (:8443): the panel refuses a write whose Origin is not its own host[:port].
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $pa_connection_upgrade;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_ssl_server_name on;
        proxy_ssl_name $host;
        proxy_pass http://upstream-{{ $aa_proxy_host }}-{{ $aa_proxy_port }};
    }
}
@endforeach
@endif
