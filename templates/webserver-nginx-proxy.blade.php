
user  nginx;
worker_processes  auto;

error_log  /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/error.log notice;
pid        /var/run/nginx.pid;

@if (!empty($modsecurity_enabled))
load_module modules/ngx_http_modsecurity_module.so;
@endif

# Modules the image ships with their own settings (Brotli). Globs, so an image
# without them matches nothing and this config still starts.
include /etc/nginx/modules-enabled/*.conf;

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

    # Failed site passwords, every site in one file for fail2ban's site-password
    # jail. The vhost logs a Basic attempt only where its auth check failed, and
    # none core marks as the project's own account's (its tunnel's cloudflared).
    log_format site_password '$remote_addr [$time_local] "$host" site-password $status "$request_method $uri"';
    map $http_authorization $pa_site_password_basic {
        "~*^basic\s" 1;
        default 0;
    }
    map "$request_method $status $uri $upstream_http_x_pa_site_own_account" $pa_site_password_form_failed {
        "POST 401 /_pa_site_password " 1;
        default 0;
    }

    access_log  /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/access.log  main;

    sendfile        on;
    #tcp_nopush     on;

    keepalive_timeout  65;

    # Compress text the app sent uncompressed. An answer that already carries
    # Content-Encoding passes through as it is. text/html is always included.
    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 5;
    gzip_min_length 1024;
    gzip_types text/plain text/css text/javascript text/xml application/javascript
               application/json application/ld+json application/manifest+json
               application/xml application/rss+xml application/atom+xml
               application/xhtml+xml image/svg+xml application/wasm
               font/ttf font/otf application/vnd.ms-fontobject;
    include /etc/nginx/modules-http/*.conf;

    server_names_hash_max_size 1024;
    server_names_hash_bucket_size 512;

    client_max_body_size 0;

    # The 4k page-size default turns an upstream's large headers (a Next.js or
    # SvelteKit Link: preload list, many cookies) into a 502. Bodies still stream.
    # The whole header block must fit, so 128k lets a 64 KB header through. A
    # request holds it until it ends, so an SSE stream keeps one while it runs
    # and a WebSocket keeps two (one per direction) while it is open.
    proxy_buffer_size 128k;
    proxy_buffers 8 32k;
    proxy_busy_buffers_size 128k;
    # gRPC response metadata has its own buffer, page-sized by default, held per call.
    grpc_buffer_size 128k;

@if (empty($edge_internal))
    include /opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/cloudflare-realip[.]conf;
@else
{{-- Behind an edge server the visitor's address and scheme come from its forwarded headers, trusted on loopback. The
     Cloudflare snippet sets real_ip_header itself, and nginx refuses two: the edge resolved the visitor already. --}}
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Forwarded-For;
    real_ip_recursive on;
    # What the panel and the proxy rules see as the visitor's scheme: TLS ends at the edge.
    map $http_x_forwarded_proto $pa_visitor_scheme {
        default $http_x_forwarded_proto;
        ""      http;
    }
    # And the port the visitor used: this server's own is the loopback hop's 8099, which an app would put in its URLs.
    # Apache and nginx at the edge send it; (Open)LiteSpeed sends only the scheme, whose default port it then is.
    map "$http_x_forwarded_port|$pa_visitor_scheme" $pa_visitor_port {
        "~^(?<pa_forwarded_port>[0-9]+)\|" $pa_forwarded_port;
        "|https" 443;
        default  80;
    }
    # A redirect stays relative, as the app or proxy_redirect wrote it: made absolute here it would name this hop's
    # http and 8099 (http://<domain>:8099/...), and the browser resolves a relative one against what the visitor used.
    absolute_redirect off;
@endif
    include /etc/nginx/conf.d/*.conf;
@if ($fallback_proxy)
    # The catch-all below hands the panel only this host's addresses and own names. Any other name reaching it has no
    # site here (a domain that was removed, or renamed by Change Domain), and gets a 404 rather than the panel.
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
@if (!empty($edge_internal))
{{-- Behind an edge server: one plain listener on loopback, where the edge forwards the panel and unknown hosts. --}}
        listen {{ $internal_http_listen }} default_server;
@else
@forelse ($ips_v4 as $ip)
        listen {{ $ip }}:80 default_server;
@empty
        listen 80 default_server;
@endforelse
@foreach ($ips_v6 as $ip)
        listen [{{ $ip }}]:80 default_server;
@endforeach
@endif
        server_name _;
@if ($fallback_proxy)
        set $pa_connection_upgrade "";
        if ($http_upgrade) {
            set $pa_connection_upgrade upgrade;
        }
@endif
        error_page 404 /404.html;
        location / {
@if ($fallback_proxy)
            if ($pa_panel_host = 0) {
                return 404;
            }
@if (!empty($fallback_redirect_url))
            # The engine's own name, which the panel moved off: the panel is at its own URL now.
            if ($pa_panel_host = 2) {
                return 302 {{ $fallback_redirect_url }}$request_uri;
            }
@endif
            resolver 127.0.0.54 valid=30s;
            # The panel behind this catch-all builds its links, picks the SPA
            # (the Admin Area on its port) and upgrades /ws from these.
            proxy_http_version 1.1;
            # With its port (:8443): the panel refuses a write whose Origin is not its own host[:port].
            proxy_set_header Host $http_host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port {{ !empty($edge_internal) ? '$pa_visitor_port' : '$server_port' }};
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection $pa_connection_upgrade;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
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
@if (empty($edge_internal))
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
@if ($fallback_proxy)
        set $pa_connection_upgrade "";
        if ($http_upgrade) {
            set $pa_connection_upgrade upgrade;
        }
@endif
        error_page 404 /404.html;
        location / {
@if ($fallback_proxy)
            if ($pa_panel_host = 0) {
                return 404;
            }
@if (!empty($fallback_redirect_url))
            # The engine's own name, which the panel moved off: the panel is at its own URL now.
            if ($pa_panel_host = 2) {
                return 302 {{ $fallback_redirect_url }}$request_uri;
            }
@endif
            resolver 127.0.0.54 valid=30s;
            # The panel behind this catch-all builds its links, picks the SPA
            # (the Admin Area on its port) and upgrades /ws from these.
            proxy_http_version 1.1;
            # With its port (:8443): the panel refuses a write whose Origin is not its own host[:port].
            proxy_set_header Host $http_host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port {{ !empty($edge_internal) ? '$pa_visitor_port' : '$server_port' }};
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection $pa_connection_upgrade;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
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
{{-- A port a domain answers HTTPS on besides 443: a name nobody holds there gets a 404, not the first vhost on it.
     Every one of them stays bound here while an edge server holds 80/443: the panel's Admin Area included. --}}
@foreach ($extra_https_ports ?? [] as $port)
    server {
@forelse ($ips_v4 as $ip)
        listen {{ $ip }}:{{ $port }} ssl default_server;
@empty
        listen {{ $port }} ssl default_server;
@endforelse
@foreach ($ips_v6 as $ip)
        listen [{{ $ip }}]:{{ $port }} ssl default_server;
@endforeach
        http2 on;
        server_name _;
        ssl_certificate {{ $ssl_cert_file }};
        ssl_certificate_key {{ $ssl_cert_key_file }};
        location / {
          return 404;
        }
    }
@endforeach
}

# The tcp and udp proxy rules (NginxProxy::streamConfig). A glob, so a host
# that has not written the file yet still starts.
stream {
    include /opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/stream[.]conf;
}
