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
    # Files in the document root never served: the per-domain PHP settings the engine writes there, and logs, database
    # dumps, backups, editor leftovers, .env files and VCS folders a site or a plugin leaves in it.
    location ~* (?:\.(?:log|sql|bak|save|orig|swp|swo)|\.sql\.[^/]+|/wp-config\.php[^/]+|[^/]~|/\.user\.ini|/\.env(?:[._-][^/]*)?|/\.(?:git|svn|hg)(?:/.*)?)\.*$ {
        return 404;
    }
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
        @elseif (!empty($force_https_redirect))
            {{-- 308, not 301: a client follows it with the same method and body, so a POST to http:// is not turned into a GET. --}}
            return 308 https://$host$request_uri;
        @else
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
@if (!empty($php_server_upstream))
            # The shared PHP server behind this front serves the site from /home.
            proxy_pass http://{{ $php_server_upstream }};
@else
            set $userhost {{ $user }};
            proxy_pass http://$userhost:{{ $app_port }};
@endif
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
        # A suspended project returns 503 for its site, but phpMyAdmin sits
        # outside `location /` and kept working for anyone with a token or an
        # open session, so suspension did not cut database access.
@if(!empty($suspended))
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
@if (!empty($ssl_enabled))
    server {
@forelse ($ips_v4 as $ip)
        listen {{ $ip }}:443 ssl;
@empty
        listen 443 ssl;
@endforelse
@foreach ($ips_v6 as $ip)
        listen [{{ $ip }}]:443 ssl;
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
        location ~* (?:\.(?:log|sql|bak|save|orig|swp|swo)|\.sql\.[^/]+|/wp-config\.php[^/]+|[^/]~|/\.user\.ini|/\.env(?:[._-][^/]*)?|/\.(?:git|svn|hg)(?:/.*)?)\.*$ {
            return 404;
        }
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
                add_header Set-Cookie "pa_maintenance_bypass={{ $maintenance['cookie'] }}; Path=/; HttpOnly; Secure; SameSite=Lax";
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
            @else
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
                proxy_set_header Forwarded "";
                proxy_set_header Upgrade $http_upgrade;
                proxy_set_header Connection $pa_connection_upgrade;
                proxy_read_timeout 3600s;
                proxy_send_timeout 3600s;
                proxy_ssl_server_name on;
                proxy_ssl_name $host;
@if (!empty($php_server_upstream))
                # The shared PHP server behind this front: plain HTTP, X-Forwarded-Proto tells it the visitor used TLS.
                proxy_pass http://{{ $php_server_upstream }};
@else
                set $userhost {{ $user }};
                @if($app_ssl_port == 443)
                proxy_pass https://$userhost:{{ $app_ssl_port }};
                @else
                proxy_pass http://$userhost:{{ $app_ssl_port }};
                @endif
@endif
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
            # As on :80: a suspended project must not keep database access
            # through phpMyAdmin.
@if(!empty($suspended))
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