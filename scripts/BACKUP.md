# Резервное копирование E-Mediator

`scripts/backup.sh` раз в сутки делает одну зашифрованную копию:

| Что | Зачем |
|---|---|
| база MySQL (`database.sql`) | соглашения, стороны, подписи |
| `storage/app/private` | PDF договоров и соглашений (оригиналы и подписанные), зашифрованы `APP_KEY` |
| `storage/app/public` | публичные файлы и старые открытые PDF, ещё не перенесённые командой `documents:encrypt-files` |
| `.env` (в архиве — `env`) | `APP_KEY`: без него не расшифровать данные в базе и PDF |

Копия шифруется паролем (gpg, AES-256), проверяется (расшифровка + чтение архива),
хранится на сервере 7 дней и, если задано хранилище, отправляется наружу (30 дней).

> Копия только на этом же сервере не спасает от потери сервера. Задайте `RCLONE_REMOTE`.

## Установка (один раз, от root)

```bash
apt install -y gnupg rclone          # mysqldump, tar, flock уже есть

# 1. Пароль шифрования. Сохраните его ещё и в менеджере паролей —
#    без него копии не открыть
openssl rand -base64 32 > /root/.emediator-backup-pass
chmod 600 /root/.emediator-backup-pass
cat /root/.emediator-backup-pass     # → в менеджер паролей

# 2. Внешнее хранилище (S3, SFTP на другой сервер, Google Drive…) — мастер rclone,
#    имя хранилища, например, backup
rclone config

# 3. Настройки
cat > /etc/emediator-backup.conf <<'EOF'
APP_DIR=/var/www/emediator_back
RCLONE_REMOTE=backup:emediator-backups
# HEALTHCHECK_URL=https://hc-ping.com/<uuid>   # сообщить, если копии нет: MONITORING.md
EOF
chmod 600 /etc/emediator-backup.conf

# 4. Первый запуск вручную
bash /var/www/emediator_back/scripts/backup.sh

# 5. Каждую ночь в 03:30
echo '30 3 * * * root bash /var/www/emediator_back/scripts/backup.sh >> /var/log/emediator-backup.log 2>&1' \
  > /etc/cron.d/emediator-backup
```

Проверка, что копии идут: `tail /var/log/emediator-backup.log`, `ls -lh /var/backups/emediator`,
`rclone ls backup:emediator-backups`.

## Восстановление

```bash
# Копия с внешнего хранилища (если сервера больше нет)
rclone copy backup:emediator-backups/emediator-2026-12-11_0330.tar.gz.gpg .

# Расшифровать и распаковать во временную папку
mkdir restore && cd restore
gpg --decrypt emediator-2026-12-11_0330.tar.gz.gpg | tar -xzf -
#   (спросит пароль; или --batch --passphrase-file /root/.emediator-backup-pass)
cat backup-info.txt                  # дата копии и коммит бэкенда

# База (пустая база с тем же именем должна существовать)
mysql -u root -p emediator < database.sql

# Документы и .env
cp -a public/. /var/www/emediator_back/storage/app/public/
[ -d private ] && mkdir -p /var/www/emediator_back/storage/app/private \
    && cp -a private/. /var/www/emediator_back/storage/app/private/
cp env /var/www/emediator_back/.env            # APP_KEY — тот же, что был
chown -R www-data:www-data /var/www/emediator_back/storage /var/www/emediator_back/.env

cd /var/www/emediator_back
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan route:cache
```

**Проверяйте восстановление раз в несколько месяцев** — на локальной машине или
временной базе: копия, которую ни разу не восстанавливали, может не открыться.
