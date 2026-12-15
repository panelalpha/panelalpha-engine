services:
  php:
    build:
      context: .
      dockerfile: ./Dockerfile
    image: ghcr.io/panelalpha/engine-user-php-ls:v2.2.0-20261028
    pull_policy: missing
    restart: always
    hostname: {{ $user }}
    extra_hosts:
      - "host.docker.internal:host-gateway"
    container_name: {{ $user }}
    volumes:
      - /home/{{ $user }}/:/home/{{ $user }}/
      - /home/{{ $user }}/:/var/www/
      - ./log:/var/log
      - ./crontabs/www-data:/var/spool/cron/crontabs/{{ $user }}
      - ./msmtp/msmtprc:/etc/msmtprc:ro
      - ./services/:/etc/s6/account/:ro
      - ./redis/conf.d/:/etc/redis/conf.d/:ro
      - ./entrypoint-init.d/:/entrypoint-init.d/:ro
@foreach ($php_versions as $php_version)
      - ./php/{{ $php_version }}/default.ini:/usr/local/lsws/lsphp{{ str_replace(".", "", $php_version) }}/etc/php/{{ $php_version }}/mods-available/90-panelalpha-default.ini:ro
      - ./php/{{ $php_version }}/custom.ini:/usr/local/lsws/lsphp{{ str_replace(".", "", $php_version) }}/etc/php/{{ $php_version }}/mods-available/91-panelalpha-custom.ini:ro
@endforeach
    tty: true
    {{ !empty($cpu_limit) ? ("cpus: " . $cpu_limit) : "" }}
    {{ !empty($memory_limit) ? ("mem_limit: " . $memory_limit . "M") : "" }}
    {{ !empty($memory_limit) ? ("memswap_limit: " . $memory_limit . "M") : "" }}
    {{ !empty($pids_limit) ? ("pids_limit: " . $pids_limit) : "" }}
@if ($device_read_bps || $device_write_bps)
    blkio_config:
@if ($device_read_bps)
      device_read_bps:
        - path: {{ $block_device }}
          rate: '{{ $device_read_bps }}'
@endif
@if ($device_write_bps)
      device_write_bps:
        - path: {{ $block_device }}
          rate: '{{ $device_write_bps }}'
@endif
@endif
networks: 
  default: 
    name: pash-tenants
    external: true
