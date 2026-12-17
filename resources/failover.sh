#!/bin/bash
# Luna d'usine (PPP) et Debian 13 (QMI). NetworkManager gère les pertes de
# lien. Ne jamais réactiver une connexion ni faire de reapply sur le modem :
# sur cdc-wdm0, cela peut effacer son adresse IP. jeedomLTE surveille le modem.
export LC_ALL=C
TEST_IPS=${TEST_IPS:-"8.8.8.8 1.1.1.1 9.9.9.9"}
TEST_IPS6=${TEST_IPS6:-"2606:4700:4700::1111 2001:4860:4860::8888 2620:fe::fe"}
INTERVAL=${CHECK_MAIN_INTERVAL:-30}
PENALTY=10000
RT_TABLE=100
RT_PRIO=100

active_dev() {
    nmcli -t -f DEVICE,TYPE,STATE device |
        awk -F: -v t="$1" '$2 == t && $3 == "connected" {print $1; exit}'
}

# Le port de contrôle (ttyUSB ou cdc-wdm) ne porte pas les paquets IP.
lte_iface() {
    local dev iface
    dev=$(nmcli -t -f DEVICE,TYPE,CONNECTION device |
        awk -F: 'NF == 3 && $2 == "gsm" && $3 == "JeedomLTE" {print $1; exit}')
    [ -n "$dev" ] || return 1
    iface=$(nmcli -g GENERAL.IP-IFACE device show "$dev" 2>/dev/null)
    [[ "$iface" =~ ^(ppp[0-9]+|ww[a-zA-Z0-9_.-]+)$ ]] || return 1
    echo "$iface"
}

# Une route sans métrique explicite a la priorité 0. Ignorer les routes de rejet.
route_metric() {
    ip "-$1" route show default dev "$2" 2>/dev/null |
        awk '$1 == "default" {
            m=0; for (i=1; i<NF; i++) if ($i=="metric") m=$(i+1)
            if (!found || m<best) best=m
            found=1
        } END {if (found) print best}'
}

has_internet() {
    local ip
    if [ -n "$2" ]; then
        for ip in $TEST_IPS; do
            ping -4 -n -q -I "$1" -c 2 -W 2 "$ip" >/dev/null 2>&1 && return 0
        done
    fi
    if [ -n "$3" ]; then
        for ip in $TEST_IPS6; do
            ping -6 -n -q -I "$1" -c 2 -W 2 "$ip" >/dev/null 2>&1 && return 0
        done
    fi
    return 1
}

check_dev() {
    local dev m4 m6
    local -a changes=()
    dev=$(active_dev "$1")
    [ -n "$dev" ] || return
    m4=$(route_metric 4 "$dev")
    m6=$(route_metric 6 "$dev")
    [ -n "$m4$m6" ] || return
    if [ "${2:-}" = stop ] || has_internet "$dev" "$m4" "$m6"; then
        primary_ok=1
        if (( m4 >= PENALTY || m6 >= PENALTY )); then
            nmcli device reapply "$dev" >/dev/null
        fi
    else
        if [ -n "$m4" ] && (( m4 < PENALTY )); then
            changes+=(ipv4.route-metric "$((m4 + PENALTY))")
        fi
        if [ -n "$m6" ] && (( m6 < PENALTY )); then
            changes+=(ipv6.route-metric "$((m6 + PENALTY))")
        fi
        if (( ${#changes[@]} )); then
            echo "Pas d'Internet sur $dev, priorité abaissée"
            nmcli device modify "$dev" "${changes[@]}" >/dev/null
        fi
    fi
}

# Avec un accès principal IPv4, sa métrique ne peut pas concurrencer une
# route IPv6. Placer un rejet juste avant la 4G, sans remplacer de route ni
# masquer les routes plus spécifiques. Ne jamais toucher au profil QMI actif.
# Le dispatcher rappelle cette fonction même lorsque les sondes sont coupées.
sync_lte() (
    flock -w 5 9 || exit 1
    local lte mobile m6 type dev metric preferred6 wanted="" previous=""
    lte=$(lte_iface)
    if [ -n "$lte" ]; then
        m6=$(route_metric 6 "$lte")
    fi
    if (( m6 > 1 )); then
        # En IPv6 seule, la route annoncée par le modem peut garder la
        # métrique 1024, même si la 4G est placée en tête dans l'onglet Général.
        mobile=$(nmcli -g ipv4.route-metric connection show id JeedomLTE)
        [[ "$mobile" =~ ^[0-9]+$ ]] || mobile=$(route_metric 4 "$lte")
        mobile=${mobile:-$m6}
        for type in ethernet wifi; do
            dev=$(active_dev "$type")
            [ -n "$dev" ] || continue
            preferred6=$(route_metric 6 "$dev")
            if [ -n "$preferred6" ] && (( preferred6 < m6 )); then
                wanted=""
                break
            fi
            metric=$(route_metric 4 "$dev")
            if [ -n "$metric" ] && (( metric < mobile && metric < PENALTY )); then
                wanted=$((m6 - 1))
            fi
        done
    fi
    if [ -f /run/luna-lte.metric ]; then
        read -r previous < /run/luna-lte.metric
    fi
    # Ne supprimer que le rejet créé par Luna. Un ajout ne remplace jamais
    # une route existante et le verrou sérialise dispatcher et supervision.
    if [[ "$previous" =~ ^[0-9]+$ ]]; then
        if ip -6 route show default proto 242 | grep -Eq "^unreachable default .*metric $previous( |$)"; then
            [ "$previous" != "$wanted" ] || exit 0
            ip -6 route del unreachable default metric "$previous" proto 242 || exit 1
        fi
        rm -f /run/luna-lte.metric
    fi
    if [ -n "$wanted" ]; then
        ip -6 route add unreachable default metric "$wanted" proto 242 || exit 1
        echo "$wanted" > /run/luna-lte.metric
    fi
) 9>/run/luna-lte.lock

# Garde la box joignable depuis tout le LAN quand la 4G est la route par défaut :
# ce qui part avec l'adresse Ethernet repart par la passerelle Ethernet.
lan_return() {
    ip rule show >/dev/null 2>&1 || return      # noyau sans routage par règles
    ip rule del priority $RT_PRIO table $RT_TABLE 2>/dev/null
    local dev src gw
    dev=$(active_dev ethernet); [ -n "$dev" ] || return
    src=$(ip -4 -o addr show dev "$dev" | awk '{split($4, a, "/"); print a[1]; exit}')
    gw=$(nmcli -g IP4.GATEWAY device show "$dev")
    [ -n "$src" ] && [ -n "$gw" ] || return
    ip route replace default via "$gw" dev "$dev" table $RT_TABLE
    ip rule add priority $RT_PRIO from "$src" table $RT_TABLE
}

case "$1" in
    routes) sync_lte; exit $? ;;
    stop)
        check_dev ethernet stop
        check_dev wifi stop
        if [ -x /usr/libexec/luna-control ]; then
            ip rule del priority $RT_PRIO table $RT_TABLE 2>/dev/null
            ip route flush table $RT_TABLE 2>/dev/null
        fi
        sync_lte
        exit 0
        ;;
esac

nm-online -s -q -t 120

# Retirer uniquement les anciennes pénalités inscrites dans les profils.
nmcli -t -f UUID,TYPE connection show | while IFS=: read -r uuid type; do
    case "$type" in 802-3-ethernet|802-11-wireless|gsm) ;; *) continue ;; esac
    m=$(nmcli -g ipv4.route-metric connection show uuid "$uuid")
    case "$m" in
        10100|10200|10300) nmcli connection modify uuid "$uuid" ipv4.route-metric "$((m - PENALTY))" ;;
    esac
done

# Tester la 4G uniquement quand les accès principaux sont indisponibles.
# Ne pas relancer le modem sur un échec ICMP.
check_lte() {
    local dev status
    dev=$(lte_iface)
    [ -n "$dev" ] || return
    if has_internet "$dev" "$(route_metric 4 "$dev")" "$(route_metric 6 "$dev")"; then
        status="Internet disponible sur $dev"
    else
        status="Accès Internet non confirmé sur $dev"
    fi
    [ "$last_lte" = "$status" ] || echo "$status"
    last_lte=$status
}

while true; do
    primary_ok=0
    check_dev ethernet
    check_dev wifi
    sync_lte
    if (( primary_ok )); then
        last_lte=""
    else
        check_lte
    fi
    if [ -x /usr/libexec/luna-control ]; then
        lan_return
    fi
    sleep "$INTERVAL"
done
