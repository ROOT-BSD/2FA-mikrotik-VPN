#!/bin/sh
# VPN-GW: підключення сервера FreeBSD до порталу по SSH (ipfw або pf).
#
# Шляхи до конфігурацій і firewall береться з /etc/rc.conf (через sysrc, тобто з урахуванням
# rc.conf.local і rc_conf_files):
#   pf_enable / pf_rules                 → pf і файл правил (типово /etc/pf.conf)
#   firewall_enable / firewall_coscripts → ipfw; правила порталу ставляться окремим coscript-ом,
#                                          ваш firewall_script / firewall_type не змінюється
#   sshd_enable / sshd_flags (-f …)      → конфігурація sshd (типово /etc/ssh/sshd_config)
#   wireguard_interfaces                 → порт WireGuard з /usr/local/etc/wireguard/<if>.conf
#   sshguard_enable, blacklistd_enable   → попередження про винятки для адреси порталу
#
# Усі зміни у файлах — між рядками "# >>> vpngw-portal" і "# <<< vpngw-portal"; перед зміною
# робиться копія <файл>.vpngw-bak.<дата>. Повторний запуск замінює ці блоки (ідемпотентний).
#
#   sh install-freebsd.sh                       (спитає пароль для облікового запису порталу)
#   sh install-freebsd.sh --open 51820/udp,1194/tcp
#   sh install-freebsd.sh --uninstall
#
# Параметри:
#   --pubkey-file FILE    додатково: відкрита частина «Ключа SSH» з налаштувань порталу (MT_SSH_KEY)
#   --pubkey 'ssh-…'      те саме одним рядком
#   Пароль облікового запису запитується з термінала (двічі, не відображається; мінімум 12 символів;
#   Enter — згенерувати) або береться зі змінної VPNGW_PASSWORD. Наприкінці скрипт показує пароль:
#   його вводять у панелі в полі «Пароль». Скрипт пароль ніде не зберігає.
#   --user NAME           обліковий запис для порталу (типово vpngw); те саме ім'я вводиться в панелі
#   --list NAME           address-list у панелі (типово vpngw)
#   --open PORTS          що відкривати після 2FA: 51820/udp,1194/udp,… (типово — порти WireGuard)
#   --ext-if IF           зовнішній інтерфейс (типово — інтерфейс маршруту за замовчуванням)
#   --fw ipfw|pf          якщо в rc.conf увімкнено обидва
#   --ipfw-rule N         перший номер правила ipfw (типово 50), --ipfw-set N — набір (типово 7)
#   --uninstall           прибрати все, крім облікового запису і каталогу стану

set -eu
PATH=/bin:/sbin:/usr/bin:/usr/sbin:/usr/local/bin:/usr/local/sbin
umask 022

SRC_DIR=$(cd "$(dirname "$0")" && pwd)
TS=$(date +%Y%m%d-%H%M%S)
MB='# >>> vpngw-portal'
ME='# <<< vpngw-portal'

LIBEXEC=/usr/local/libexec/vpngw-ssh
HELPER=/usr/local/sbin/vpngw-fw
ETC=/usr/local/etc/vpngw
STATE=/var/db/vpngw
SUDOERS=/usr/local/etc/sudoers.d/vpngw
COSCRIPT=$ETC/ipfw.rules

PUBKEY= PASS= PUBKEY_FILE= USER_BASE=vpngw LIST=vpngw OPEN= EXT_IF= FW=
IPFW_RULE=50 IPFW_SET=7 UNINSTALL=0

info() { printf '\033[32m[OK]\033[0m %s\n' "$*"; }
note() { printf '\033[33m[!!]\033[0m %s\n' "$*"; }
die()  { printf '\033[31m[ПОМИЛКА]\033[0m %s\n' "$*" >&2; exit 1; }

while [ $# -gt 0 ]; do
    case "$1" in
    --pubkey)      PUBKEY=${2:?}; shift 2 ;;
    --pubkey-file) PUBKEY_FILE=${2:?}; shift 2 ;;
    --user)        USER_BASE=${2:?}; shift 2 ;;
    --list)        LIST=${2:?}; shift 2 ;;
    --open)        OPEN=${2:?}; shift 2 ;;
    --ext-if)      EXT_IF=${2:?}; shift 2 ;;
    --fw)          FW=${2:?}; shift 2 ;;
    --ipfw-rule)   IPFW_RULE=${2:?}; shift 2 ;;
    --ipfw-set)    IPFW_SET=${2:?}; shift 2 ;;
    --uninstall)   UNINSTALL=1; shift ;;
    -h|--help)     sed -n '2,32p' "$0"; exit 0 ;;
    *)             die "невідомий параметр: $1 (див. --help)" ;;
    esac
done

[ "$(uname -s)" = FreeBSD ] || die "скрипт лише для FreeBSD"
[ "$(id -u)" -eq 0 ] || die "запустіть від root"

valid_ip() {
    echo "$1" | grep -Eqx '((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])'
}
echo "$USER_BASE" | grep -Eqx '[a-z_][a-z0-9_.-]{0,26}' || die "--user: латиниця в нижньому регістрі, цифри, _ . - (до 27)"
echo "$LIST" | grep -Eqx '[A-Za-z0-9_.-]{1,64}' || die "--list: латиниця, цифри, _ . - (до 64)"
echo "$IPFW_RULE$IPFW_SET" | grep -Eqx '[0-9]+' || die "--ipfw-rule / --ipfw-set: числа"
ACCT="$USER_BASE"               # 1.3.0: для «Інші VPN» портал входить з ім’ям як є (без «+cet»)
HOME_DIR=/home/$USER_BASE

# ---- читання /etc/rc.conf ----------------------------------------------------------------------

rc() { sysrc -n "$1" 2>/dev/null || true; }
yes_() { case "$(rc "$1")" in [Yy][Ee][Ss]|[Tt][Rr][Uu][Ee]|[Oo][Nn]|1) return 0 ;; esac; return 1; }

PF_RULES=$(rc pf_rules); PF_RULES=${PF_RULES:-/etc/pf.conf}

SSHD_CONFIG=/etc/ssh/sshd_config
# shellcheck disable=SC2086
set -- $(rc sshd_flags)
while [ $# -gt 0 ]; do
    case "$1" in
    -f)  SSHD_CONFIG=${2:-$SSHD_CONFIG}; [ $# -ge 2 ] && shift; shift ;;
    -f*) SSHD_CONFIG=${1#-f}; shift ;;
    *)   shift ;;
    esac
done

if [ -z "$FW" ] && [ "$UNINSTALL" -eq 0 ]; then
    pf=0; ipfw=0
    yes_ pf_enable && pf=1
    yes_ firewall_enable && ipfw=1
    case "$pf$ipfw" in
    10) FW=pf ;;
    01) FW=ipfw ;;
    11) die "у rc.conf увімкнено і pf, і ipfw — вкажіть --fw pf або --fw ipfw" ;;
    *)  die "у rc.conf не ввімкнено ні pf_enable, ні firewall_enable" ;;
    esac
fi
case "${FW:-none}" in pf|ipfw|none) ;; *) die "--fw: ipfw або pf" ;; esac

# ---- допоміжні функції для файлів ----------------------------------------------------------------

backup() { [ -f "$1" ] && [ ! -f "$1.vpngw-bak.$TS" ] && cp -p "$1" "$1.vpngw-bak.$TS"; return 0; }

strip_block() {   # прибрати блок vpngw-portal з файлу (на місці)
    [ -f "$1" ] || return 0
    grep -qF "$MB" "$1" || return 0
    backup "$1"
    awk -v b="$MB" -v e="$ME" '$0==b{s=1;next} $0==e{s=0;next} !s' "$1" > "$1.vpngw-new"
    cat "$1.vpngw-new" > "$1" && rm -f "$1.vpngw-new"
}

insert_top() {    # вставити блок ($2 — файл з рядками) на початок файлу $1
    backup "$1"
    { echo "$MB"; cat "$2"; echo "$ME"; cat "$1"; } > "$1.vpngw-new"
    cat "$1.vpngw-new" > "$1" && rm -f "$1.vpngw-new"
}

append_block() {
    backup "$1"
    { echo "$MB"; cat "$2"; echo "$ME"; } >> "$1"
}

insert_before_filter() {   # pf.conf: перед першим правилом фільтрації, інакше в кінець
    backup "$1"
    awk -v b="$MB" -v e="$ME" -v f="$2" '
        function blk(  l) { print b; while ((getline l < f) > 0) print l; close(f); print e }
        !done && $0 ~ /^[ \t]*(pass|block|match|antispoof|anchor)([ \t]|$)/ { blk(); done=1 }
        { print }
        END { if (!done) blk() }' "$1" > "$1.vpngw-new"
    cat "$1.vpngw-new" > "$1" && rm -f "$1.vpngw-new"
}

TMP=$(mktemp -d /tmp/vpngw.XXXXXX)
trap 'stty echo 2>/dev/null || true; rm -rf "$TMP"' EXIT

# ---- видалення ------------------------------------------------------------------------------------

uninstall() {
    strip_block "$SSHD_CONFIG"
    if sshd -t -f "$SSHD_CONFIG" 2>/dev/null; then service sshd reload >/dev/null 2>&1 || true; fi
    info "sshd: блок vpngw-portal прибрано ($SSHD_CONFIG)"
    strip_block /etc/hosts.allow
    strip_block /etc/crontab
    if [ -f "$PF_RULES" ] && grep -qF "$MB" "$PF_RULES"; then
        strip_block "$PF_RULES"
        if pfctl -s info 2>/dev/null | grep -q 'Status: Enabled' && pfctl -nf "$PF_RULES"; then
            pfctl -f "$PF_RULES" && pfctl -q -t vpngw -T kill 2>/dev/null || true
        fi
        info "pf: правила прибрано ($PF_RULES)"
    fi
    cos=$(rc firewall_coscripts)
    case " $cos " in *" $COSCRIPT "*)
        new=$(echo "$cos" | tr ' ' '\n' | grep -vxF "$COSCRIPT" | tr '\n' ' ' | sed 's/ *$//')
        sysrc firewall_coscripts="$new" >/dev/null
        info "ipfw: $COSCRIPT прибрано з firewall_coscripts" ;;
    esac
    if kldstat -q -m ipfw; then
        ipfw -q delete set "$IPFW_SET" 2>/dev/null || true
        ipfw -q table vpngw destroy 2>/dev/null || true
    fi
    rm -f "$SUDOERS" "$LIBEXEC" "$HELPER" "$COSCRIPT"
    rmdir "$ETC" 2>/dev/null || true
    info "скрипти і sudoers видалено"
    note "обліковий запис $ACCT і $STATE залишено; видалити: rmuser '$ACCT'; rm -rf $STATE"
    note "у панелі порталу видаліть цей сервер зі списку маршрутизаторів"
}

if [ "$UNINSTALL" -eq 1 ]; then uninstall; exit 0; fi

# ---- перевірка параметрів встановлення -------------------------------------------------------------

yes_ sshd_enable || die "sshd вимкнено в rc.conf (sshd_enable)"
[ -f "$SSHD_CONFIG" ] || die "немає $SSHD_CONFIG (sshd_flags у rc.conf)"
[ -f "$SRC_DIR/vpngw-ssh" ] && [ -f "$SRC_DIR/vpngw-fw" ] || die "поруч зі скриптом мають бути vpngw-ssh і vpngw-fw"

if [ -n "$PUBKEY_FILE" ]; then
    [ -f "$PUBKEY_FILE" ] || die "немає файлу $PUBKEY_FILE"
    PUBKEY=$(grep -Ev '^[[:space:]]*(#|$)' "$PUBKEY_FILE" | head -1)
fi
if [ -n "$PUBKEY" ]; then
    echo "$PUBKEY" | grep -Eq '^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)) [A-Za-z0-9+/=]+( .*)?$' \
        || die "ключ має бути відкритим ключем OpenSSH одним рядком (ssh-ed25519 AAAA… / ssh-rsa AAAA…)"
    echo "$PUBKEY" > "$TMP/key.pub"
    ssh-keygen -lf "$TMP/key.pub" >/dev/null 2>&1 || die "ssh-keygen не розпізнав ключ"
fi

if [ -z "$EXT_IF" ]; then
    EXT_IF=$(route -n get default 2>/dev/null | awk '/interface:/ {print $2}')
    [ -n "$EXT_IF" ] || die "не вдалося визначити зовнішній інтерфейс — вкажіть --ext-if"
fi
ifconfig "$EXT_IF" >/dev/null 2>&1 || die "інтерфейсу $EXT_IF немає"

SSH_PORT=$(sshd -T -f "$SSHD_CONFIG" -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null | awk '$1=="port"{print $2; exit}')
SSH_PORT=${SSH_PORT:-22}

if [ -z "$OPEN" ]; then   # порти WireGuard: rc.conf → конфігурації → працюючі інтерфейси
    for ifc in $(rc wireguard_interfaces); do
        f=/usr/local/etc/wireguard/$ifc.conf
        [ -f "$f" ] && p=$(awk -F'[ \t]*=[ \t]*' 'tolower($1)~/^[ \t]*listenport$/ {print $2; exit}' "$f") \
            && [ -n "$p" ] && OPEN="$OPEN $p/udp"
    done
    if [ -z "$OPEN" ] && command -v wg >/dev/null 2>&1; then
        OPEN=$(wg show all listen-port 2>/dev/null | awk '{print $2 "/udp"}' | sort -u | tr '\n' ' ')
    fi
    [ -n "$OPEN" ] || die "порт WireGuard не знайдено (wireguard_interfaces у rc.conf) — вкажіть --open 51820/udp"
fi
OPEN=$(echo $OPEN | tr ',' ' ')
for o in $OPEN; do
    echo "$o" | grep -Eqx '[0-9]{1,5}/(udp|tcp)' || die "--open: формат 51820/udp,1194/tcp (отримано: $o)"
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

echo "VPN-GW → FreeBSD"
echo "  firewall          $FW$( [ "$FW" = pf ] && echo " ($PF_RULES)")"
echo "  sshd              $SSHD_CONFIG, порт $SSH_PORT"
echo "  зовн. інтерфейс   $EXT_IF"
echo "  відкривати        $OPEN"
echo "  обліковий запис   $ACCT (у панелі: $USER_BASE), список $LIST"
echo

# ---- 1. скрипти ---------------------------------------------------------------------------------

install -d -o root -g wheel -m 755 "$ETC"
sed -e "s/^LISTS=.*/LISTS=\"$LIST\"/" "$SRC_DIR/vpngw-ssh" > "$TMP/vpngw-ssh"
sed -e "s/^FW=.*/FW=$FW/" "$SRC_DIR/vpngw-fw" > "$TMP/vpngw-fw"
install -o root -g wheel -m 755 "$TMP/vpngw-ssh" "$LIBEXEC"
install -o root -g wheel -m 755 "$TMP/vpngw-fw" "$HELPER"
info "скрипти: $LIBEXEC, $HELPER (FW=$FW)"

# ---- 2. обліковий запис -------------------------------------------------------------------------

if id "$ACCT" >/dev/null 2>&1; then
    info "обліковий запис $ACCT уже є"
else
    pw useradd -n "$ACCT" -d "$HOME_DIR" -m -s /bin/sh -c "VPN-GW portal" || die "pw useradd $ACCT не вдався"
    info "створено обліковий запис $ACCT"
fi
# пароль — хеш SHA-512 у master.passwd (без передачі пароля в аргументах команд)
HASH=$(printf '%s' "$PASS" | openssl passwd -6 -stdin) || die "openssl passwd не спрацював"
case "$HASH" in '$6$'*) ;; *) die "не вдалося отримати хеш пароля" ;; esac
backup /etc/master.passwd
awk -F: -v OFS=: -v a="$ACCT" -v h="$HASH" '$1==a {$2=h} {print}' /etc/master.passwd > "$TMP/master.passwd"
awk -F: -v a="$ACCT" -v h="$HASH" '$1==a && $2==h {f=1} END {exit !f}' "$TMP/master.passwd" \
    || die "не вдалося записати пароль у master.passwd"
install -o root -g wheel -m 600 "$TMP/master.passwd" /etc/master.passwd
pwd_mkdb -p /etc/master.passwd
id "$ACCT" >/dev/null 2>&1 || die "не вдалося створити $ACCT"
info "пароль для $ACCT встановлено"
ACCT_UID=$(id -u "$ACCT")
ACCT_GROUP=$(id -gn "$ACCT")
install -d -o "$ACCT_UID" -g "$ACCT_GROUP" -m 700 "$STATE"

# ---- 3. sudo -------------------------------------------------------------------------------------

if [ ! -x /usr/local/bin/sudo ]; then
    pkg install -y sudo >/dev/null || die "не вдалося встановити sudo (pkg install sudo)"
fi
install -d -m 755 /usr/local/etc/sudoers.d
# UID замість імені: «+» на початку імені в sudoers означає netgroup
echo "#$ACCT_UID ALL=(root) NOPASSWD: $HELPER" > "$TMP/sudoers"
visudo -c -q -f "$TMP/sudoers" || die "visudo відхилив правило sudo"
install -o root -g wheel -m 440 "$TMP/sudoers" "$SUDOERS"
grep -Eq '^[@#]includedir[[:space:]]+/usr/local/etc/sudoers.d' /usr/local/etc/sudoers \
    || note "у /usr/local/etc/sudoers немає @includedir /usr/local/etc/sudoers.d — додайте через visudo"
info "sudo: $SUDOERS"

# ---- 4. ключ порталу --------------------------------------------------------------------------------

install -d -o "$ACCT_UID" -g "$ACCT_GROUP" -m 700 "$HOME_DIR/.ssh"
if [ -n "$PUBKEY" ]; then
    echo "restrict,command=\"$LIBEXEC\" $PUBKEY" > "$TMP/ak"
    install -o "$ACCT_UID" -g "$ACCT_GROUP" -m 600 "$TMP/ak" "$HOME_DIR/.ssh/authorized_keys"
    info "ключ порталу: $HOME_DIR/.ssh/authorized_keys ($(ssh-keygen -lf "$TMP/key.pub" | awk '{print $2}'))"
fi

# ---- 5. sshd -------------------------------------------------------------------------------------

strip_block "$SSHD_CONFIG"
{
    echo "Match User $ACCT"
    echo "    ForceCommand $LIBEXEC"
    echo "    PermitTTY no"
    echo "    AllowTcpForwarding no"
    echo "    AllowAgentForwarding no"
    echo "    X11Forwarding no"
    echo "    PermitTunnel no"
    echo "    PasswordAuthentication yes"
} > "$TMP/sshd_match"
append_block "$SSHD_CONFIG" "$TMP/sshd_match"
if ! sshd -t -f "$SSHD_CONFIG"; then
    cp -p "$SSHD_CONFIG.vpngw-bak.$TS" "$SSHD_CONFIG"
    die "sshd -t не прийняв зміни — $SSHD_CONFIG відновлено з копії"
fi
service sshd reload >/dev/null
info "sshd: ForceCommand і вхід за паролем для $ACCT"

strip_block /etc/hosts.allow   # залишок версії 1.2.1

# ---- 6. firewall ---------------------------------------------------------------------------------

if [ "$FW" = pf ]; then
    [ -f "$PF_RULES" ] || die "немає $PF_RULES (pf_rules у rc.conf)"
    strip_block "$PF_RULES"
    {
        echo "table <vpngw> persist"
        for o in $OPEN; do echo "pass in quick on $EXT_IF proto ${o#*/} from <vpngw> to ($EXT_IF) port ${o%/*}"; done
        for o in $OPEN; do echo "block in log quick on $EXT_IF proto ${o#*/} to ($EXT_IF) port ${o%/*}"; done
    } > "$TMP/pf"
    insert_before_filter "$PF_RULES" "$TMP/pf"
    if ! pfctl -nf "$PF_RULES"; then
        cp -p "$PF_RULES.vpngw-bak.$TS" "$PF_RULES"
        die "pfctl не прийняв правила — $PF_RULES відновлено з копії"
    fi
    if pfctl -s info 2>/dev/null | grep -q 'Status: Enabled'; then
        pfctl -f "$PF_RULES"
    else
        note "pf не запущено: правила застосуються після service pf start"
    fi
    info "pf: правила додано в $PF_RULES"
else
    strip_block "$PF_RULES"      # на випадок переходу з pf
    n=$((IPFW_RULE - 1))
    {
        echo "#!/bin/sh"
        echo "# VPN-GW: правила для адрес, підтверджених 2FA. Створено install-freebsd.sh; запускається"
        echo "# з firewall_coscripts після ваших правил. Набір $IPFW_SET належить лише VPN-GW."
        echo "case \"\${1:-start}\" in *stop|status) exit 0 ;; esac   # rc.d/ipfw викликає з quietstart"
        echo "ipfw -q table vpngw create type addr 2>/dev/null || true"
        echo "ipfw -q delete set $IPFW_SET 2>/dev/null || true"
        for o in $OPEN; do
            n=$((n + 1)); echo "ipfw -q add $n set $IPFW_SET allow ${o#*/} from \"table(vpngw)\" to me ${o%/*} in via $EXT_IF"
        done
        for o in $OPEN; do
            n=$((n + 1)); echo "ipfw -q add $n set $IPFW_SET deny log ${o#*/} from any to me ${o%/*} in via $EXT_IF"
        done
    } > "$TMP/ipfw"
    install -o root -g wheel -m 755 "$TMP/ipfw" "$COSCRIPT"
    cos=$(rc firewall_coscripts)
    case " $cos " in *" $COSCRIPT "*) ;; *) sysrc firewall_coscripts="${cos:+$cos }$COSCRIPT" >/dev/null ;; esac
    if kldstat -q -m ipfw; then
        "$COSCRIPT" start
        first=$(ipfw list | awk '$2=="check-state" {print $1; exit}')
        if [ -n "$first" ] && [ "$first" -lt "$IPFW_RULE" ]; then
            note "check-state стоїть під номером $first, раніше за правила VPN-GW ($IPFW_RULE…): «Відключити» спрацює лише після закінчення стану — візьміть --ipfw-rule менший за $first"
        fi
    else
        note "ipfw не завантажено: правила застосуються після service ipfw start"
    fi
    info "ipfw: правила $IPFW_RULE…$n (набір $IPFW_SET), $COSCRIPT у firewall_coscripts"
fi

# ---- 7. cron ---------------------------------------------------------------------------------------

strip_block /etc/crontab
printf '*\t*\t*\t*\t*\t%s\t%s expire\n@reboot\t\t\t%s\tsleep 30; %s expire\n' "$ACCT" "$LIBEXEC" "$ACCT" "$LIBEXEC" > "$TMP/cron"
append_block /etc/crontab "$TMP/cron"
info "cron: $LIBEXEC expire щохвилини і після перезавантаження"

# ---- 8. перевірка ----------------------------------------------------------------------------------

out=$(su -m "$ACCT" -c "SSH_ORIGINAL_COMMAND=':put [:tostr [/ip firewall address-list find list=\"$LIST\" address=\"192.0.2.1\"]]' $LIBEXEC" 2>&1) || true
[ -z "$out" ] && info "vpngw-ssh відповідає як очікує портал" || die "vpngw-ssh: $out"
su -m "$ACCT" -c "/usr/local/bin/sudo -n $HELPER list" >/dev/null 2>&1 && info "sudo vpngw-fw: OK" || die "sudo -n $HELPER list не працює від $ACCT"
su -m "$ACCT" -c "$LIBEXEC expire" || die "vpngw-ssh expire завершився з помилкою"

for v in sshguard_enable blacklistd_enable blocklistd_enable; do
    yes_ $v && note "${v%_enable} увімкнено: додайте адресу сервера порталу до його винятків, інакше після невдалих спроб портал буде заблоковано"
done

if sshd -T -f "$SSHD_CONFIG" -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null | grep -qi '^persourcepenalties'; then
    note "sshd тимчасово блокує адреси після невдалих спроб (PerSourcePenalties). Якщо портал отримає «Connection closed by server», додайте на початок $SSHD_CONFIG рядок «PerSourcePenaltyExemptList <IP сервера порталу>» і виконайте service sshd reload"
fi

echo
echo "Відбитки ключів хоста (звірте з тим, що покаже панель):"
for k in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf "$k"; done
cat <<EOF

У панелі порталу: «Підключення» → «Інші VPN» → «+ Додати сервер»
  Адреса (IP / DNS)      $(ifconfig "$EXT_IF" inet 2>/dev/null | awk '/inet / {print $2; exit}') (або внутрішня адреса цього сервера, яку бачить портал)
  Операційна система     FreeBSD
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
