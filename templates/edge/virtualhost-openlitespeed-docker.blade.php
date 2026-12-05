{{-- The main-config entry an edge server's Docker-project vhost needs (OpenLiteSpeed): the proxy vhost's document --}}
{{-- root holds only what is not proxied (the ACME challenge), and the vhost config carries the proxy. --}}
virtualhost {{ $domain }} {
  vhRoot                  /opt/panelalpha/shared-hosting/webserver-config/document-root
  configFile              $SERVER_ROOT/conf/vhosts/{{ $domain }}.conf
  allowSymbolLink         1
  enableScript            1
  restrained              1
  setUIDMode              0
}
