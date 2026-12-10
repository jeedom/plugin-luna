#!/bin/bash
# Luna, image Debian 13 : bascule Internet Ethernet -> Wi-Fi -> 4G.
#
# NetworkManager gère seul la perte de lien (câble débranché, Wi-Fi perdu) : la
# route par défaut passe sur la connexion de métrique suivante en quelques
# secondes, et revient dès que le lien revient. Ce script ne traite que le cas
# « lien présent mais pas d'Internet » (box opérateur hors ligne) :
#   - il abaisse à chaud la priorité de l'Ethernet ou du Wi-Fi (nmcli device
#     modify : rien n'est enregistré dans le profil) ;
#   - il la rétablit par nmcli device reapply ;
#   - il ne réactive jamais une connexion et ne touche pas à la 4G (dernier
#     recours ; reapply sur cdc-wdm0 efface son adresse IP).
# La surveillance du modem lui-même est assurée par jeedomLTE.

TEST_IPS=${TEST_IPS:-"8.8.8.8 1.1.1.1 9.9.9.9"}
INTERVAL=${CHECK_MAIN_INTERVAL:-30}
PENALTY=10000
RT_TABLE=100   # table « retour par le LAN » (routage par règles du noyau)
RT_PRIO=100

# Device connecté d'un type donné (ethernet, wifi)
active_dev() {
    nmcli -t -f DEVICE,TYPE,STATE device |
        awk -F: -v t="$1" '$2 == t && $3 ~ /^connected/ {print $1; exit}'
}

# Métrique actuelle de la route par défaut d'un device
route_metric() {
    ip -4 route show default dev "$1" 2>/dev/null |
        awk '{for (i = 1; i < NF; i++) if ($i == "metric") {print $(i + 1); exit}}'
}

has_internet() {
    local ip
    for ip in $TEST_IPS; do
        ping -n -q -I "$1" -c 2 -W 2 "$ip" >/dev/null 2>&1 && return 0
    done
    return 1
}

check_dev() {
    local dev metric
    dev=$(active_dev "$1"); [ -n "$dev" ] || return
    metric=$(route_metric "$dev"); [ -n "$metric" ] || return   # pas de passerelle
    if has_internet "$dev"; then
        if [ "$metric" -ge "$PENALTY" ]; then
            echo "Internet revenu sur $dev : priorité normale"
            nmcli device reapply "$dev" >/dev/null
        fi
    elif [ "$metric" -lt "$PENALTY" ]; then
        echo "Pas d'Internet sur $dev : priorité abaissée ($metric -> $((metric + PENALTY)))"
        nmcli device modify "$dev" ipv4.route-metric $((metric + PENALTY)) >/dev/null
    fi
}

# Garde la box joignable depuis tout le LAN quand la 4G est la route par défaut :
# ce qui part avec l'adresse Ethernet repart par la passerelle Ethernet.
lan_return() {
    ip rule show >/dev/null 2>&1 || return      # noyau sans routage par règles
    ip rule del priority $RT_PRIO 2>/dev/null
    local dev src gw
    dev=$(active_dev ethernet); [ -n "$dev" ] || return
    src=$(ip -4 -o addr show dev "$dev" | awk '{split($4, a, "/"); print a[1]; exit}')
    gw=$(nmcli -g IP4.GATEWAY device show "$dev")
    [ -n "$src" ] && [ -n "$gw" ] || return
    ip route replace default via "$gw" dev "$dev" table $RT_TABLE
    ip rule add priority $RT_PRIO from "$src" table $RT_TABLE
}

# Arrêt du service (ExecStopPost) : tout remettre comme NetworkManager l'a configuré
if [ "$1" = "stop" ]; then
    for t in ethernet wifi; do
        dev=$(active_dev "$t")
        metric=$([ -n "$dev" ] && route_metric "$dev")
        if [ -n "$metric" ] && [ "$metric" -ge "$PENALTY" ]; then
            nmcli device reapply "$dev" >/dev/null
        fi
    done
    ip rule del priority $RT_PRIO 2>/dev/null
    ip route flush table $RT_TABLE 2>/dev/null
    exit 0
fi

nm-online -s -q -t 120

# Anciennes versions : pénalité enregistrée dans les profils, à retirer une fois
nmcli -t -f NAME,TYPE connection show | while IFS=: read -r name type; do
    case "$type" in 802-3-ethernet|802-11-wireless|gsm) ;; *) continue ;; esac
    m=$(nmcli -g ipv4.route-metric connection show "$name")
    if [ "${m:--1}" -ge "$PENALTY" ]; then
        nmcli connection modify "$name" ipv4.route-metric $((m - PENALTY))
    fi
done

while true; do
    check_dev ethernet
    check_dev wifi
    lan_return
    sleep "$INTERVAL"
done
