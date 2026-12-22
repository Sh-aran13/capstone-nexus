# Capstone Nexus — Environment Configuration

Configure all secrets via `.env` (never commit `.env` to version control; use `.env.example` as template):

- `APP_ENV`: `development` or `production`
- `APP_URL`: Base URL (e.g. `https://capstone.university.edu`)
- `APP_ENCRYPTION_KEY`: 32+ byte random key for AES-256-GCM MFA secret encryption
- `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`: PostgreSQL 15+ connection
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_ENCRYPTION`: Mailer settings
- `UPLOAD_DIR`: Private upload directory outside web root (e.g. `/var/capstone-private/uploads`)
- `MAX_UPLOAD_SIZE_MB`: Maximum upload size in MB (default `15`)
- `TRUSTED_PROXIES`: Comma-separated list of trusted reverse-proxy IPs (empty by default)

