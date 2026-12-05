# vivace-project/admin-lock-bundle

Locks a record in the **Vivace admin** (`vivace-project/admin-bundle` 1.x) while someone has its edit page open. A
second user who opens the same record sees the form disabled, with who is editing it and since when, and the form opens
by itself once the first user is done. Saving, deleting, inline editing in the list and batch actions leave the record
alone in the meantime. The bundle is an admin extension that you enable per admin; the locks live in a cache pool, so it
needs no database table.

`vivace-project/admin-lock-bundle` is part of [Vivace](https://vivace-project.org/), a lean, independent open-source
ecosystem for Symfony, built from selected Sonata components and maintained for the long term. It is not one of the core
packages: it has its own repository, its own issues and its own releases.

## Requirements

| | Version |
|---|---|
| PHP | `^8.4` |
| Symfony | `^7.4` or `^8.1` |
| `vivace-project/admin-bundle` | `^1.0` |
| Cache | a PSR-6 pool; with several web servers one they share (Redis, a database) |
| Session | the admin's firewall keeps a session, as with the admin's usual login |

## Installation

```bash
composer require vivace-project/admin-lock-bundle
```

Without Symfony Flex, register the bundle and install its assets:

```php
// config/bundles.php
return [
    // ...
    Vivace\AdminLockBundle\VivaceAdminLockBundle::class => ['all' => true],
];
```

```bash
php bin/console assets:install
```

## Example

Enable the lock for the admins whose records should be locked, then clear the cache:

```yaml
# config/packages/vivace_admin.yaml
vivace_admin:
    extensions:
        vivace_admin_lock.admin_extension:
            admins:
                - admin.article
                - admin.page
```

```bash
php bin/console cache:clear
```

## Documentation

Read the documentation at [docs.vivace-project.org](https://docs.vivace-project.org/admin-lock-bundle/) or in
[`doc/`](doc/index.rst).

## Contributing and security

Issues and pull requests are welcome in this repository, see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security
issues privately, see [.github/SECURITY.md](.github/SECURITY.md).

## License

Released under the MIT License, see [LICENSE](LICENSE): Copyright (c) 2026 [Byteworks GmbH](https://byteworks.ch).
