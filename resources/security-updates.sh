#!/bin/sh
set -eu

# Même détection que luna::isNativeImage(). L'image d'usine reste inchangée.
[ -x /usr/libexec/luna-control ] && [ -d /run/systemd/system ] || exit 0

# L'image récente fournit déjà la politique de sécurité. Seul le nettoyage
# hebdomadaire doit alors être ajouté, sans remplacer le fichier de l'image.
target=/etc/apt/apt.conf.d/99zz-luna-security
if [ -s /etc/apt/apt.conf.d/99zz-jeedom-security-upgrades ]; then
    source_file="$(dirname "$0")/99zz-luna-autoclean"
else
    source_file="$(dirname "$0")/99zz-luna-security"
fi

if [ "${1:-}" = --check ]; then
    command -v unattended-upgrade >/dev/null
    [ -x /usr/sbin/needrestart ]
    cmp -s "$source_file" "$target"
    for timer in apt-daily.timer apt-daily-upgrade.timer; do
        systemctl is-enabled --quiet "$timer"
        systemctl is-active --quiet "$timer"
    done
    exit 0
fi

if [ "${1:-}" = --status ]; then
    if sh "$0" --check; then
        echo active
    else
        echo inactive
    fi

    # APT actualise ce témoin après un passage réussi, même sans correctif.
    stamp=/var/lib/apt/periodic/upgrade-stamp
    [ -f "$stamp" ] || exit 0
    date -r "$stamp" +%s
    [ "${2:-}" != --brief ] || exit 0

    # Un même passage peut produire plusieurs transactions APT.
    history=/var/log/apt/history.log
    set --
    for file in "$history.1.gz" "$history"; do
        if [ -r "$file" ]; then set -- "$@" "$file"; fi
    done
    [ "$#" -gt 0 ] || exit 0
    zcat -f "$@" | awk -v last="$(date -r "$stamp" '+%F %T')" '
        BEGIN { split(last, cutoff, " ") }
        /^Start-Date:/ { automatic = 0; packages = 0 }
        /^Commandline:/ { automatic = ($2 == "/usr/bin/unattended-upgrade" || $2 == "unattended-upgrade") }
        automatic && /^(Install|Upgrade):/ { packages += gsub(/\(/, "") }
        /^Error:/ { automatic = 0 }
        automatic && /^End-Date:/ && $2 == cutoff[1] && $3 <= cutoff[2] { total += packages }
        END { print total + 0 }
    '
    exit 0
fi

[ "${1:-}" = --install ] || exit 1
# Poser la restriction avant que le paquet puisse activer les mises à jour.
install -C -m 0644 "$source_file" "$target"
if ! command -v unattended-upgrade >/dev/null || [ ! -x /usr/sbin/needrestart ]; then
    apt-get update || echo "Échec de l’actualisation APT. Tentative d’installation avec les index disponibles." >&2
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get -o DPkg::Lock::Timeout=60 \
        -y --no-remove --no-install-recommends --no-upgrade install unattended-upgrades needrestart
fi
systemctl enable --now apt-daily.timer apt-daily-upgrade.timer
