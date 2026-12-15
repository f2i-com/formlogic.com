# Install FormLogic with a public document root

Use this layout for a packaged site on one domain. Only `public/` is the document root.
The app still calls `/api/…` on that domain. Apache sends those requests to one PHP file.

```text
/srv/formlogic/
├── apache-formlogic.conf       generated template, outside both trees
├── api/
│   ├── public/index.php        only backend entry point Apache can execute
│   ├── .env                    local settings and secrets
│   ├── storage/  logs/         persistent data and logs
│   ├── bin/  src/  vendor/     commands, application and dependencies
│   └── VERSION  manifest.json  installed version and release inventory
└── public/
    ├── index.html  assets/     browser app and static files
    ├── .well-known/            domain verification files
    ├── extensions/             optional packs installed by the operator
    └── install.php             temporary, only with --wizard
```

## Prepare a fresh site

1. Obtain the built `formlogic-<version>.zip` from the [official releases](https://github.com/f2i-com/formlogic.com/releases). Compare its SHA-256 with the release asset digest before running anything from it. Use a release that contains `api/bin/install-public.php`. The source download and older ZIPs such as 0.1.53 lack this command.
2. Extract into a private temporary directory outside all served sites. Keep dotfiles. Use PHP 8.2+ and MySQL 8. See `INSTALL.txt` in the ZIP for the required PHP extensions.
3. From the extracted directory, choose a **new** destination under an existing parent. Replace `/srv/formlogic` in these examples with your own site path.

```sh
php api/bin/install-public.php /srv/formlogic --wizard
```

The command checks the release inventory and file hashes, prepares a sibling staging directory and publishes the complete tree. It refuses an existing destination or an extracted release containing `api/.env`. Run `php api/bin/install-public.php --check` to validate the extracted files without creating a site. These checks detect damaged files. They cannot authenticate the ZIP itself.

For a manual installation, omit `--wizard` and follow *Manual install* in `INSTALL.txt` from the site directory. Set production values in `api/.env`, including `APP_URL`, database credentials and unique secrets. Run `php api/bin/upgrade.php` to initialize the schema. The standard layout is detected automatically. An explicit `FORMLOGIC_WEB_ROOT` must be the absolute path to the directory containing the live `index.html`.

### Permissions

On Linux, Apache and PHP must be able to traverse the site directory and its parents. The installer uses mode 0750 for private directories and 0640 for private files. For example, if Apache and PHP both run as `www-data` and the deployment account owns the files, grant access from the site directory as follows.

```sh
cd /srv/formlogic
sudo chgrp www-data .
sudo chgrp -R www-data api public
sudo chown -R www-data:www-data api/storage api/logs
sudo chmod g+w api        # wizard needs to create api/.env
```

After wizard setup remove the temporary permission with `sudo chmod g-w api` if you update manually. If the wizard cannot delete itself, remove `public/install.php` as the deployment account. Keep the private configuration readable by the PHP account and restrict other access. Run scheduled jobs as the same account as PHP.

**Admin → Updates** needs write access to the application files in both trees. For that model, a dedicated site worker can own `api/` and `public/` (for example, `sudo chown -R www-data:www-data api public` on a single-site host). Leave the site parent and Apache configuration under operator control. Sites with read-only code can use the manual upgrade below. On Windows grant the equivalent read, traverse and modify permissions to the relevant service account.

## Configure Apache

Use Apache 2.4 with rewrite, alias, setenvif, env, headers, mime and dir enabled. The generated include sets the document root, denies access to the parent and maps only `/api/public/index.php` to the private entry point. It includes the UI, hosted runtime and ZIPP rules directly. Keep `AllowOverride None`. A symlink or a broad alias from `public/api` to the backend would defeat this separation.

1. Review `apache-formlogic.conf`. The default uses the Apache PHP 8 module. If using **PHP-FPM**, replace each `<IfModule php_module>` wrapper and its closing tag with the equivalent unguarded configuration for your PHP service. Keep each narrow `<Files>` scope and its `Require` rule. Replace each `SetHandler application/x-httpd-php` with your FPM handler, for example `SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost/"`, using the actual socket and enabling `proxy` and `proxy_fcgi`. Check that PHP can access the private path. Never enable a handler for arbitrary files in the public tree.
2. Copy the reviewed file into a directory writable only by the administrator. On Debian or Ubuntu, run these commands from the site directory.

```sh
sudo install -d -m 0755 /etc/apache2/formlogic
sudo install -o root -g root -m 0644 apache-formlogic.conf /etc/apache2/formlogic/site.conf
```

3. In the existing HTTPS virtual host, replace the old document root and conflicting routing directives with the following line. Use the same routing for any other domains serving this installation. Keep existing TLS and host settings.

```apache
Include /etc/apache2/formlogic/site.conf
```

4. For a remote first install, temporarily set `SetEnv INSTALL_TOKEN <long-random-secret>` in the virtual host and ensure PHP receives it. Restrict access to the setup page and protect URL logs. Test the configuration with `sudo apachectl configtest` and reload with `sudo systemctl reload apache2`. Open `https://your-domain/install.php?token=<secret>`. A direct visit on the server itself at `http://localhost/install.php` needs no token when none is configured.
5. Finish the wizard. It writes `api/.env`, including `FORMLOGIC_WEB_ROOT`, and prints scheduled commands. Delete `public/install.php`, remove the temporary wizard handler and token, then test and reload Apache again. Point cron and workers to `/srv/formlogic/api/bin/`.

## Update a site that already uses public/

With a layout-aware updater, open **Admin → Updates**, confirm both paths, and use **Download and verify** or upload the original ZIP if signed for your site. Keep the release archive intact. The updater separates the two trees during both installation and code rollback. It preserves `api/.env`, data, logs, installed extensions, domain challenges and locally edited routing files. Release metadata goes in `api/`. On the first supported update it can recognize and retire old inventory files left in `public/`. It never reinstalls the public wizard.

**The running updater controls the first upgrade.** For a manually separated installation on 0.1.53 or earlier, use the manual procedure below once. The older updater can copy the wizard and release files back into the document root. Keep any existing working server-managed routing. No Apache change is required solely to use the new updater.

### Manual upgrade or move from a flat site

1. Schedule downtime, stop writes and background workers and make a restorable backup of the site, MySQL database, private configuration, storage and vhost. Keep secrets and backups outside served directories.
2. Extract and verify the new ZIP separately. From it, prepare a **new** directory without the wizard, for example `php api/bin/install-public.php /srv/formlogic-next`. Never unpack a ZIP into the live `public/` directory.
3. With writes stopped, transfer the complete existing private `api/.env`, `api/storage/` and `api/logs/` into the new `api/`. Preserve ownership, timestamps and dotfiles. Copy any operator-managed `.well-known/`, `extensions/`, custom routes and other local assets from the old document root to the new `public/`. Use a trusted deployment tool such as `rsync -a` and check the copies. Keep the new application files and inventory. Do not copy the entire old web root. A flat site's document root contains its backend.
4. Switch directories with the site offline. Keep the old tree safely outside all document roots. If the final path changes, update `FORMLOGIC_WEB_ROOT` in the new `api/.env`, the vhost, workers and cron. A flat site needs the new Apache routing and a document root ending in `/public`. Generate the include for the **final** path as shown below. Recheck permissions and the Linux launcher execute bits.
5. From the final site directory run `php api/bin/upgrade.php` as the PHP user. Restart any persistent PHP and queue workers, test and reload Apache, then verify before reopening traffic. Use Admin → Updates for subsequent releases when write access permits.

### Refresh server-managed routes

Admin updates leave root-owned Apache configuration untouched. When routes or response headers change, generate a candidate for the actual site path **from the new, verified, extracted release**, even if you used the admin updater. This command only prints configuration. It omits the wizard handler.

```sh
php api/bin/install-public.php /srv/formlogic --apache-config > candidate.conf
diff -u /etc/apache2/formlogic/site.conf candidate.conf
```

Review the differences and merge changes with local PHP, security and routing settings. Install the reviewed copy, test and reload Apache. Use the same process for a rollback that changes routing.

## Verify and recover

- Run `php api/bin/upgrade.php --check` and `php api/bin/reconcile.php` from the site directory. Check the deployment paths in **Admin → Updates** and the database, storage and runtime checks in **Admin → System health**.
- Confirm `/api/health` returns healthy JSON, the homepage and an internal route load, and sign-in works. Check that `/api/.env`, `/api/vendor/autoload.php` and `/api/storage/` cannot return private file contents. Confirm `public/install.php` is absent.
- For an admin update, use code rollback in the panel or `php api/bin/upgrade.php --rollback=<id>` from the site directory. This leaves the database alone. For a manual cutover keep the prior tree, matching database, storage and vhost backups together until verification succeeds. See the [upgrade guide](https://github.com/f2i-com/formlogic.com/blob/main/docs/UPGRADING.md) for recovery details.
