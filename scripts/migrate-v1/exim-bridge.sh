# Sourced by export-v1.sh and rollback-v1.sh: Engine 1.0's Exim and the address of Docker's bridge.
#
# Engine 1.0 has Exim listen on a fixed 172.17.0.1, where the sites' containers send their mail. Sysbox's package,
# which 2.x installs and a rollback keeps, moves that bridge to 172.20.0.1.

bridge_gateway() { docker network inspect bridge -f '{{(index .IPAM.Config 0).Gateway}}' 2>/dev/null || true; }

# Has Engine 1.0's Exim listen on the bridge as it is now, in the file it reads and in the templates 1.0 writes that
# file from. Any other address it listens on stays.
point_exim_at_bridge() { # <engine dir>
    local gateway file current kept
    gateway=$(bridge_gateway)
    [ -n "$gateway" ] || return 0
    for file in config/exim/update-exim4.conf.conf templates/config/exim-update-conf.blade.php \
        templates/config/exim/update-exim4.conf.conf; do
        file="$1/$file"
        [ -f "$file" ] || continue
        current=$(sed -n "s/^dc_local_interfaces='\(.*\)'.*/\1/p" "$file" | tail -n1)
        # Empty is every address.
        [ -n "$current" ] || continue
        kept=$(printf '%s\n' "$current" | tr -d ' ' | tr ';' '\n' |
            { grep -vxF -e 172.17.0.1 -e 172.20.0.1 -e "$gateway" -e '' || true; } | paste -sd';' | sed 's/;/ ; /g')
        sed -i "s/^dc_local_interfaces=.*/dc_local_interfaces='${kept:+$kept ; }$gateway'/" "$file"
    done
}

# Takes away what an operator can have added by hand to get mail going after a rollback: 172.17.0.1 on docker0 and a
# redirect of port 25 to it. Left in place, it keeps mail from an Exim that listens on the bridge's own address.
remove_exim_redirect() {
    local gateway rule
    gateway=$(bridge_gateway)
    [ -n "$gateway" ] && [ "$gateway" != 172.17.0.1 ] || return 0
    iptables -w -t nat -S 2>/dev/null |
        sed -nE 's/^-A ((PREROUTING|OUTPUT) .*--dport 25 .*--to-destination 172\.17\.0\.1(:25)?( .*)?)$/\1/p' |
        while IFS= read -r rule; do
            printf '%s\n' "$rule" | xargs iptables -w -t nat -D || true
        done || true
    ip addr del 172.17.0.1/32 dev docker0 2>/dev/null || true
}

# A mail container is "Up" with no Exim in it once Exim has given up on an address the host does not have.
exim_answers() {
    local gateway _
    gateway=$(bridge_gateway)
    [ -n "$gateway" ] || return 1
    for _ in $(seq 1 15); do
        ss -ltnH | awk '{ print $4 }' | grep -qxE "(${gateway//./\\.}|0\.0\.0\.0|\*):25" && return 0
        sleep 2
    done
    return 1
}
