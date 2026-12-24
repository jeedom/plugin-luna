#!/bin/bash
# Luna d'usine : le pilote intégré rtl8821cs peut se bloquer. Il échoue alors à
# chaque scan (rtl8821c_power_on), remplit les journaux du noyau et refuse toute
# connexion WiFi. Détacher puis rattacher la puce la réinitialise sans redémarrer.
#
#   check  : 0 rien à faire, 10 réparation nécessaire, 11 nombre d'essais dépassé
#   repair : à lancer détaché (systemd-run), l'accès distant peut se couper
export LC_ALL=C
DRIVER=${DRIVER:-/sys/bus/sdio/drivers/rtl8821cs}
STATE=${STATE:-/run/luna-wifi-recovery}
UPTIME=${UPTIME:-/proc/uptime}
MIN_DELAY=3600
MAX_PER_DAY=3
DAY=86400

# Horodatage noyau (µs) du dernier plantage encore présent dans dmesg.
last_crash() {
    dmesg | sed -n 's/^\[ *\([0-9]*\)\.\([0-9]*\)\] PC is at rtl8821c_power_on.*/\1\2/p' | tail -n 1
}

# Identifiant SDIO de la puce, par exemple mmc0:0001:1.
chip() {
    local dev
    for dev in "$DRIVER"/*:*; do
        [ -e "$dev" ] && basename "$dev" && return 0
    done
    return 1
}

interfaces() {
    ls "$DRIVER/$1/net" 2>/dev/null
}

iface_state() {
    nmcli -t -f DEVICE,STATE device | awk -F: -v d="$1" '$1 == d {print $2; exit}'
}

# Client connecté ou point d'accès actif : la puce fonctionne.
in_use() {
    local iface
    for iface in $(interfaces "$1"); do
        [ "$(iface_state "$iface")" = connected ] && return 0
    done
    return 1
}

now() {
    cut -d. -f1 "$UPTIME"
}

check() {
    local crash seen="" id t time attempts=0 last=""
    if ! id=$(chip); then
        # Puce perdue lors d'un rechargement : seul un redémarrage la récupère.
        [ -f "$STATE/lost" ] && return 11
        return 0
    fi
    crash=$(last_crash)
    [ -n "$crash" ] || return 0
    mkdir -p "$STATE" || return 0
    [ -f "$STATE/seen" ] && read -r seen < "$STATE/seen"
    echo "$crash" > "$STATE/seen"
    # Agir seulement si le pilote plante encore depuis le contrôle précédent.
    [ -n "$seen" ] && [ "$crash" -gt "$seen" ] || return 0
    in_use "$id" && return 0
    # Temps depuis le démarrage : insensible aux changements d'heure.
    time=$(now)
    if [ -f "$STATE/attempts" ]; then
        while read -r t; do
            if (( time - t < DAY )); then
                attempts=$((attempts + 1))
                last=$t
            fi
        done < "$STATE/attempts"
    fi
    (( attempts < MAX_PER_DAY )) || return 11
    [ -z "$last" ] || (( time - last >= MIN_DELAY )) || return 0
    return 10
}

# Les profils à connexion automatique liés à l'interface, un UUID par ligne.
profiles() {
    local uuid type auto
    nmcli -t -f UUID,TYPE,AUTOCONNECT connection show | while IFS=: read -r uuid type auto; do
        [ "$type" = 802-11-wireless ] && [ "$auto" = yes ] || continue
        [ "$(nmcli -g connection.interface-name connection show uuid "$uuid")" = "$1" ] && echo "$uuid"
    done
}

repair() {
    local id iface uuid i managed="" before after
    id=$(chip) || return 1
    mkdir -p "$STATE" || return 1
    now >> "$STATE/attempts"
    for iface in $(interfaces "$id"); do
        [ "$(iface_state "$iface")" = unmanaged ] || managed="$managed $iface"
    done
    for iface in $managed; do
        nmcli device set "$iface" managed no
    done
    sleep 2
    echo "$id" > "$DRIVER/unbind"
    sleep 3
    before=$(last_crash)
    echo "$id" > "$DRIVER/bind"
    for ((i = 0; i < 20; i++)); do
        [ -n "$(interfaces "$id")" ] && break
        sleep 1
    done
    if [ -z "$(interfaces "$id")" ]; then
        touch "$STATE/lost"
        echo "Puce WiFi non détectée après le rechargement du pilote" > "$STATE/result"
        return 1
    fi
    sleep 5
    for iface in $managed; do
        nmcli device set "$iface" managed yes
    done
    # Laisser NetworkManager reconnecter, puis relancer ce qui ne l'est pas.
    sleep 20
    for iface in $managed; do
        for uuid in $(profiles "$iface"); do
            [ "$(iface_state "$iface")" = connected ] && break
            nmcli -w 45 connection up uuid "$uuid" >/dev/null 2>&1
        done
    done
    after=$(last_crash)
    [ -z "$after" ] || echo "$after" > "$STATE/seen"
    if [ -n "$after" ] && [ "$after" != "$before" ]; then
        echo "Pilote WiFi rechargé mais toujours en erreur" > "$STATE/result"
        return 1
    fi
    if in_use "$id"; then
        echo "Pilote WiFi rechargé, WiFi connecté" > "$STATE/result"
    else
        echo "Pilote WiFi rechargé, WiFi non connecté" > "$STATE/result"
    fi
}

case "$1" in
    check) check ;;
    repair) repair ;;
    *) echo "Usage: $0 check|repair" >&2; exit 2 ;;
esac
