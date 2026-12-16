# Magento 2 setup:di:compile action

Run `php bin/magento module:enable --all` and `setup:di:compile`, optionally followed by static content deployment.

## Inputs

| Input | Default | Description |
| --- | --- | --- |
| `php_version` | `8.3` | PHP version set up in store mode; ignored in extension mode. |
| `composer_version` | `2` | Composer version set up in store mode; ignored in extension mode. |
| `magento_directory` | empty | Prepared Magento directory. Empty selects store mode. Relative paths resolve from the workspace. |
| `static_content_deploy` | `'false'` | Set to `'true'` to run `setup:static-content:deploy -f` after compilation. |
| `static_content_locales` | `en_US` | Space-separated deployment locales, for example `en_US de_DE`. |
| `static_content_jobs` | `4` | Positive integer number of parallel static content deployment jobs. |

## Store mode

With no `magento_directory`, the action keeps its existing sequence: checkout, changed-files gate, PHP setup, Composer cache, Composer install, enable all modules, compile. PHP setup, installation and compilation run when the existing gate detects relevant changes. Static deployment is opt-in and follows the same gate. Store mode needs its own deployment configuration (and database when that configuration requires one); the action never runs the static-content config helper or rewrites the store's `config.php` for deployment.

```yaml
steps:
  - uses: mage-os/github-actions/setup-di-compile@main
    with:
      php_version: '8.3'
      composer_version: '2'
```

## Extension mode

Pass the directory created by `setup-magento` after installing the extension and its dependencies. The action skips checkout, changed-files detection, caching, Composer install and PHP setup. It uses the PHP and Composer already configured by the caller, normally through `setup-magento`. The `php_version` and `composer_version` inputs apply only to store mode.

```yaml
steps:
  - uses: actions/checkout@v7
  - uses: mage-os/github-actions/setup-magento@main
    id: magento
    with:
      mode: extension
      php-version: '8.3'
      tools: composer:v2
  - name: Install extension into Magento
    working-directory: ${{ steps.magento.outputs.path }}
    run: |
      composer config repositories.local path ../_test/demo-package
      composer require 'mage-os/magento2-demo-package:@dev' --no-update
      composer install --no-interaction
  - uses: mage-os/github-actions/setup-di-compile@main
    with:
      magento_directory: ${{ steps.magento.outputs.path }}
      static_content_deploy: 'true'
      static_content_locales: 'en_US de_DE'
```

Replace the demo package path and Composer name with your extension. Older Magento versions may require version-specific Composer advisory exemptions; see the internal test workflow for an example.

No database or `setup:install` is required. `module:enable --all` writes the enabled module list to `app/etc/config.php`, which is sufficient for compilation without `app/etc/env.php`. For extension-mode static deployment without `db` or `install` keys in `app/etc/env.php`, the helper adds default single-store scopes and all registered themes to `config.php`, following Magento's build-without-database configuration. It preserves other configuration keys but replaces `scopes` and `themes`; use a disposable build directory. A benign `env.php` created during compilation does not prevent this preparation. When `env.php` contains a `db` or `install` key, deployment uses that existing database/install configuration and skips the helper, leaving `config.php` unchanged. The action logs which configuration path it takes. Static deployment uses `-f`, `--jobs` and unlimited PHP memory, with no area or theme restrictions.

Extension code that connects to a database during compilation can still fail; this action does not supply a database. Generated files are not cached.
