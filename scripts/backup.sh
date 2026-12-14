#!/usr/bin/env bash
#
# Резервная копия E-Mediator: база MySQL, PDF-документы (storage/app/private — зашифрованные,
# storage/app/public — старые открытые и публичные файлы) и .env.
#
# .env обязателен: в нём APP_KEY, которым зашифрованы данные в базе и PDF-документы.
# Без него восстановленные базу и документы не расшифровать.
#
# Копия шифруется паролем (gpg, AES-256) — в ней персональные данные сторон.
# Пароль храните ещё и вне сервера (менеджер паролей): если сервер пропадёт вместе
# с файлом пароля, копии без него бесполезны.
#
# Запуск от root (из cron): см. scripts/BACKUP.md
#
# Настройки — переменными окружения или в /etc/emediator-backup.conf:
#   APP_DIR           папка бэкенда                    (/var/www/emediator_back)
#   BACKUP_DIR        куда класть копии на сервере     (/var/backups/emediator)
#   PASS_FILE         файл с паролем шифрования        (/root/.emediator-backup-pass)
#   RCLONE_REMOTE     внешнее хранилище rclone, например «backup:emediator»;
#                     пусто — копии только на этом сервере (от потери сервера не спасает)
#   KEEP_LOCAL_DAYS   сколько дней хранить на сервере  (7)
#   KEEP_REMOTE_DAYS  сколько дней хранить снаружи     (30)
#   HEALTHCHECK_URL   необязательно: адрес, который открывается после успешной копии
#                     (например, healthchecks.io — пришлёт письмо, если копий нет)

set -Eeuo pipefail
umask 077

CONF_FILE="${CONF_FILE:-/etc/emediator-backup.conf}"
# shellcheck disable=SC1090
[ -f "$CONF_FILE" ] && . "$CONF_FILE"

APP_DIR="${APP_DIR:-/var/www/emediator_back}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/emediator}"
PASS_FILE="${PASS_FILE:-/root/.emediator-backup-pass}"
RCLONE_REMOTE="${RCLONE_REMOTE:-}"
KEEP_LOCAL_DAYS="${KEEP_LOCAL_DAYS:-7}"
KEEP_REMOTE_DAYS="${KEEP_REMOTE_DAYS:-30}"
HEALTHCHECK_URL="${HEALTHCHECK_URL:-}"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }
fail() { log "ОШИБКА: $*"; exit 1; }

trap 'log "ОШИБКА: команда завершилась с ошибкой (строка $LINENO)"' ERR

# Две копии одновременно не делаем (долгая выгрузка + следующий запуск cron)
exec 9>"/tmp/emediator-backup.lock"
flock -n 9 || fail "предыдущее резервное копирование ещё идёт"

for cmd in mysqldump gpg tar gzip flock; do
    command -v "$cmd" >/dev/null || fail "не найдена команда $cmd"
done

[ -f "$APP_DIR/.env" ] || fail "нет $APP_DIR/.env"
[ -d "$APP_DIR/storage/app/public" ] || fail "нет $APP_DIR/storage/app/public"
[ -s "$PASS_FILE" ] || fail "нет файла с паролем $PASS_FILE (см. scripts/BACKUP.md)"

# Значение из .env (без кавычек вокруг)
env_get() {
    grep -E "^$1=" "$APP_DIR/.env" | tail -n 1 | cut -d= -f2- \
        | sed -e 's/\r$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}

DB_HOST="$(env_get DB_HOST)"
DB_PORT="$(env_get DB_PORT)"
DB_DATABASE="$(env_get DB_DATABASE)"
DB_USERNAME="$(env_get DB_USERNAME)"
DB_PASSWORD="$(env_get DB_PASSWORD)"

[ -n "$DB_DATABASE" ] || fail "в .env не задан DB_DATABASE"

mkdir -p "$BACKUP_DIR"
STAMP="$(date '+%Y-%m-%d_%H%M')"
OUT="$BACKUP_DIR/emediator-$STAMP.tar.gz.gpg"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Пароль базы — в файле, а не в командной строке (её видно всем через ps)
DB_PASSWORD_ESCAPED="${DB_PASSWORD//\\/\\\\}"
DB_PASSWORD_ESCAPED="${DB_PASSWORD_ESCAPED//\"/\\\"}"
cat > "$WORK/my.cnf" <<EOF
[client]
host="${DB_HOST:-127.0.0.1}"
port=${DB_PORT:-3306}
user="$DB_USERNAME"
password="$DB_PASSWORD_ESCAPED"
EOF

log "Выгрузка базы $DB_DATABASE"
mkdir -p "$WORK/data"
# --single-transaction — согласованный снимок без блокировки таблиц (InnoDB)
mysqldump --defaults-extra-file="$WORK/my.cnf" \
    --single-transaction --quick --routines --triggers --no-tablespaces \
    --default-character-set=utf8mb4 \
    "$DB_DATABASE" > "$WORK/data/database.sql"

# Выгрузка, оборванная посередине, не заканчивается этой строкой
tail -n 1 "$WORK/data/database.sql" | grep -q "Dump completed" \
    || fail "выгрузка базы неполная"

cp "$APP_DIR/.env" "$WORK/data/env"
{
    echo "created_at=$(date -Iseconds)"
    echo "host=$(hostname)"
    echo "app_commit=$(git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo unknown)"
} > "$WORK/data/backup-info.txt"

log "Архив и шифрование"
# В архиве: database.sql, env, backup-info.txt, папки public и private (документы)
STORAGE_DIRS=(public)
[ -d "$APP_DIR/storage/app/private" ] && STORAGE_DIRS+=(private)
tar -czf - -C "$WORK/data" . -C "$APP_DIR/storage/app" "${STORAGE_DIRS[@]}" \
    | gpg --batch --yes --quiet --pinentry-mode loopback \
        --passphrase-file "$PASS_FILE" \
        --symmetric --cipher-algo AES256 \
        -o "$OUT.part"

# Проверка: копия расшифровывается и архив читается целиком
gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$PASS_FILE" \
    --decrypt "$OUT.part" | tar -tzf - > "$WORK/list.txt"
grep -q "database.sql" "$WORK/list.txt" || fail "в архиве нет базы"

mv "$OUT.part" "$OUT"
log "Готово: $OUT ($(du -h "$OUT" | cut -f1), файлов в архиве: $(wc -l < "$WORK/list.txt"))"

# Копия на другой сервер или в облако: без неё бэкап не переживёт потерю сервера
if [ -n "$RCLONE_REMOTE" ]; then
    command -v rclone >/dev/null || fail "задан RCLONE_REMOTE, но rclone не установлен"

    log "Отправка в $RCLONE_REMOTE"
    rclone copy "$OUT" "$RCLONE_REMOTE" --retries 5 --low-level-retries 10

    # Удаляем снаружи только свои старые копии
    rclone delete "$RCLONE_REMOTE" --min-age "${KEEP_REMOTE_DAYS}d" \
        --include "emediator-*.tar.gz.gpg"
else
    log "ВНИМАНИЕ: RCLONE_REMOTE не задан — копия только на этом сервере"
fi

# Старые копии на сервере
find "$BACKUP_DIR" -maxdepth 1 -name 'emediator-*.tar.gz.gpg' -mtime +"$KEEP_LOCAL_DAYS" -delete
find "$BACKUP_DIR" -maxdepth 1 -name 'emediator-*.part' -mtime +1 -delete

if [ -n "$HEALTHCHECK_URL" ]; then
    curl -fsS -m 10 --retry 3 "$HEALTHCHECK_URL" > /dev/null || log "не удалось отметиться в $HEALTHCHECK_URL"
fi

log "Резервное копирование завершено"
