# Capstone Nexus — Release Security Checklist

Before distributing any release archive:

- [ ] `.env` is excluded (only `.env.example` with placeholder values is included).
- [ ] `.git/` directory and Git history are excluded.
- [ ] `storage/mail_log.txt` and all `storage/logs/*` files are excluded.
- [ ] `storage/protected-uploads/*` (student project documents/archives) are excluded.
- [ ] No database dumps (`*.dump`, `*.sql.gz`) or temporary files are included.
- [ ] Any credentials previously exposed in local/dev environments have been rotated.
- [ ] Package was generated using `scripts/package_release.sh`.

