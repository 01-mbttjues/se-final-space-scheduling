# Shared account database

The space-search site uses the `users` table from the primary project as its
account source. Existing accounts in `storage/ncnu-compatible.sqlite` are not
imported or modified.

Configure `NCNU_AUTH_DB` to the primary project's SQLite file before starting
the space-search server, or create the ignored local file
`server/shared-auth.local.php`:

```php
<?php
return ['database' => 'C:\\path\\to\\se-final-space-scheduling\\data\\project.sqlite'];
```

Both projects derive their PHP session directory from the shared database
location. Open both sites with the same hostname (`127.0.0.1`) so the browser
shares the session cookie across ports. The primary project's login,
registration, approval, and logout actions then apply to both sites.
