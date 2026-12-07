ServerRoot "/usr/local/apache2"
ServerName localhost
# Every response names Apache, but not its version or modules, and error pages carry no signature.
ServerTokens Prod
ServerSignature Off

@if (!empty($behind_front))
{{-- The shared PHP server behind nginx-proxy: plain HTTP on loopback only; the front does TLS. --}}
Listen {{ $ips_v4[0] }}:{{ $http_port }}
@else
Listen 80
Listen 443
@endif

LoadModule mpm_event_module modules/mod_mpm_event.so
LoadModule authn_file_module modules/mod_authn_file.so
LoadModule authn_core_module modules/mod_authn_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule authz_groupfile_module modules/mod_authz_groupfile.so
LoadModule authz_user_module modules/mod_authz_user.so
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule access_compat_module modules/mod_access_compat.so
LoadModule auth_basic_module modules/mod_auth_basic.so
LoadModule reqtimeout_module modules/mod_reqtimeout.so
LoadModule filter_module modules/mod_filter.so
LoadModule mime_module modules/mod_mime.so
LoadModule log_config_module modules/mod_log_config.so
LoadModule env_module modules/mod_env.so
LoadModule headers_module modules/mod_headers.so
LoadModule setenvif_module modules/mod_setenvif.so
LoadModule version_module modules/mod_version.so
LoadModule proxy_module modules/mod_proxy.so
LoadModule proxy_http_module modules/mod_proxy_http.so
LoadModule proxy_fcgi_module modules/mod_proxy_fcgi.so
LoadModule ssl_module modules/mod_ssl.so
LoadModule unixd_module modules/mod_unixd.so
LoadModule status_module modules/mod_status.so
LoadModule autoindex_module modules/mod_autoindex.so
LoadModule dir_module modules/mod_dir.so
LoadModule alias_module modules/mod_alias.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule remoteip_module modules/mod_remoteip.so

<IfModule unixd_module>
    User www-data
    Group www-data
</IfModule>

ServerAdmin you@example.com

<Directory />
    AllowOverride none
    Require all denied
</Directory>

DocumentRoot "/usr/local/apache2/htdocs"
<Directory "/usr/local/apache2/htdocs">
    Options Indexes FollowSymLinks
    AllowOverride None
    Require all granted
</Directory>

<IfModule dir_module>
    DirectoryIndex index.html
</IfModule>

<Files ".ht*">
    Require all denied
</Files>

ErrorLog /opt/panelalpha/shared-hosting/webserver-logs/apache/error.log
LogLevel warn

<IfModule log_config_module>
    LogFormat "%h %l %u %t \"%r\" %>s %b \"%{Referer}i\" \"%{User-Agent}i\"" combined
    LogFormat "%h %l %u %t \"%r\" %>s %b" common

    <IfModule logio_module>
      LogFormat "%h %l %u %t \"%r\" %>s %b \"%{Referer}i\" \"%{User-Agent}i\" %I %O" combinedio
    </IfModule>

    CustomLog /opt/panelalpha/shared-hosting/webserver-logs/apache/access.log combined
</IfModule>

<IfModule alias_module>
    ScriptAlias /cgi-bin/ "/usr/local/apache2/cgi-bin/"
</IfModule>

<Directory "/usr/local/apache2/cgi-bin">
    AllowOverride None
    Options None
    Require all granted
</Directory>

<IfModule headers_module>
    RequestHeader unset Proxy early
</IfModule>

<IfModule mime_module>
    TypesConfig conf/mime.types
    AddType application/x-compress .Z
    AddType application/x-gzip .gz .tgz
</IfModule>

<IfModule proxy_html_module>
    Include conf/extra/proxy-html.conf
</IfModule>

@if (!empty($behind_front))
# The visitor's address and scheme come from nginx-proxy in front, the only client this server has.
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy 127.0.0.1
SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on
<IfModule proxy_fcgi_module>
# PHP sees the port the visitor used (the front's X-Forwarded-Port), not this server's own 8098.
ProxyFCGISetEnvIf "%{HTTP:X-Forwarded-Port} =~ /^[0-9]+$/" SERVER_PORT "%{HTTP:X-Forwarded-Port}"
</IfModule>
@else
IncludeOptional /opt/panelalpha/shared-hosting/webserver-config/apache/cloudflare-realip.conf
@endif
@if (!empty($edge_catch_all))
{{-- The edge server: its catch-all comes before every site's vhost and is the default for each address. --}}
{!! $edge_catch_all !!}
@endif
IncludeOptional conf.d/*.conf

@if (empty($edge_catch_all))
@if(empty($ips_v4))
<VirtualHost *:{{ $http_port ?? 80 }}>
@else
<VirtualHost @foreach($ips_v4 as $ip){{ $ip }}:{{ $http_port ?? 80 }} @endforeach @foreach($ips_v6 as $ip)[{{ $ip }}]:{{ $http_port ?? 80 }} @endforeach>
@endif
    ServerName default.invalid
    ServerAlias *
    {{-- Every path goes to one no site has: a 404 with the 404 page, not the page itself with a 200. --}}
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
    <Directory /opt/panelalpha/shared-hosting/webserver-config/document-root>
        Require all granted
        AllowOverride None
    </Directory>
    ErrorDocument 404 /404.html
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/404\.html$
    RewriteRule ^ /.panelalpha-no-site [L]
</VirtualHost>
@endif

@if (empty($behind_front) && empty($edge_catch_all))
@if(empty($ips_v4))
<VirtualHost *:443>
@else
<VirtualHost @foreach($ips_v4 as $ip){{ $ip }}:443 @endforeach @foreach($ips_v6 as $ip)[{{ $ip }}]:443 @endforeach>
@endif
    ServerName default.invalid
    ServerAlias *
    DocumentRoot /opt/panelalpha/shared-hosting/webserver-config/document-root
    SSLEngine on
    SSLCertificateFile    {{ $ssl_cert_file }}
    SSLCertificateKeyFile {{ $ssl_cert_key_file }}
    <Directory /opt/panelalpha/shared-hosting/webserver-config/document-root>
        Require all granted
        AllowOverride None
    </Directory>
    ErrorDocument 404 /404.html
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/404\.html$
    RewriteRule ^ /.panelalpha-no-site [L]
</VirtualHost>
@endif

<IfModule ssl_module>
    SSLRandomSeed startup builtin
    SSLRandomSeed connect builtin
@if (empty($behind_front))
    # The *.panelalpha.online relay connects without SNI: its handshake gets the default vhost of :443 and its Host
    # header picks the site's. Since 2.4.64 the default `secure` policy answers 421 when the two vhosts' certificates
    # differ; `authonly` still refuses the switch when their client-certificate settings differ.
    <IfDirective SSLVHostSNIPolicy>
        SSLVHostSNIPolicy authonly
    </IfDirective>
@endif
</IfModule>

@if (!empty($modsecurity_enabled))
LoadModule security3_module /usr/lib/apache2/modules/mod_security3.so
modsecurity on
modsecurity_rules_file /opt/modsecurity/main.conf
@endif
