uninstall-drupal-modules
========================

Uninstall modules and themes from Drupal before composer remove their files.

The main purpose is to avoid `drush config:import` errors after switching branches on a dev environment or
before a deployment.

It uses the `drush` binary: the project's own `vendor/bin/drush` when it is installed, `drush` from the
`PATH` otherwise.

# Install

## Development environments
`composer require --dev obriat/uninstall-drupal-modules`

## Deployment scripts
`composer require obriat/uninstall-drupal-modules`

# Configuration

Everything is optional: without configuration the plugin runs `drush` once, on the default site.

```json
{
    "extra": {
        "uninstall-drupal-modules": {
            "sites": ["default", "site2"],
            "drush": "vendor/bin/drush"
        }
    }
}
```

## `sites`

On a multisite installation, a module must be uninstalled on **every** site before its files are removed:
otherwise the sites where it is still installed break on the next `config:import`. List the sites here and
each `pm:uninstall` / `theme:uninstall` is run once per site. Each entry is either:

* a site URI or a multisite directory name (`jobs`, `https://jobs.example.com`), passed as `--uri=`;
* a site alias (`@self`, `@jobs.dev`), passed as the Drush target.

```
  - Uninstalling all Drupal modules in drupal/honeypot  package before removing its files:
    ├─ drush pmu honeypot (default): honeypot was successfully uninstalled.
    └─ drush pmu honeypot (jobs): honeypot was successfully uninstalled.
```

## `drush`

Path to the Drush binary, when it is neither in the `PATH` nor in the project's `bin-dir` (custom wrapper,
Docker based environment, …).
