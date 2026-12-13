virtualhost {{ $domain }} {
  vhRoot                  /home/{{ $user }}
  configFile              $SERVER_ROOT/conf/vhosts/{{ $domain }}.conf
  allowSymbolLink         2
  enableScript            1
  restrained              1
  setUIDMode              0
}
