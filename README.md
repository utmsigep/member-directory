# Member Directory

[![Coding Standards](https://github.com/utmsigep/member-directory/actions/workflows/php-cs-fixer.yml/badge.svg)](https://github.com/utmsigep/member-directory/actions/workflows/php-cs-fixer.yml) [![CI Build and Test](https://github.com/utmsigep/member-directory/actions/workflows/ci.yml/badge.svg)](https://github.com/utmsigep/member-directory/actions/workflows/ci.yml)

Member Directory is a [Symfony](https://symfony.com/) project to manage membership records. It offers automated email service subscription management, donation tracking and integrated communication logging. A suite of user roles allow administrators to delegate tasks to other users.

![Screenshot](docs/screenshots/directory-collection.png)

### Background Worker

Member and donation imports are processed by a [Messenger](https://symfony.com/doc/current/messenger.html) worker using the Doctrine transport. Run it under systemd, e.g. `/etc/systemd/system/member-directory-worker.service`:

```ini
[Unit]
Description=Member Directory Messenger worker
After=network.target mysql.service

[Service]
User=www-data
WorkingDirectory=/var/www/member-directory
ExecStart=/usr/bin/php bin/console messenger:consume async --sleep=5 --time-limit=3600 --memory-limit=256M
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

After each deploy, run `php bin/console messenger:stop-workers` so systemd restarts the worker on the new code. Failed imports can be inspected with `php bin/console messenger:failed:show`.

### Learn More

- [Feature Highlights](https://utmsigep.github.io/member-directory)
- [Developer Quick Start](https://github.com/utmsigep/member-directory/wiki/Developer-Quick-Start)
