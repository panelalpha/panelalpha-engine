{{-- The main-config entry an edge server's Docker-project vhost needs (LiteSpeed Enterprise). --}}
<virtualHost>
  <name>{{ $domain }}</name>
  <vhRoot>/opt/panelalpha/shared-hosting/webserver-config/document-root</vhRoot>
  <configFile>$SERVER_ROOT/conf/vhosts/{{ $domain }}.xml</configFile>
  <allowSymbolLink>1</allowSymbolLink>
  <enableScript>1</enableScript>
  <restrained>1</restrained>
  <setUIDMode>2</setUIDMode>
  <chrootMode>0</chrootMode>
</virtualHost>
