## `wp cac`

wp-cli tools for managing the CUNY Academic Commons.

## Commands

### `$ wp cac prepare_major_update`

Generate a JSON manifest to describe an upcoming CAC update, and generate a draft blog post. The `--version` and `--date` flags are optional. See `--help` for details.

### `$ wp cac check_external_updates`

Report available updates for themes and plugins that don't come from wordpress.org (WooThemes, Themify, Elegant Themes, Gravity Forms), using each vendor's public version feed. Nothing is updated; download updates by hand. This also runs at the end of `prepare_major_update`.

### `$ wp cac do_major_update`

Perform updates as specified in the `.cac-major-update.json` manifest file created by `wp cac prepare_major_update`.

__Note__: this command requires the PECL `svn` package, as well as [wp-cli-git-helper](https://github.com/boonebgorges/wp-cli-git-helper/).
__Note__: this command currently does not have a dry-run version, so use at your own risk.

### `$ wp cac do_minor_update`

Perform minor theme and plugin updates.

## SVN-hosted themes

Themes that live in the WordPress.com theme SVN repo (listed in `inc/class-cac-svn-theme-updates.php`) are added to WordPress's theme update list whenever this package is loaded in WP-CLI. `wp theme list`, `wp theme update`, `wp gh theme update` and the `cac` update commands treat them like wordpress.org themes, and their package is built with `svn export`, so the `svn` binary is required. Only the latest SVN version can be installed: `--version` doesn't work for these themes.

## License

Available under the terms of the GNU General Public License v2 or greater.
