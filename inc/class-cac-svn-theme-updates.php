<?php
/**
 * Makes themes that live in an SVN repo (not wordpress.org) updatable through the normal
 * WP-CLI update flow.
 *
 * - Adds an entry to the update_themes site transient for each listed theme whose SVN copy is
 *   newer than the installed one, so `wp theme list --update=available`, `wp theme update`
 *   and `wp gh theme update` see it like any other update.
 * - When the upgrader asks for that entry's package, exports the theme from SVN and zips it.
 *
 * Only active under WP-CLI, and only for themes that are installed. The SVN repo has no tags,
 * so the only version that can be installed is the latest; `--version` won't work for these.
 * Requires the `svn` binary.
 */
class CAC_SVN_Theme_Updates {
	/**
	 * Theme slug => SVN URL of the theme's directory.
	 */
	protected $themes = array(
		'imbalance2' => 'https://wpcom-themes.svn.automattic.com/imbalance2',
		'manifest'   => 'https://wpcom-themes.svn.automattic.com/manifest',
	);

	/**
	 * Site transient caching the SVN versions, so each `wp` process doesn't hit SVN.
	 */
	const CACHE_KEY = 'cac_svn_theme_versions';
	const CACHE_TTL = 3600;

	/**
	 * Versions fetched in this process; null until fetched.
	 */
	protected $versions = null;

	public function register() {
		WP_CLI::add_wp_hook( 'site_transient_update_themes', array( $this, 'filter_update_themes' ) );
		WP_CLI::add_wp_hook( 'upgrader_pre_download', array( $this, 'build_package' ), 10, 3 );
	}

	/**
	 * Theme slugs this class handles.
	 *
	 * @return string[]
	 */
	public function get_slugs() {
		return array_keys( $this->themes );
	}

	/**
	 * Latest version of each installed theme in SVN, from the Version header of its style.css.
	 *
	 * @return array Slug => version. Themes that aren't installed, or couldn't be checked, are left out.
	 */
	public function get_svn_versions() {
		if ( null !== $this->versions ) {
			return $this->versions;
		}

		$installed = array_filter( $this->themes, array( $this, 'is_installed' ), ARRAY_FILTER_USE_KEY );
		if ( empty( $installed ) ) {
			$this->versions = array();
			return $this->versions;
		}

		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && ! array_diff_key( $installed, $cached ) ) {
			$this->versions = array_intersect_key( $cached, $installed );
			return $this->versions;
		}

		$versions = array();
		$failed   = false;
		foreach ( $installed as $slug => $url ) {
			$response = wp_remote_get( $url . '/style.css', array( 'timeout' => 30 ) );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				WP_CLI::warning( sprintf( 'Could not check %s for updates to %s.', $url, $slug ) );
				$failed = true;
				continue;
			}

			if ( preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', wp_remote_retrieve_body( $response ), $matches ) ) {
				$versions[ $slug ] = trim( $matches[1] );
			}
		}

		// A failed check is retried by the next process instead of being cached.
		if ( ! $failed ) {
			set_site_transient( self::CACHE_KEY, $versions, self::CACHE_TTL );
		}

		$this->versions = $versions;
		return $this->versions;
	}

	/**
	 * Adds an update offer for each theme whose SVN version is newer than the installed one.
	 *
	 * @param object|false $transient Value of the update_themes site transient.
	 * @return object|false
	 */
	public function filter_update_themes( $transient ) {
		$versions = $this->get_svn_versions();
		if ( empty( $versions ) ) {
			return $transient;
		}

		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}

		foreach ( $versions as $slug => $svn_version ) {
			$installed_version = wp_get_theme( $slug )->get( 'Version' );

			// Never take an offer for these slugs from anywhere else.
			unset( $transient->response[ $slug ] );

			if ( version_compare( $this->normalize_version( $svn_version ), $this->normalize_version( $installed_version ), '>' ) ) {
				$transient->response[ $slug ] = array(
					'theme'        => $slug,
					'new_version'  => $svn_version,
					'url'          => $this->themes[ $slug ],
					'package'      => $this->get_package_id( $slug ),
					'requires'     => false,
					'requires_php' => false,
				);
			}
		}

		return $transient;
	}

	/**
	 * Builds the package for one of our themes: an `svn export` of it, zipped.
	 *
	 * @param false|string|WP_Error $reply    Short-circuit value from earlier filters.
	 * @param string                $package  Package the upgrader wants.
	 * @param WP_Upgrader           $upgrader Upgrader instance.
	 * @return false|string|WP_Error Path to the zip, or the original $reply if the package isn't ours.
	 */
	public function build_package( $reply, $package, $upgrader ) {
		if ( false !== $reply ) {
			return $reply;
		}

		$slug = null;
		foreach ( $this->get_slugs() as $candidate ) {
			if ( $this->get_package_id( $candidate ) === $package ) {
				$slug = $candidate;
				break;
			}
		}
		if ( null === $slug ) {
			return $reply;
		}

		$svn = trim( (string) shell_exec( 'command -v svn 2>/dev/null' ) );
		if ( '' === $svn ) {
			return new WP_Error( 'cac_svn_missing', sprintf( 'Updating %s needs the svn command, which is not installed.', $slug ) );
		}

		$url = $this->themes[ $slug ];
		$upgrader->skin->feedback( sprintf( 'Exporting %s from SVN...', $url ) );

		$work_dir = untrailingslashit( get_temp_dir() ) . '/cac-svn-' . wp_generate_password( 12, false );
		$export   = $work_dir . '/' . $slug;
		if ( ! wp_mkdir_p( $work_dir ) ) {
			return new WP_Error( 'cac_svn_tmp', sprintf( 'Could not create %s.', $work_dir ) );
		}

		exec(
			sprintf( '%s export --quiet --non-interactive %s %s 2>&1', escapeshellarg( $svn ), escapeshellarg( $url ), escapeshellarg( $export ) ),
			$output,
			$status
		);
		if ( 0 !== $status || ! file_exists( $export . '/style.css' ) ) {
			$this->delete_dir( $work_dir );
			return new WP_Error( 'cac_svn_export', sprintf( 'svn export of %s failed: %s', $url, implode( ' ', $output ) ) );
		}

		// The zip's top folder must be the theme slug, which is what the upgrader installs it as.
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$zip_file = $work_dir . '.zip';
		$zip      = new PclZip( $zip_file );
		$created  = $zip->create( $export, PCLZIP_OPT_REMOVE_PATH, $work_dir );
		$this->delete_dir( $work_dir );

		if ( 0 === $created ) {
			return new WP_Error( 'cac_svn_zip', sprintf( 'Could not zip %s: %s', $slug, $zip->errorInfo( true ) ) );
		}

		// The upgrader deletes this file once it has unpacked it.
		return $zip_file;
	}

	/**
	 * The package value used in the update offer. It's the SVN URL, which only this class
	 * knows how to download.
	 */
	protected function get_package_id( $slug ) {
		return trailingslashit( $this->themes[ $slug ] );
	}

	protected function is_installed( $slug ) {
		return wp_get_theme( $slug )->exists();
	}

	/**
	 * Strips the '-wpcom' suffix so versions compare numerically.
	 */
	protected function normalize_version( $version ) {
		return preg_replace( '/-wpcom$/', '', trim( (string) $version ) );
	}

	protected function delete_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}
}
