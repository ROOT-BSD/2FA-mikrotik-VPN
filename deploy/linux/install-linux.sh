#!/bin/sh
# VPN-GW: підключення сервера Linux до порталу по SSH (nftables). Портал: «Підключення» → «Інші VPN»,
# операційна система Linux.
#
# Що робить:
#   1. встановлює vpngw-ssh (/usr/local/libexec) і vpngw-fw (/usr/local/sbin);
#   2. створює обліковий запис для порталу (типово vpngw) з паролем;
#   3. sudo-правило /etc/sudoers.d/vpngw (лише vpngw-fw);
#   4. блок sshd: ForceCommand і вхід за паролем лише для цього облікового запису;
#   5. nftables: окрема таблиця inet vpngw (/etc/vpngw/vpngw.nft) з набором allowed — пакети на
#      відкриті порти, що не з адрес набору, відкидаються; служба vpngw-nft.service завантажує її під
#      час старту і разом з nftables.service;
#   6. cron (/etc/cron.d/vpngw): vpngw-ssh expire щохвилини і після перезавантаження;
#   7. перевіряє роботу і наприкінці показує пароль.
#
# Зміни у файлах, які вже існують (sshd_config), — між рядками "# >>> vpngw-portal" і
# "# <<< vpngw-portal", з копією <файл>.vpngw-bak.<дата>. Повторний запуск замінює блоки.
# Доступ із сервера порталу до цього сервера за IP (порт SSH) має бути відкритий за замовчуванням —
# скрипт його не налаштовує.
#
#   sh install-linux.sh                       (спитає пароль; Enter — згенерувати)
#   sh install-linux.sh --open 51820/udp,1194/tcp
#   sh install-linux.sh --uninstall
#
# Параметри:
#   --user NAME           обліковий запис для порталу (типово vpngw); те саме ім'я вводиться в панелі
#   --list NAME           список у панелі (типово vpngw)
#   --open PORTS          що відкривати після 2FA: 51820/udp,1194/tcp,… (типово — порти WireGuard)
#   --ext-if IF           зовнішній інтерфейс (типово — інтерфейс маршруту за замовчуванням)
#   --sshd-config FILE    типово /etc/ssh/sshd_config
#   --pubkey-file FILE    додатково: відкрита частина «Ключа SSH» з налаштувань порталу
#   --uninstall           прибрати все, крім облікового запису і каталогу стану
#   Пароль: запит з термінала (двічі; мінімум 12 символів; Enter — згенерувати) або VPNGW_PASSWORD.

set -eu
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
umask 022

SRC_DIR=$(cd "$(dirname "$0")" && pwd)
TS=$(date +%Y%m%d-%H%M%S)
MB='# >>> vpngw-portal'
ME='# <<< vpngw-portal'

LIBEXEC=/usr/local/libexec/vpngw-ssh
HELPER=/usr/local/sbin/vpngw-fw
ETC=/etc/vpngw
NFT_FILE=$ETC/vpngw.nft
STATE=/var/lib/vpngw
SUDOERS=/etc/sudoers.d/vpngw
CRON=/etc/cron.d/vpngw
UNIT=/etc/systemd/system/vpngw-nft.service

USER_BASE=vpngw LIST=vpngw OPEN= EXT_IF= SSHD_CONFIG=/etc/ssh/sshd_config PUBKEY_FILE= PUBKEY= PASS= UNINSTALL=0

info() { printf '\033[32m[OK]\033[0m %s\n' "$*"; }
note() { printf '\033[33m[!!]\033[0m %s\n' "$*"; }
die()  { printf '\033[31m[ПОМИЛКА]\033[0m %s\n' "$*" >&2; exit 1; }

while [ $# -gt 0 ]; do
    case "$1" in
    --user)        USER_BASE=${2:?}; shift 2 ;;
    --list)        LIST=${2:?}; shift 2 ;;
    --open)        OPEN=${2:?}; shift 2 ;;
    --ext-if)      EXT_IF=${2:?}; shift 2 ;;
    --sshd-config) SSHD_CONFIG=${2:?}; shift 2 ;;
    --pubkey-file) PUBKEY_FILE=${2:?}; shift 2 ;;
    --uninstall)   UNINSTALL=1; shift ;;
    -h|--help)     sed -n '2,34p' "$0"; exit 0 ;;
    *)             die "невідомий параметр: $1 (див. --help)" ;;
    esac
done

[ "$(uname -s)" = Linux ] || die "скрипт лише для Linux (для FreeBSD — deploy/freebsd/install-freebsd.sh)"
[ "$(id -u)" -eq 0 ] || die "запустіть від root"
echo "$USER_BASE" | grep -Eqx '[a-z_][a-z0-9_.-]{0,30}' || die "--user: латиниця в нижньому регістрі, цифри, _ . -"
echo "$LIST" | grep -Eqx '[A-Za-z0-9_.-]{1,64}' || die "--list: латиниця, цифри, _ . - (до 64)"
ACCT=$USER_BASE

backup() { [ -f "$1" ] && [ ! -f "$1.vpngw-bak.$TS" ] && cp -p "$1" "$1.vpngw-bak.$TS"; return 0; }
strip_block() {
    [ -f "$1" ] || return 0
    grep -qF "$MB" "$1" || return 0
    backup "$1"
    awk -v b="$MB" -v e="$ME" '$0==b{s=1;next} $0==e{s=0;next} !s' "$1" > "$1.vpngw-new"
    cat "$1.vpngw-new" > "$1" && rm -f "$1.vpngw-new"
}
append_block() { backup "$1"; { echo "$MB"; cat "$2"; echo "$ME"; } >> "$1"; }
sshd_reload() { systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || service ssh reload 2>/dev/null || service sshd reload; }

TMP=$(mktemp -d /tmp/vpngw.XXXXXX)
trap 'stty echo 2>/dev/null || true; rm -rf "$TMP"' EXIT

if [ "$UNINSTALL" -eq 1 ]; then
    strip_block "$SSHD_CONFIG"
    sshd -t -f "$SSHD_CONFIG" 2>/dev/null && sshd_reload >/dev/null 2>&1 || true
    if [ -f "$UNIT" ]; then
        systemctl disable --now vpngw-nft.service >/dev/null 2>&1 || true
        rm -f "$UNIT"; systemctl daemon-reload
    fi
    nft delete table inet vpngw 2>/dev/null || true
    rm -f "$CRON" "$SUDOERS" "$LIBEXEC" "$HELPER" "$NFT_FILE"
    rmdir "$ETC" 2>/dev/null || true
    info "sshd, nftables (таблиця inet vpngw), cron, sudo і скрипти прибрано"
    note "обліковий запис $ACCT і $STATE залишено; видалити: userdel -r $ACCT; rm -rf $STATE"
    note "у панелі порталу видаліть цей сервер («Підключення» → «Інші VPN»)"
    exit 0
fi

# ---- перевірки ---------------------------------------------------------------------------------

for c in nft sshd sudo flock systemctl openssl; do
    command -v $c >/dev/null 2>&1 || die "немає команди $c (встановіть: nftables, openssh-server, sudo, util-linux, systemd, openssl)"
done
[ -f "$SSHD_CONFIG" ] || die "немає $SSHD_CONFIG (--sshd-config)"
[ -f "$SRC_DIR/vpngw-ssh" ] && [ -f "$SRC_DIR/vpngw-fw" ] || die "поруч зі скриптом мають бути vpngw-ssh і vpngw-fw"

if [ -n "$PUBKEY_FILE" ]; then
    [ -f "$PUBKEY_FILE" ] || die "немає файлу $PUBKEY_FILE"
    PUBKEY=$(grep -Ev '^[[:space:]]*(#|$)' "$PUBKEY_FILE" | head -1)
    echo "$PUBKEY" | grep -Eq '^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)) [A-Za-z0-9+/=]+( .*)?$' \
        || die "ключ має бути відкритим ключем OpenSSH одним рядком"
fi

if [ -z "$EXT_IF" ]; then
    EXT_IF=$(ip route show default 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "dev") {print $(i + 1); exit}}')
    [ -n "$EXT_IF" ] || die "не вдалося визначити зовнішній інтерфейс — вкажіть --ext-if"
fi
ip link show "$EXT_IF" >/dev/null 2>&1 || die "інтерфейсу $EXT_IF немає"

SSH_PORT=$(sshd -T -f "$SSHD_CONFIG" -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null | awk '$1=="port"{print $2; exit}')
SSH_PORT=${SSH_PORT:-22}

if [ -z "$OPEN" ]; then   # порти WireGuard: конфігурації → працюючі інтерфейси
    for f in /etc/wireguard/*.conf; do
        [ -f "$f" ] || continue
        p=$(awk -F'[ \t]*=[ \t]*' 'tolower($1)~/^[ \t]*listenport$/ {print $2; exit}' "$f")
        [ -n "$p" ] && OPEN="$OPEN $p/udp"
    done
    if [ -z "$OPEN" ] && command -v wg >/dev/null 2>&1; then
        OPEN=$(wg show all listen-port 2>/dev/null | awk '{print $2 "/udp"}' | sort -u | tr '\n' ' ')
    fi
    [ -n "$OPEN" ] || die "порт WireGuard не знайдено (/etc/wireguard/*.conf) — вкажіть --open 51820/udp"
fi
OPEN=$(echo $OPEN | tr ',' ' ')
for o in $OPEN; do
    echo "$o" | grep -Eqx '[0-9]{1,5}/(udp|tcp)' || die "--open: формат 51820/udp,1194/tcp (отримано: $o)"
    [ "${o%/*}" = "$SSH_PORT" ] && [ "${o#*/}" = tcp ] && die "--open не може містити порт SSH ($SSH_PORT): портал втратить доступ"
done

read_password() {
    if [ -n "${VPNGW_PASSWORD:-}" ]; then
        PASS=$VPNGW_PASSWORD
    else
        [ -t 0 ] || die "пароль вводиться з термінала або через змінну VPNGW_PASSWORD"
        while :; do
            stty -echo
            printf 'Пароль для %s (мінімум 12 символів; Enter — згенерувати): ' "$ACCT"; read -r p1; printf '\n'
            if [ -z "$p1" ]; then
                stty echo
                PASS=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | cut -c1-20)
                [ ${#PASS} -eq 20 ] || die "не вдалося згенерувати пароль (openssl rand)"
                info "пароль згенеровано — його буде показано наприкінці"
                break
            fi
            printf 'Повторіть пароль: '; read -r p2; printf '\n'
            stty echo
            [ "$p1" = "$p2" ] || { note "паролі не збігаються"; continue; }
            [ ${#p1} -ge 12 ] || { note "пароль має містити щонайменше 12 символів"; continue; }
            PASS=$p1; break
        done
    fi
    [ ${#PASS} -ge 12 ] || die "пароль має містити щонайменше 12 символів"
    case "$PASS" in *:*) die "пароль не може містити двокрапку" ;; esac
}
read_password

echo "VPN-GW → Linux"
echo "  firewall          nftables (таблиця inet vpngw, $NFT_FILE)"
echo "  sshd              $SSHD_CONFIG, порт $SSH_PORT"
echo "  зовн. інтерфейс   $EXT_IF"
echo "  відкривати        $OPEN"
echo "  обліковий запис   $ACCT, список $LIST"
echo

# ---- 1. скрипти ---------------------------------------------------------------------------------

install -d -m 755 /usr/local/libexec /usr/local/sbin "$ETC"
sed -e "s/^LISTS=.*/LISTS=\"$LIST\"/" -e "s#^STATE=.*#STATE=$STATE#" "$SRC_DIR/vpngw-ssh" > "$TMP/vpngw-ssh"
sed -e "s/^FW=.*/FW=nft/" -e "s#^NFT_FILE=.*#NFT_FILE=$NFT_FILE#" "$SRC_DIR/vpngw-fw" > "$TMP/vpngw-fw"
install -o root -g root -m 755 "$TMP/vpngw-ssh" "$LIBEXEC"
install -o root -g root -m 755 "$TMP/vpngw-fw" "$HELPER"
info "скрипти: $LIBEXEC, $HELPER"

# ---- 2. обліковий запис і пароль --------------------------------------------------------------------

if id "$ACCT" >/dev/null 2>&1; then
    info "обліковий запис $ACCT уже є"
else
    useradd --system --create-home --home-dir "/home/$ACCT" --shell /bin/sh --comment "VPN-GW portal" "$ACCT" \
        || die "useradd $ACCT не вдався"
    info "створено обліковий запис $ACCT"
fi
printf '%s:%s\n' "$ACCT" "$PASS" | chpasswd || die "chpasswd не вдався"
info "пароль для $ACCT встановлено"
ACCT_GROUP=$(id -gn "$ACCT")
install -d -o "$ACCT" -g "$ACCT_GROUP" -m 700 "$STATE"

# ---- 3. sudo -------------------------------------------------------------------------------------

echo "$ACCT ALL=(root) NOPASSWD: $HELPER" > "$TMP/sudoers"
visudo -c -q -f "$TMP/sudoers" || die "visudo відхилив правило sudo"
install -d -m 750 /etc/sudoers.d
install -o root -g root -m 440 "$TMP/sudoers" "$SUDOERS"
grep -Eq '^[@#]includedir[[:space:]]+/etc/sudoers.d' /etc/sudoers \
    || note "у /etc/sudoers немає @includedir /etc/sudoers.d — додайте через visudo"
info "sudo: $SUDOERS"

# ---- 4. ключ (необов'язково) і sshd --------------------------------------------------------------

HOME_DIR=$(getent passwd "$ACCT" | cut -d: -f6)
if [ -n "$PUBKEY" ]; then
    install -d -o "$ACCT" -g "$ACCT_GROUP" -m 700 "$HOME_DIR/.ssh"
    echo "restrict,command=\"$LIBEXEC\" $PUBKEY" > "$TMP/ak"
    install -o "$ACCT" -g "$ACCT_GROUP" -m 600 "$TMP/ak" "$HOME_DIR/.ssh/authorized_keys"
    info "ключ порталу: $HOME_DIR/.ssh/authorized_keys"
fi

strip_block "$SSHD_CONFIG"
cat > "$TMP/sshd_match" <<EOF
Match User $ACCT
    ForceCommand $LIBEXEC
    PermitTTY no
    AllowTcpForwarding no
    AllowAgentForwarding no
    X11Forwarding no
    PermitTunnel no
    PasswordAuthentication yes
EOF
append_block "$SSHD_CONFIG" "$TMP/sshd_match"
if ! sshd -t -f "$SSHD_CONFIG"; then
    cp -p "$SSHD_CONFIG.vpngw-bak.$TS" "$SSHD_CONFIG"
    die "sshd -t не прийняв зміни — $SSHD_CONFIG відновлено з копії"
fi
sshd_reload >/dev/null
info "sshd: ForceCommand і вхід за паролем для $ACCT"
grep -Eqs "^[[:space:]]*(AllowUsers|AllowGroups)[[:space:]]" "$SSHD_CONFIG" /etc/ssh/sshd_config.d/*.conf \
    && note "у конфігурації sshd є AllowUsers / AllowGroups — додайте туди $ACCT"

# ---- 5. nftables ---------------------------------------------------------------------------------

{
    echo "# VPN-GW: адреси, підтверджені 2FA. Створено install-linux.sh; не редагуйте вручну."
    echo "# Набір allowed заповнює vpngw-fw; пакети на відкриті порти з інших адрес відкидаються."
    echo "table inet vpngw"
    echo "delete table inet vpngw"
    echo "table inet vpngw {"
    echo "    set allowed {"
    echo "        type ipv4_addr"
    echo "    }"
    echo "    chain input {"
    echo "        type filter hook input priority filter - 10; policy accept;"
    for o in $OPEN; do
        echo "        iifname \"$EXT_IF\" meta nfproto ipv4 ${o#*/} dport ${o%/*} ip saddr != @allowed counter drop"
        echo "        iifname \"$EXT_IF\" meta nfproto ipv6 ${o#*/} dport ${o%/*} counter drop"
    done
    echo "    }"
    echo "}"
} > "$TMP/vpngw.nft"
nft -c -f "$TMP/vpngw.nft" || die "nft не прийняв правила ($TMP/vpngw.nft)"
install -o root -g root -m 644 "$TMP/vpngw.nft" "$NFT_FILE"
cat > "$TMP/unit" <<EOF
[Unit]
Description=VPN-GW: nftables table inet vpngw (addresses confirmed by 2FA)
After=network-pre.target nftables.service
Wants=network-pre.target
PartOf=nftables.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f $NFT_FILE
ExecStartPost=-/bin/sh -c 'sleep 2; runuser -u $ACCT -- $LIBEXEC expire'
ExecStop=/usr/sbin/nft delete table inet vpngw

[Install]
WantedBy=multi-user.target nftables.service
EOF
[ -x /usr/sbin/nft ] || sed -i "s#/usr/sbin/nft#$(command -v nft)#g" "$TMP/unit"
install -o root -g root -m 644 "$TMP/unit" "$UNIT"
systemctl daemon-reload
systemctl enable vpngw-nft.service >/dev/null 2>&1
nft -f "$NFT_FILE"
systemctl start vpngw-nft.service >/dev/null 2>&1 || true
info "nftables: таблиця inet vpngw ($NFT_FILE), служба vpngw-nft.service"

# ---- 6. cron -------------------------------------------------------------------------------------

printf '# VPN-GW: прострочені адреси і відновлення набору nftables\n* * * * * %s %s expire\n@reboot %s sleep 30; %s expire\n' \
    "$ACCT" "$LIBEXEC" "$ACCT" "$LIBEXEC" > "$TMP/cron"
install -d -m 755 "$(dirname "$CRON")"
install -o root -g root -m 644 "$TMP/cron" "$CRON"
info "cron: $CRON"

# ---- 7. перевірка ----------------------------------------------------------------------------------

out=$(runuser -u "$ACCT" -- env SSH_ORIGINAL_COMMAND=":put [:tostr [/ip firewall address-list find list=\"$LIST\" address=\"192.0.2.1\"]]" "$LIBEXEC" 2>&1) || true
[ -z "$out" ] && info "vpngw-ssh відповідає як очікує портал" || die "vpngw-ssh: $out"
runuser -u "$ACCT" -- sudo -n "$HELPER" list >/dev/null 2>&1 && info "sudo vpngw-fw: OK" || die "sudo -n $HELPER list не працює від $ACCT"
runuser -u "$ACCT" -- "$LIBEXEC" expire || die "vpngw-ssh expire завершився з помилкою"

if sshd -T -f "$SSHD_CONFIG" -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null | grep -qi '^persourcepenalties'; then
    note "sshd тимчасово блокує адреси після невдалих спроб (PerSourcePenalties). Якщо портал отримає «Connection closed by server», додайте на початок $SSHD_CONFIG рядок «PerSourcePenaltyExemptList <IP сервера порталу>» і перезапустіть sshd"
fi
systemctl is-active --quiet fail2ban 2>/dev/null && note "fail2ban працює: додайте адресу сервера порталу до ignoreip, інакше після невдалих спроб портал буде заблоковано"

echo
echo "Відбитки ключів хоста (звірте з тим, що покаже панель):"
for k in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf "$k"; done
cat <<EOF

У панелі порталу: «Підключення» → «Інші VPN» → «+ Додати сервер»
  Адреса (IP / DNS)      $(ip -4 -o addr show dev "$EXT_IF" 2>/dev/null | awk '{print $4; exit}' | cut -d/ -f1) (або внутрішня адреса цього сервера, яку бачить портал)
  Операційна система     Linux
  Порт SSH               $SSH_PORT
  Користувач             $ACCT
  Пароль                 показано нижче
  Список адрес           $LIST
На сервері порталу додайте адресу цього сервера в define ROUTERS (/etc/nftables.conf).
Потім «Перевірити VPN сервер» на тій самій сторінці — має з'явитися «SSH-ключ маршрутизатора збережено».
Копії змінених файлів: *.vpngw-bak.$TS
EOF

line='=================================================================='
printf '\n\033[1;33m%s\033[0m\n' "$line"
printf '\033[1m  ПАРОЛЬ ОБЛІКОВОГО ЗАПИСУ ПОРТАЛУ  %s\033[0m\n\n' "$ACCT"
printf '      \033[1;32m%s\033[0m\n\n' "$PASS"
cat <<'IMPORTANT'
  ВАЖЛИВО:
  • Введіть цей пароль у панелі порталу: картка цього сервера → поле «Пароль».
    Без нього портал не підключиться до сервера, а користувачі не отримають доступ.
  • Збережіть пароль у сховищі паролів організації. Скрипт його ніде не зберігає
    і показати повторно не зможе — лише задати новий (повторний запуск скрипта).
  • Пароль дає змогу відкривати порти firewall цього сервера для будь-якої адреси:
    не пересилайте його поштою чи в месенджерах.
  • Після того як збережете пароль, очистіть екран термінала: clear
IMPORTANT
printf '\033[1;33m%s\033[0m\n' "$line"
