
user  nginx;
worker_processes  auto;

error_log  /opt/panelalpha/shared-hosting/webserver-logs/nginx/error.log notice;
pid        /var/run/nginx.pid;

load_module modules/ngx_http_js_module.so;

@if (!empty($modsecurity_enabled))
load_module modules/ngx_http_modsecurity_module.so;
@endif

events {
    worker_connections  1024;
}

http {
@if (!empty($modsecurity_enabled))
    modsecurity on;
    modsecurity_rules_file /opt/modsecurity/main.conf;
@endif

    include       /etc/nginx/mime.types;
    default_type  application/octet-stream;
    # Every response names nginx, but not its version.
    server_tokens off;

    log_format  main  '$remote_addr - $remote_user [$time_local] "$request" '
                      '$status $body_bytes_sent "$http_referer" '
                      '"$http_user_agent" "$http_x_forwarded_for"';

    # `combined` is predefined by nginx. Defining it again makes nginx refuse to start.
    log_format bytes '[$time_local] $body_bytes_sent';

    access_log  /opt/panelalpha/shared-hosting/webserver-logs/nginx/access.log  main;

    sendfile        on;
    #tcp_nopush     on;

    keepalive_timeout  65;

    #gzip  on;

    server_names_hash_max_size 1024;
    server_names_hash_bucket_size 512;

    client_max_body_size 0;

    # Header room as in nginx-proxy, for proxied and FastCGI answers alike: the
    # page-size default answers 502 to an app whose response headers are larger.
    proxy_buffer_size 128k;
    proxy_buffers 8 32k;
    proxy_busy_buffers_size 128k;
    fastcgi_buffer_size 128k;
    fastcgi_buffers 8 32k;
    fastcgi_busy_buffers_size 128k;

    # Narrows a Set-Cookie's Domain to the host on the vhosts that ask for it.
    js_import pa_cookie_isolation from /opt/panelalpha/shared-hosting/webserver-config/nginx/njs/cookie-isolation.js;

@if (!empty($behind_front))
    # The shared PHP server behind nginx-proxy: the visitor's address and scheme come from the front, its only client.
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Forwarded-For;
    map $http_x_forwarded_proto $pa_forwarded_https {
        default "";
        https on;
    }
    # PHP sees the port the visitor used (the front's X-Forwarded-Port), not this server's own 8098.
    map $http_x_forwarded_port $pa_forwarded_port {
        "~^[0-9]+$" $http_x_forwarded_port;
        default $server_port;
    }
@else
    include /opt/panelalpha/shared-hosting/webserver-config/nginx/cloudflare-realip[.]conf;
@endif
    include /etc/nginx/conf.d/*.conf;
@if ($fallback_proxy && empty($edge_upstream))
    # The catch-all below hands the panel only this host's addresses and own names. Any other name reaching it has no
    # site here (a domain that was removed, or renamed by Change Domain), and gets a 404 rather than the panel. As the
    # edge server it forwards every name to the internal nginx-proxy instead, whose own catch-all decides the same way.
    map $host $pa_panel_host {
        default 0;
        "~^[0-9]{1,3}(\.[0-9]{1,3}){3}$" 1;
        "~^\[[0-9a-f:.]+\]$" 1;
@foreach ($fallback_proxy_names ?? [] as $name)
        "{{ $name }}" {{ in_array($name, $fallback_redirect_names ?? [], true) ? 2 : 1 }};
@endforeach
    }
@endif

    server {
@forelse ($ips_v4 as $ip)
        listen {{ $ip }}:{{ $http_port ?? 80 }} default_server;
@empty
        listen {{ $http_port ?? 80 }} default_server;
@endforelse
@foreach ($ips_v6 as $ip)
        listen [{{ $ip }}]:{{ $http_port ?? 80 }} default_server;
@endforeach
        server_name _;
        error_page 404 /404.html;
        location / {
@if ($fallback_proxy)
@if (empty($edge_upstream))
            if ($pa_panel_host = 0) {
                return 404;
            }
@if (!empty($fallback_redirect_url))
            # The engine's own name, which the panel moved off: the panel is at its own URL now.
            if ($pa_panel_host = 2) {
                return 302 {{ $fallback_redirect_url }}$request_uri;
            }
@endif
@endif
            resolver 127.0.0.54 valid=30s;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header Upgrade $http_upgrade;
@if (!empty($edge_upstream))
{{-- As the edge server, this catch-all is the internal nginx-proxy's only client: it names the visitor and the scheme,
     which the proxy routes the panel and unknown names with. --}}
            proxy_http_version 1.1;
            proxy_set_header Host $http_host;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto $scheme;
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port $server_port;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
@endif
            proxy_ssl_server_name on;
            proxy_ssl_name $host;
            set $fallbackproxyhost {{ $fallback_proxy_host }};
            proxy_pass http://$fallbackproxyhost:{{ $fallback_proxy_port }};
@else
            return 404;
@endif
        }
        location = /404.html {
            root  /opt/panelalpha/shared-hosting/webserver-config/document-root;
        }
    }
@if (empty($behind_front))
    server {
@forelse ($ips_v4 as $ip)
        listen {{ $ip }}:443 ssl default_server;
@empty
        listen 443 ssl default_server;
@endforelse
@foreach ($ips_v6 as $ip)
        listen [{{ $ip }}]:443 ssl default_server;
@endforeach
        http2 on;
        server_name _;
        ssl_certificate {{ $ssl_cert_file }};
        ssl_certificate_key {{ $ssl_cert_key_file }};
        error_page 404 /404.html;
        location / {
@if ($fallback_proxy)
@if (empty($edge_upstream))
            if ($pa_panel_host = 0) {
                return 404;
            }
@if (!empty($fallback_redirect_url))
            # The engine's own name, which the panel moved off: the panel is at its own URL now.
            if ($pa_panel_host = 2) {
                return 302 {{ $fallback_redirect_url }}$request_uri;
            }
@endif
@endif
            resolver 127.0.0.54 valid=30s;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header Upgrade $http_upgrade;
@if (!empty($edge_upstream))
{{-- As the edge server, this catch-all is the internal nginx-proxy's only client: it names the visitor and the scheme,
     which the proxy routes the panel and unknown names with. --}}
            proxy_http_version 1.1;
            proxy_set_header Host $http_host;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto $scheme;
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port $server_port;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
@endif
            proxy_ssl_server_name on;
            proxy_ssl_name $host;
            set $fallbackproxyhost {{ $fallback_proxy_host }};
            proxy_pass http://$fallbackproxyhost:{{ $fallback_proxy_port }};
@else
            return 404;
@endif
        }
        location = /404.html {
          root /opt/panelalpha/shared-hosting/webserver-config/document-root;
        }
    }
@endif
}
