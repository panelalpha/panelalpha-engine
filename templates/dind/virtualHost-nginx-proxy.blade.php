{{-- DinD / container-app vhost: routing driven by ProxyRule rows for this domain. --}}
{{-- Legacy WordPress/PHP-FPM keeps templates/virtualHost-nginx-proxy.blade.php. --}}
{{-- Behind an edge server ($edge_internal) this is the internal nginx-proxy: one plain listener on loopback, the edge --}}
{{-- terminated TLS and forwards everything here with Host, X-Forwarded-For, -Proto, -Host and -Port. --}}
@if (!empty($overlay_http))
{!! $overlay_http !!}
@endif
@if (!empty($maintenance) && !empty($maintenance['bypass_ips']))
geo ${{ $maintenance['geo_var'] }} {
    default 0;
@foreach ($maintenance['bypass_ips'] as $ip)
    {{ $ip }} 1;
@endforeach
}
@endif
{{-- The edge server owns :80 for a Docker domain: it answers ACME, redirects when HTTPS is forced, and forwards the rest here. --}}
@if (empty($edge_internal))
server {
@forelse (($proxy_http['ips_v4'] ?? $ips_v4) as $ip)
    listen {{ $ip }}:80;
@empty
    listen 80;
@endforelse
@foreach (($proxy_http['ips_v6'] ?? $ips_v6) as $ip)
    listen [{{ $ip }}]:80;
@endforeach
    server_name  {{ $domain }}@if (!empty($aliases)) {{ implode(' ', $aliases) }}@endif;
{{-- The *.panelalpha.online front: the visitor is the last X-Forwarded-For entry it sent. --}}
@foreach ($trusted_fronts ?? [] as $front)
    set_real_ip_from {{ $front }};
@endforeach
@if (!empty($trusted_fronts))
    real_ip_header X-Forwarded-For;
@endif
    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/access.log combined;
    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/bytes.log bytes;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/error.log error;
@if (!empty($ip_access_enabled))
    # The project's IP rules; the ACME challenge and the error pages stay open (allow all there).
@foreach ($ip_access_directives as $directive)
    {!! $directive !!}
@endforeach
@endif
@if (!empty($http_acme_challenges_enabled))
    location ^~ /.well-known/acme-challenge/ {
@if (!empty($ip_access_enabled))
        allow all;
@endif
        alias {{ $http_acme_challenges_dir }}/;
        default_type text/plain;
    }
@endif
    # Connection: upgrade only when the client asked to upgrade. Set per server,
    # not in a main-config map, so a vhost never needs a newer nginx.conf.
    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }
@if (!empty($cookie_isolation_server))
    {!! $cookie_isolation_server !!}
@endif
    location / {
@if (!empty($maintenance) && empty($suspended))
        error_page 503 {{ $maintenance['page'] }};
        location = {{ $maintenance['page'] }} {
            root /opt/panelalpha/shared-hosting/webserver-config;
            add_header Retry-After {{ $maintenance['retry_after_seconds'] }} always;
{{-- The page is the answer to a visitor the window keeps out, so the site password does not gate it. --}}
@if (!empty($site_password_enabled))
            auth_request off;
@endif
        }
        set $pa_maintenance_block 1;
@if (!empty($maintenance['geo_var']))
        if (${{ $maintenance['geo_var'] }}) {
            set $pa_maintenance_block 0;
        }
@endif
@if (!empty($maintenance['cookie']))
        if ($cookie_pa_maintenance_bypass = "{{ $maintenance['cookie'] }}") {
            set $pa_maintenance_block 0;
        }
        if ($arg_pa_bypass = "{{ $maintenance['cookie'] }}") {
            add_header Set-Cookie "pa_maintenance_bypass={{ $maintenance['cookie'] }}; Path=/; HttpOnly; SameSite=Lax";
            set $pa_maintenance_block 0;
        }
@endif
        if ($pa_maintenance_block) {
            return 503;
        }
@endif
        @if(!empty($suspended))
            error_page 503 /account-suspended.html;
            location = /account-suspended.html {
                root  /opt/panelalpha/shared-hosting/webserver-config/document-root;
            }
            return 503;
        @elseif (!empty($redirect_url))
            return 301 "{!! $redirect_url !!}";
        @elseif (!empty($force_https_redirect) || (!empty($ssl_enabled) && !in_array(443, $https_ports ?? [443], true)))
            {{-- 308, not 301: a client follows it with the same method and body, so a POST to http:// is not turned into a GET. --}}
            return 308 https://$host{{ ($https_redirect_port ?? 443) !== 443 ? ':'.$https_redirect_port : '' }}$request_uri;
        @elseif (!empty($proxy_http))
@if (!empty($site_password_enabled))
            {!! $site_password_auth_request !!}
@endif
@if (!empty($overlay_enabled))
            {!! $overlay_location !!}
@endif
@if (!empty($cookie_isolation_location))
            {!! $cookie_isolation_location !!}
@endif
            resolver 127.0.0.54 valid=30s;
            proxy_http_version 1.1;
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto $scheme;
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port $server_port;
{{-- A client's own Forwarded (RFC 7239) is dropped: unlike X-Forwarded-*, nothing here overwrites it, so it could name any address. --}}
            proxy_set_header Forwarded "";
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection $pa_connection_upgrade;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
            # nginx still honours it for its own buffering; passing it on lets a
            # front such as the panelalpha.online tunnel stream the answer too.
            proxy_pass_header X-Accel-Buffering;
            set $proxyupstream {{ $proxy_http['host'] }};
            proxy_pass {{ $proxy_http['protocol'] ?? 'http' }}://$proxyupstream:{{ $proxy_http['port'] }};
            # An absolute redirect built upstream (Apache's DirectorySlash, a
            # .htaccess Redirect) carries the container's port. Make it relative.
            proxy_redirect {{ $proxy_http['protocol'] ?? 'http' }}://$host:{{ $proxy_http['port'] }}/ /;
            {{-- An app that builds it from its own listening address names localhost or its container instead. --}}
@foreach (['localhost', '127.0.0.1', '[::1]', $proxy_http['host']] as $internal)
            proxy_redirect {{ $proxy_http['protocol'] ?? 'http' }}://{{ $internal }}:{{ $proxy_http['port'] }}/ /;
@endforeach
        @else
@if (!empty($site_password_enabled))
            {!! $site_password_auth_request !!}
@endif
@if (!empty($overlay_enabled))
            {!! $overlay_location !!}
@endif
            root /home/{{ $user }}{{ $relative_document_root }};
            disable_symlinks if_not_owner from=/home/{{ $user }};
            index index.html index.htm;
            try_files $uri $uri/ =404;
        @endif
    }
@if (!empty($site_password_enabled))
{!! $site_password_locations !!}
@endif
    location /{{ $user }}-error-pages/ {
@if (!empty($ip_access_enabled))
        allow all;
@endif
        alias /opt/panelalpha/shared-hosting/webserver-config/error-pages/;
        internal;
    }
    error_page 403 /{{ $user }}-error-pages/403.html;
    error_page 404 /{{ $user }}-error-pages/404.html;
    error_page 500 /{{ $user }}-error-pages/500.html;
    error_page 502 /{{ $user }}-error-pages/502.html;
    error_page 503 /{{ $user }}-error-pages/503.html;
    location /phpmyadmin {
@if(!empty($suspended))
        # A suspended project returns 503 for its site, but phpMyAdmin sits
        # outside `location /` and kept working for anyone with a token or an
        # open session, so suspension did not cut database access.
        return 503;
@else
        # resolved per request: phpMyAdmin may not run yet, and a name nginx cannot resolve stops it loading
        resolver 127.0.0.54 valid=30s;
        set $pmahost phpmyadmin-users.shared-hosting.palocal;
        proxy_set_header X-Real-IP $remote_addr;
@if (!empty($cookie_isolation_phpmyadmin))
        {!! $cookie_isolation_phpmyadmin !!}
@endif
        set $pmapass 0;
        if ($arg_pmassotoken) {
            set $pmapass 1;
        }
        if ($cookie_PMASignonSession) {
            set $pmapass 1;
        }
        if ($pmapass) {
            rewrite ^([^.]*[^/])$ $1/ permanent;
            rewrite ^/phpmyadmin(.*) /$1 break;
            proxy_pass http://$pmahost;
        }
@endif
    }
    location = /panelalpha-sso/hub {
        resolver 127.0.0.54 valid=30s;
        set $enginehost core.shared-hosting.palocal;
        limit_except POST { deny all; }
        proxy_set_header   Host              $host;
        proxy_set_header   X-Real-IP         $remote_addr;
        proxy_set_header   X-Forwarded-For   $remote_addr;
        proxy_set_header   X-Forwarded-Proto $scheme;
        proxy_pass http://$enginehost/api/internal/hub-sso/{{ $user }};
    }
    location /panelalpha-sso {
        resolver 127.0.0.54 valid=30s;
        set $enginehost core.shared-hosting.palocal;
        proxy_set_header   Host              $host;
        proxy_set_header   X-Real-IP         $remote_addr;
        proxy_set_header   X-Forwarded-For   $remote_addr;
        proxy_set_header   X-Forwarded-Proto $scheme;
        set $ssopass 0;
        if ($arg_token) {
            set $ssopass 1;
        }
        if ($ssopass) {
            proxy_pass http://$enginehost/api/users/{{ $user }}/app/sso-token$is_args$args;
        }
    }
}
@endif
{{-- The second server exists only behind an edge or with a certificate to serve: without either, its body alone
     would sit at http level, and one such vhost fails `nginx -t` for every site on the host. --}}
@if (!empty($edge_internal) || !empty($ssl_enabled))
@if (!empty($edge_internal))
    server {
        listen {{ $internal_http_listen }};
        server_name  {{ $domain }}@if (!empty($aliases)) {{ implode(' ', $aliases) }}@endif;
{{-- The edge is the only client: it is on loopback, and it names the visitor in X-Forwarded-For. --}}
        set_real_ip_from 127.0.0.1;
        real_ip_header X-Forwarded-For;
        real_ip_recursive on;
@foreach ($trusted_fronts ?? [] as $front)
        set_real_ip_from {{ $front }};
@endforeach
@else
    server {
@foreach ($https_ports ?? [443] as $https_port)
@forelse (($proxy_https['ips_v4'] ?? $ips_v4) as $ip)
        listen {{ $ip }}:{{ $https_port }} ssl;
@empty
        listen {{ $https_port }} ssl;
@endforelse
@foreach (($proxy_https['ips_v6'] ?? $ips_v6) as $ip)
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
        proxy_hide_header Strict-Transport-Security;
@endif
        access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/access.log combined;
        access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/bytes.log bytes;
        error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/error.log error;
@if (!empty($ip_access_enabled))
        # The project's IP rules; the ACME challenge and the error pages stay open (allow all there).
@foreach ($ip_access_directives as $directive)
        {!! $directive !!}
@endforeach
@endif
        # Connection: upgrade only when the client asked to upgrade. Set per server,
        # not in a main-config map, so a vhost never needs a newer nginx.conf.
        set $pa_connection_upgrade "";
        if ($http_upgrade) {
            set $pa_connection_upgrade upgrade;
        }
@if (!empty($cookie_isolation_server))
        {!! $cookie_isolation_server !!}
@endif
        location / {
@if (!empty($maintenance) && empty($suspended))
            error_page 503 {{ $maintenance['page'] }};
            location = {{ $maintenance['page'] }} {
                root /opt/panelalpha/shared-hosting/webserver-config;
                add_header Retry-After {{ $maintenance['retry_after_seconds'] }} always;
@if (!empty($site_password_enabled))
                auth_request off;
@endif
            }
            set $pa_maintenance_block 1;
@if (!empty($maintenance['geo_var']))
            if (${{ $maintenance['geo_var'] }}) {
                set $pa_maintenance_block 0;
            }
@endif
@if (!empty($maintenance['cookie']))
            if ($cookie_pa_maintenance_bypass = "{{ $maintenance['cookie'] }}") {
                set $pa_maintenance_block 0;
            }
            if ($arg_pa_bypass = "{{ $maintenance['cookie'] }}") {
                add_header Set-Cookie "pa_maintenance_bypass={{ $maintenance['cookie'] }}; Path=/; HttpOnly{{ empty($edge_internal) ? '; Secure' : '' }}; SameSite=Lax";
                set $pa_maintenance_block 0;
            }
@endif
            if ($pa_maintenance_block) {
                return 503;
            }
@endif
            @if(!empty($suspended))
                error_page 503 /account-suspended.html;
                location = /account-suspended.html {
                    root  /opt/panelalpha/shared-hosting/webserver-config/document-root;
                }
                return 503;
            @elseif (!empty($redirect_url))
                return 301 "{!! $redirect_url !!}";
            @elseif (!empty($proxy_https))
@if (!empty($site_password_enabled))
                {!! $site_password_auth_request !!}
@endif
@if (!empty($overlay_enabled))
                {!! $overlay_location !!}
@endif
@if (!empty($cookie_isolation_location))
                {!! $cookie_isolation_location !!}
@endif
                resolver 127.0.0.54 valid=30s;
                proxy_http_version 1.1;
                proxy_set_header Host $host;
                proxy_set_header X-Real-IP $remote_addr;
                proxy_set_header X-Forwarded-For $remote_addr;
                proxy_set_header X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
                proxy_set_header X-Forwarded-Host $host;
                proxy_set_header X-Forwarded-Port {{ !empty($edge_internal) ? '$pa_visitor_port' : '$server_port' }};
                proxy_set_header Forwarded "";
                proxy_set_header Upgrade $http_upgrade;
                proxy_set_header Connection $pa_connection_upgrade;
                proxy_read_timeout 3600s;
                proxy_send_timeout 3600s;
                proxy_pass_header X-Accel-Buffering;
                proxy_ssl_server_name on;
                proxy_ssl_name $host;
                set $proxyupstream {{ $proxy_https['host'] }};
                # proxy_pass speaks HTTP/1.1 upstream, which loses gRPC's trailers
                # (grpc-status). gRPC-Web (application/grpc-web*) stays on proxy_pass.
                grpc_read_timeout 3600s;
                grpc_send_timeout 3600s;
                grpc_set_header Host $host;
                grpc_set_header X-Real-IP $remote_addr;
                grpc_set_header X-Forwarded-For $remote_addr;
                grpc_set_header X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
                grpc_set_header X-Forwarded-Host $host;
                grpc_set_header X-Forwarded-Port {{ !empty($edge_internal) ? '$pa_visitor_port' : '$server_port' }};
                grpc_set_header Forwarded "";
@if (!empty($cookie_isolation_grpc))
                {!! $cookie_isolation_grpc !!}
@endif
                grpc_ssl_server_name on;
                grpc_ssl_name $host;
                if ($http_content_type ~* "^application/grpc(\+[^;]*)?\s*(;|$)") {
                    grpc_pass {{ ($proxy_https['protocol'] ?? 'http') === 'https' ? 'grpcs' : 'grpc' }}://$proxyupstream:{{ $proxy_https['port'] }};
                }
                @if(($proxy_https['protocol'] ?? 'http') === 'https')
                proxy_pass https://$proxyupstream:{{ $proxy_https['port'] }};
                @else
                proxy_pass http://$proxyupstream:{{ $proxy_https['port'] }};
                @endif
                # As on :80, plus plain http to this host: the upstream only ever
                # saw http, so that is a downgrade of the visitor's https.
                proxy_redirect {{ $proxy_https['protocol'] ?? 'http' }}://$host:{{ $proxy_https['port'] }}/ /;
                proxy_redirect http://$host/ /;
@foreach (['localhost', '127.0.0.1', '[::1]', $proxy_https['host']] as $internal)
                proxy_redirect {{ $proxy_https['protocol'] ?? 'http' }}://{{ $internal }}:{{ $proxy_https['port'] }}/ /;
@endforeach
            @else
@if (!empty($site_password_enabled))
                {!! $site_password_auth_request !!}
@endif
@if (!empty($overlay_enabled))
                {!! $overlay_location !!}
@endif
                root /home/{{ $user }}{{ $relative_document_root }};
                disable_symlinks if_not_owner from=/home/{{ $user }};
                index index.html index.htm;
                try_files $uri $uri/ =404;
            @endif
        }
@if (!empty($site_password_enabled))
{!! $site_password_locations !!}
@endif
        location /{{ $user }}-error-pages/ {
@if (!empty($ip_access_enabled))
            allow all;
@endif
            alias /opt/panelalpha/shared-hosting/webserver-config/error-pages/;
            internal;
        }
        error_page 403 /{{ $user }}-error-pages/403.html;
        error_page 404 /{{ $user }}-error-pages/404.html;
        error_page 500 /{{ $user }}-error-pages/500.html;
        error_page 502 /{{ $user }}-error-pages/502.html;
        error_page 503 /{{ $user }}-error-pages/503.html;
        location /phpmyadmin {
@if(!empty($suspended))
            # As on :80: a suspended project must not keep database access
            # through phpMyAdmin.
            return 503;
@else
            # resolved per request: phpMyAdmin may not run yet, and a name nginx cannot resolve stops it loading
            resolver 127.0.0.54 valid=30s;
            set $pmahost phpmyadmin-users.shared-hosting.palocal;
            proxy_set_header X-Real-IP $remote_addr;
@if (!empty($cookie_isolation_phpmyadmin))
            {!! $cookie_isolation_phpmyadmin !!}
@endif
            set $pmapass 0;
            if ($arg_pmassotoken) {
                set $pmapass 1;
            }
            if ($cookie_PMASignonSession) {
                set $pmapass 1;
            }
            if ($pmapass) {
                rewrite ^([^.]*[^/])$ $1/ permanent;
                rewrite ^/phpmyadmin(.*) /$1 break;
                proxy_pass http://$pmahost;
            }
@endif
        }
        location = /panelalpha-sso/hub {
            resolver 127.0.0.54 valid=30s;
            set $enginehost core.shared-hosting.palocal;
            limit_except POST { deny all; }
            proxy_set_header   Host              $host;
            proxy_set_header   X-Real-IP         $remote_addr;
            proxy_set_header   X-Forwarded-For   $remote_addr;
            proxy_set_header   X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
            proxy_pass http://$enginehost/api/internal/hub-sso/{{ $user }};
        }
        location /panelalpha-sso {
            resolver 127.0.0.54 valid=30s;
            set $enginehost core.shared-hosting.palocal;
            proxy_set_header   Host              $host;
            proxy_set_header   X-Real-IP         $remote_addr;
            proxy_set_header   X-Forwarded-For   $remote_addr;
            proxy_set_header   X-Forwarded-Proto {{ !empty($edge_internal) ? '$pa_visitor_scheme' : '$scheme' }};
            set $ssopass 0;
            if ($arg_token) {
                set $ssopass 1;
            }
            if ($ssopass) {
                proxy_pass http://$enginehost/api/users/{{ $user }}/app/sso-token$is_args$args;
            }
        }
    }
@endif
@foreach ($proxy_extra ?? [] as $extra)
server {
@forelse (($extra['ips_v4'] ?? $ips_v4) as $ip)
    listen {{ $ip }}:{{ $extra['listen_port'] }};
@empty
    listen {{ $extra['listen_port'] }};
@endforelse
@foreach (($extra['ips_v6'] ?? $ips_v6) as $ip)
    listen [{{ $ip }}]:{{ $extra['listen_port'] }};
@endforeach
    server_name  {{ $domain }}@if (!empty($aliases)) {{ implode(' ', $aliases) }}@endif;
@foreach ($trusted_fronts ?? [] as $front)
    set_real_ip_from {{ $front }};
@endforeach
@if (!empty($trusted_fronts))
    real_ip_header X-Forwarded-For;
@endif
    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/access.log combined;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/{{ $domain }}/error.log error;
@if (!empty($ip_access_enabled))
    # The project's IP rules; the ACME challenge and the error pages stay open (allow all there).
@foreach ($ip_access_directives as $directive)
    {!! $directive !!}
@endforeach
@endif
    # Connection: upgrade only when the client asked to upgrade. Set per server,
    # not in a main-config map, so a vhost never needs a newer nginx.conf.
    set $pa_connection_upgrade "";
    if ($http_upgrade) {
        set $pa_connection_upgrade upgrade;
    }
@if (!empty($cookie_isolation_server))
    {!! $cookie_isolation_server !!}
@endif
    location / {
@if (!empty($maintenance) && empty($suspended))
        error_page 503 {{ $maintenance['page'] }};
        location = {{ $maintenance['page'] }} {
            root /opt/panelalpha/shared-hosting/webserver-config;
            add_header Retry-After {{ $maintenance['retry_after_seconds'] }} always;
@if (!empty($site_password_enabled))
            auth_request off;
@endif
        }
        set $pa_maintenance_block 1;
@if (!empty($maintenance['geo_var']))
        if (${{ $maintenance['geo_var'] }}) {
            set $pa_maintenance_block 0;
        }
@endif
@if (!empty($maintenance['cookie']))
        if ($cookie_pa_maintenance_bypass = "{{ $maintenance['cookie'] }}") {
            set $pa_maintenance_block 0;
        }
        if ($arg_pa_bypass = "{{ $maintenance['cookie'] }}") {
            add_header Set-Cookie "pa_maintenance_bypass={{ $maintenance['cookie'] }}; Path=/; HttpOnly; SameSite=Lax";
            set $pa_maintenance_block 0;
        }
@endif
        if ($pa_maintenance_block) {
            return 503;
        }
@endif
        @if(!empty($suspended))
            return 503;
        @else
@if (!empty($site_password_enabled))
            {!! $site_password_auth_request !!}
@endif
@if (!empty($cookie_isolation_location))
            {!! $cookie_isolation_location !!}
@endif
            resolver 127.0.0.54 valid=30s;
            proxy_http_version 1.1;
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $remote_addr;
            proxy_set_header X-Forwarded-Proto $scheme;
            proxy_set_header Forwarded "";
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection $pa_connection_upgrade;
            proxy_read_timeout 3600s;
            proxy_send_timeout 3600s;
            proxy_pass_header X-Accel-Buffering;
            set $proxyupstream {{ $extra['host'] }};
            proxy_pass {{ $extra['protocol'] ?? 'http' }}://$proxyupstream:{{ $extra['port'] }};
            proxy_redirect {{ $extra['protocol'] ?? 'http' }}://$host:{{ $extra['port'] }}/ /;
@foreach (['localhost', '127.0.0.1', '[::1]', $extra['host']] as $internal)
            proxy_redirect {{ $extra['protocol'] ?? 'http' }}://{{ $internal }}:{{ $extra['port'] }}/ /;
@endforeach
        @endif
    }
@if (!empty($site_password_enabled))
{!! $site_password_locations !!}
@endif
}
@endforeach
