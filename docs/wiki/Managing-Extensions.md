# Managing Extensions

<p>
  <img src="https://img.shields.io/badge/Admin-Extensions-0ea5e9" alt="Admin Extensions" />
  <img src="https://img.shields.io/badge/Install-ZIP%20%26%20Disk-334155" alt="ZIP and Disk Install" />
  <img src="https://img.shields.io/badge/Updates-Atomic%20Rollback-16a34a" alt="Atomic Rollback" />
</p>

Everything game-specific (stores, voting, ban lists, forums, stats, tournaments) is built as an extension on top of HybridCore. Manage installed extensions from **Admin → Extensions**.

> **Trust model:** Extensions are first-party-style PHP plugins that run with full application privileges once enabled. Importing a ZIP validates its manifest, version constraints, and archive paths (preventing zip-slip), not what the PHP code inside does. Only install extensions from authors you trust.

## Installing an extension

- **From disk:** place the extension folder under `extensions/{vendor}/{name}/`, then click **Sync from disk**. It appears in the list in a disabled state until you enable it.
- **From a ZIP:** click **Import**, upload the `.zip`, review the manifest preview (version, permissions, routes, migrations), and confirm. Importing a newer ZIP for an existing extension runs as an update.

## Enabling and disabling

- **Enable:** checks PHP, core, and extension dependency requirements first. Once satisfied, runs the extension's migrations and seeder, publishes its assets, and activates its routes, navigation, slots, and widgets.
- **Disable:** stops loading the extension while leaving its database tables and settings intact.

## Updating

- **From GitHub:** extensions that declare `update_url` in `extension.json` check for new releases automatically (optionally using a shared GitHub token configured in Admin to avoid API rate limits). Update individual extensions or click **Update all**.
- **From a ZIP:** import a newer ZIP archive of an installed extension. Downgrades are rejected.

Updates swap files atomically and run new migrations. If an updated extension fails to boot or its migrations fail, HybridCore rolls back automatically so the site stays online.

## Uninstalling

Open the extension's detail page and click **Uninstall**, then choose what happens to its data:

- **Delete data:** rolls back migrations (drops tables) and removes settings and files.
- **Keep data:** removes extension files while preserving database tables for a future reinstall.

## Building your own

See [BUILDING_EXTENSIONS.md](../../extensions/BUILDING_EXTENSIONS.md) for the full Extension SDK v2 reference, or start from the bundled [`extensions/hybridcore/demo/`](../../extensions/hybridcore/demo/README.md) extension:

```bash
php artisan hybridcore:make-extension yourvendor/yourname --with-admin --with-web
php artisan hybridcore:extensions:zip yourvendor/yourname   # package for distribution
```
