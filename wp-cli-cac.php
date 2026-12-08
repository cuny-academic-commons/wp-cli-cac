<?php
// Load autoloader if available.
if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require __DIR__  . '/vendor/autoload.php';
}

// Register our command if WP-CLI is available.
if ( defined( 'WP_CLI' ) ) {
	WP_CLI::add_command( 'cac', 'CAC_Command' );
}

class CAC_Command extends WP_CLI_Command {
	protected $update_blacklist = array(
		'plugin' => array(),
		'theme' => array(),
	);

	/**
	 * Default blacklist values.
	 *
	 * Can be overridden with exclude-plugin and exclude-theme flags.
	 */
	protected $do_not_update = array(
		'plugin' => array(
			'accordion-slider-lite', // #16654
			'bbpress', // #25864
			'buddypress-group-documents',
			'bp-groupblog',
			'bp-import-blog-activity',
			'cac-group-admin-auto-add',
			'contact-form-7', // #26189
			// 'elementor' is handled by $linked_updates, with elementor-pro.
			'event-organiser-ical-sync',
			'event-tickets',
			'forum-attachments-for-buddypress',
			'post-gallery-widget',
			'wordpress-mu-domain-mapping',
			'wp-front-end-editor', // we run a fork.
			'wp-mailinglist',
			'wysija-newsletters',
		),
		'theme' => array(
			'atahualpa',
		),
	);

	/**
	 * Only perform minor updates on these items.
	 */
	protected $do_not_update_major = [
		'plugin' => [
			'events-tickets',
			'the-events-calendar',
		],
		'theme' => [],
	];

	/**
	 * Items whose updates should trigger specific notifications.
	 */
	protected $notify_on_update = [
		'plugin' => [
			'ml-slider' => 'Apply manual patch to metaslider_plugin_is_installed()',
		],
		'theme'  => [],
	];

	/**
	 * Plugins whose updates must run as a chain.
	 *
	 * Each key is a leader on wordpress.org; its follower is a premium plugin whose updates are
	 * only visible from a site where it is active and licensed (check_url). The generic update
	 * loops skip both; process_linked_updates() runs them in order:
	 *
	 * - the leader may move within the series the follower declares it is tested with
	 *   (tested_header) whatever the follower's licence state;
	 * - moving the leader past that series needs a valid follower licence, and is held with a
	 *   warning otherwise;
	 * - the follower is then checked and updated from check_url, in a new process so the new
	 *   leader code is loaded;
	 * - if the leader ends up past the follower's tested series, the command stops with an
	 *   error naming the leader commit to revert.
	 *
	 * licence_check is PHP run with `wp eval` on check_url. It prints 'valid' or a reason.
	 */
	protected $linked_updates = array(
		'elementor' => array(
			'leader_file'   => 'elementor/elementor.php',
			'follower'      => 'elementor-pro',
			'follower_file' => 'elementor-pro/elementor-pro.php',
			'tested_header' => 'Elementor tested up to',
			// The only Elementor Pro licence on the network that is current (corebooks, blog 15905).
			'check_url'     => 'corebooks.commons.gc.cuny.edu',
			'licence_check' => 'if ( ! class_exists( "\\ElementorPro\\License\\API" ) ) { echo "pro-not-loaded"; return; } if ( "" === \\ElementorPro\\License\\Admin::get_license_key() ) { echo "no-key"; return; } $d = \\ElementorPro\\License\\API::get_license_data( true ); echo ! empty( $d["success"] ) ? "valid" : ( $d["error"] ?? ( $d["license"] ?? "invalid" ) );',
		),
	);

	/**
	 * Items that don't come from wordpress.org, checked against their vendors' public version feeds.
	 *
	 * Each source has a fetch_external_versions_{source}() method. Updates found here are only
	 * reported; they have to be downloaded from 'get_from' and committed by hand.
	 */
	protected $external_update_sources = array(
		'wpcom-svn'     => array(
			'label'    => 'WordPress.com SVN',
			'type'     => 'theme',
			'slugs'    => array( 'imbalance2', 'manifest' ),
			'get_from' => 'https://wpcom-themes.svn.automattic.com/',
		),
		'woocommerce'   => array(
			'label'    => 'WooThemes',
			'type'     => 'theme',
			'slugs'    => array( 'abstract', 'aperture', 'backstage', 'bigeasy', 'canvas', 'coda', 'continuum', 'crisp', 'object', 'papercut', 'simplicity', 'spectrum', 'themorningafter' ),
			'get_from' => 'https://woocommerce.com/my-account/downloads/ (these products are retired, so downloads may no longer be offered)',
		),
		'themify'       => array(
			'label'    => 'Themify',
			'type'     => 'theme',
			'slugs'    => array( 'basic' ),
			'get_from' => 'https://themify.me/member',
		),
		'elegantthemes' => array(
			'label'    => 'Elegant Themes',
			'type'     => 'theme',
			'slugs'    => array( 'DailyNotes', 'ArtSee', '13Floor', 'eNews', 'Lucid', 'Basic', 'Cion', 'AskIt' ),
			'get_from' => 'https://www.elegantthemes.com/members-area/',
		),
		'gravityforms'  => array(
			'label'    => 'Gravity Forms',
			'type'     => 'plugin',
			'slugs'    => array( 'gravityforms' ),
			'get_from' => 'https://www.gravityforms.com/my-account/',
		),
	);

	/**
	 * Items with no public version feed, which still have to be checked by hand.
	 */
	protected $manual_update_checks = array(
		'ThemeTrust "reveal": no public version feed (its changelog stops at 1.1.2). Check https://themetrust.com/downloads/reveal-wordpress-theme/.',
	);

	/**
	 * Prepare a major update manifest and blog post.
	 *
	 * ## OPTIONS
	 *
	 * [--version=<version>]
	 * : The version number of the major release. If not provided, will be
	 * inferred from CAC_VERSION.
	 *
	 * [--date=<date>]
	 * : The date for the major release. If not provided, will be assumed
	 * to be the 21st of the current month.
	 *
	 * [--skip-post]
	 * : Skip creating a draft blog post.
	 */
	public function prepare_major_update( $args, $assoc_args ) {
		$types = array( 'plugin', 'theme' );

		$update_data = array(
			'header' => '',
			'data' => array(),
		);

		$month = date( 'M' );
		$first_release = new DateTime( "second tuesday of $month" );
		$second_release = new DateTime( "fourth tuesday of $month" );

		// Infer that release date is fourth Tuesday of this month.
		if ( ! isset( $assoc_args['date'] ) ) {
			$assoc_args['date'] = $second_release->format( 'Y-m-d' );
		}

		if ( ! isset( $assoc_args['version'] ) ) {
			$version = 'x.y.z';

			if ( defined( 'CAC_VERSION' ) ) {
				if ( preg_match( '/^[0-9]+\.[0-9]+\.([0-9]+)/', CAC_VERSION, $matches ) ) {
					$z = $matches[1];
					$new_z = $z;

					$release_time = strtotime( $assoc_args['date'] );
					$dom = date( 'j' );
					$year = date( 'Y' );
					$month = date( 'm' );
					for ( $i = date( 'j' ); $i <= intval( $second_release->format( 'j' ) ); $i++ ) {
						$maybe_date = "$year-$month-$i";
						if ( $maybe_date === $first_release->format( 'Y-m-d' ) || $maybe_date === $second_release->format( 'Y-m-d' ) ) {
							$new_z++;
						}
					}
					$new_z = (string) $new_z;

					$cac_v_a = explode( '.', CAC_VERSION );
					$cac_v_a[2] = $new_z;
					$assoc_args['version'] = implode( '.', $cac_v_a );
				}
			}
		}

		WP_CLI::log( sprintf(
			'Generating data for CAC %s, scheduled for release on %s. If this is incorrect, please use the --version and --date options to specify a version and date.',
			$assoc_args['version'],
			$assoc_args['date']
		) );

		if ( ! isset( $assoc_args['skip-post'] ) ) {
			$rest_url     = defined( 'CAC_UPDATE_REST_URL' )     ? CAC_UPDATE_REST_URL     : 'https://dev.commons.gc.cuny.edu/wp-json';
			$app_username = defined( 'CAC_UPDATE_APP_USERNAME' ) ? CAC_UPDATE_APP_USERNAME : '';
			$app_password = defined( 'CAC_UPDATE_APP_PASSWORD' ) ? CAC_UPDATE_APP_PASSWORD : '';

			if ( empty( $app_username ) || empty( $app_password ) ) {
				WP_CLI::error( 'App password or username not configured. Define CAC_UPDATE_APP_USERNAME and CAC_UPDATE_APP_PASSWORD constants, or pass --skip-post to skip post creation.' );
			}

			WP_CLI::log( 'Verifying REST API credentials...' );
			$auth_result = $this->check_rest_auth( $rest_url, $app_username, $app_password );
			if ( true !== $auth_result ) {
				WP_CLI::error( sprintf( 'REST API authentication failed (%s). Check CAC_UPDATE_APP_USERNAME and CAC_UPDATE_APP_PASSWORD, or pass --skip-post to skip post creation.', $auth_result ) );
			}
			WP_CLI::log( 'Credentials verified.' );
		}

		$this->set_up_blacklist( $assoc_args, 'major' );

		foreach ( $types as $type ) {
			WP_CLI::log( sprintf( "Checking for available %s updates (this may take a moment)...", $type ) );
			$data = $this->prepare_major_update_for_type( $type );
			WP_CLI::log( sprintf( "Identified %s items of type '%s' with major updates available.", count( $data ), $type ) );
			$update_data['data'][ $type ] = $data;
		}

		$json_path = ABSPATH . '.cac-major-update.json';

		$update_data['header'] = sprintf( 'CAC major upgrades for %s', $assoc_args['date'] );
		file_put_contents( $json_path, json_encode( $update_data, JSON_PRETTY_PRINT ) );
		WP_CLI::log( sprintf( 'Saved results to %s.', $json_path ) );

		if ( ! isset( $assoc_args['skip-post'] ) ) {
			$this->create_major_update_blog_post( $update_data, $assoc_args );
		}

		$this->check_external_updates();

		WP_CLI::success( 'All done! Be sure to review the release manifest (.cac-major-update.json) before checking into the repo.' );
	}

	/**
	 * Perform major updates as previously prepared by prepare_major_release.
	 *
	 * ## OPTIONS
	 *
	 * [--exclude-plugins=<plugins>]
	 * : Comma-separated list of plugin slugs to be excluded.
	 *
	 * [--exclude-themes=<themes>]
	 * : Comma-separated list of theme slugs to be excluded.
	 */
	public function do_major_update( $args, $assoc_args ) {
		$json_path = ABSPATH . '.cac-major-update.json';

		if ( ! file_exists( $json_path ) ) {
			WP_CLI::error( sprintf( 'Could not find a manifest at %s.', $json_path ) );
			return;
		}

		$update_data = json_decode( file_get_contents( $json_path ) );

		foreach ( $update_data->data as $type => $items ) {
			$this->do_major_update_for_type( $type, $items );
		}

		$this->process_linked_updates( 'major', isset( $update_data->data->plugin ) ? (array) $update_data->data->plugin : array() );

		WP_CLI::success( 'Major updates completed.' );
	}

	/**
	 * Perform minor updates.
	 *
	 * ## OPTIONS
	 *
	 * [--exclude-plugins=<plugins>]
	 * : Comma-separated list of plugin slugs to be excluded.
	 *
	 * [--exclude-themes=<themes>]
	 * : Comma-separated list of theme slugs to be excluded.
	 */
	public function do_minor_update( $args, $assoc_args ) {
		$this->maybe_register_gh_command();

		$types = array( 'plugin', 'theme' );

		$update_data = array(
			'header' => '',
			'data' => array(),
		);

		$this->set_up_blacklist( $assoc_args, 'minor' );

		foreach ( $types as $type ) {
			$items = $this->get_available_updates_for_type( $type );
			if ( empty( $items ) ) {
				continue;
			}

			foreach ( $items as $item_data ) {
				// Ignore items from blacklist.
				if ( in_array( $item_data['name'], $this->update_blacklist[ $type ] ) ) {
					continue;
				}

				// Linked items run as a chain below.
				if ( $this->is_linked( $type, $item_data['name'] ) ) {
					continue;
				}

				$new_version = $item_data['update_version'];
				$old_version = $item_data['version'];

				$version_compare = $this->version_compare( $new_version, $old_version );

				// Skip major updates.
				if ( $version_compare['is_major_update'] ) {
					continue;
				}

				$args = array( 'gh', $type, 'update', $item_data['name'] );

				// Override locale so we can skip translation updates.
				add_filter( 'locale', array( $this, 'set_locale' ) );

				WP_CLI::run_command( $args, array() );

				remove_filter( 'locale', array( $this, 'set_locale' ) );
			}
		}

		$this->process_linked_updates( 'minor', array() );
	}

	/**
	 * Create a draft blog post for major updates via the WordPress REST API.
	 *
	 * @param array $update_data Update data from prepare_major_update.
	 * @param array $assoc_args Command arguments.
	 */
	protected function create_major_update_blog_post( $update_data, $assoc_args ) {
		// Generate blog post content
		$blog_post = $this->generate_major_update_blog_post( $update_data, $assoc_args );

		// Authentication setup
		$rest_url     = defined( 'CAC_UPDATE_REST_URL' )     ? CAC_UPDATE_REST_URL     : 'https://dev.commons.gc.cuny.edu/wp-json';
		$app_password = defined( 'CAC_UPDATE_APP_PASSWORD' ) ? CAC_UPDATE_APP_PASSWORD : '';
		$app_username = defined( 'CAC_UPDATE_APP_USERNAME' ) ? CAC_UPDATE_APP_USERNAME : '';

		if ( empty( $app_password ) || empty( $app_username ) ) {
			WP_CLI::warning( 'App password or username not configured. Define CAC_UPDATE_APP_USERNAME and CAC_UPDATE_APP_PASSWORD constants to enable automatic post creation.' );
			return false;
		}

		// Collect all plugin/theme slugs for tags
		$tag_slugs = array();
		foreach ( $update_data['data'] as $type => $items ) {
			foreach ( $items as $item ) {
				$tag_slugs[] = $item['name'];
			}
		}

		// Add additional required tags
		$version_parts = explode('.', $assoc_args['version']);
		$release_series = $version_parts[0] . '.' . $version_parts[1] . '.x';
		$release_name = $assoc_args['version'];

		$additional_tags = array(
			$release_series,
			$release_name,
			'major-update-releases'
		);

		$tag_slugs = array_merge($tag_slugs, $additional_tags);

		// Get existing tags
		$existing_tags = $this->get_existing_tags( $rest_url, $app_username, $app_password );

		// Process tags (use existing or create new ones)
		$post_tags = $this->process_tags( $tag_slugs, $existing_tags, $rest_url, $app_username, $app_password );

		// Convert content to Gutenberg blocks
		$block_content = $this->convert_to_gutenberg_blocks($blog_post['text']);

		// Create draft post
		$post_data = array(
			'title'      => $blog_post['title'],
			'content'    => $block_content,
			'status'     => 'draft',
			'tags'       => $post_tags,
			'categories' => [ 9 ], // 'Updates'
		);

		$response = $this->create_post( $post_data, $rest_url, $app_username, $app_password );

		if ( is_wp_error( $response ) ) {
			WP_CLI::error( sprintf( 'Failed to create draft post: %s', $response->get_error_message() ) );
			return false;
		}

		$post_id = $response['id'];
		$edit_url = str_replace(parse_url($rest_url, PHP_URL_HOST), 'dev.commons.gc.cuny.edu', $rest_url);
		$edit_url = preg_replace('|/wp-json.*|', '', $edit_url) . '/wp-admin/post.php?post=' . $post_id . '&action=edit';

		WP_CLI::success( sprintf( 'Draft post created! Edit it here: %s', $edit_url ) );

		return true;
	}

	/**
	 * Convert HTML content to Gutenberg blocks format while preserving order.
	 *
	 * @param string $content HTML content.
	 * @return string Content in Gutenberg blocks format.
	 */
	protected function convert_to_gutenberg_blocks($content) {
		// Initialize block content
		$block_content = '';

		// Use DOMDocument to properly parse the HTML
		$dom = new DOMDocument();

		$content = mb_convert_encoding($content, 'HTML-ENTITIES', 'UTF-8');

		// Prevent HTML5 parsing errors by using LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		// and wrapping content in a temporary root element
		libxml_use_internal_errors(true); // Suppress warnings for invalid HTML
		$dom->loadHTML('<div id="temp-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_clear_errors();

		// Get the root element (our temp div)
		$root = $dom->getElementById('temp-root');

		// Process each child node in order
		if ($root && $root->hasChildNodes()) {
			foreach ($root->childNodes as $node) {
				// Skip text nodes that are just whitespace
				if ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) === '') {
					continue;
				}

				if ($node->nodeType === XML_ELEMENT_NODE) {
					$tag_name = strtolower($node->nodeName);

					// Handle different element types
					switch ($tag_name) {
						case 'p':
							$inner_html = $dom->saveHTML($node);
							$block_content .= '<!-- wp:paragraph -->' . PHP_EOL;
							$block_content .= $inner_html . PHP_EOL;
							$block_content .= '<!-- /wp:paragraph -->' . PHP_EOL . PHP_EOL;
							break;

						case 'ul':
							$inner_html = $dom->saveHTML($node);
							$block_content .= '<!-- wp:list -->' . PHP_EOL;
							$block_content .= $inner_html . PHP_EOL;
							$block_content .= '<!-- /wp:list -->' . PHP_EOL . PHP_EOL;
							break;

						case 'ol':
							$inner_html = $dom->saveHTML($node);
							$block_content .= '<!-- wp:list {"ordered":true} -->' . PHP_EOL;
							$block_content .= $inner_html . PHP_EOL;
							$block_content .= '<!-- /wp:list -->' . PHP_EOL . PHP_EOL;
							break;

						case 'h1':
						case 'h2':
						case 'h3':
						case 'h4':
						case 'h5':
						case 'h6':
							$level = substr($tag_name, 1);
							$inner_html = $dom->saveHTML($node);
							$block_content .= '<!-- wp:heading {"level":' . $level . '} -->' . PHP_EOL;
							$block_content .= $inner_html . PHP_EOL;
							$block_content .= '<!-- /wp:heading -->' . PHP_EOL . PHP_EOL;
							break;

						default:
							// For any other HTML elements, wrap in an HTML block
							$inner_html = $dom->saveHTML($node);
							$block_content .= '<!-- wp:html -->' . PHP_EOL;
							$block_content .= $inner_html . PHP_EOL;
							$block_content .= '<!-- /wp:html -->' . PHP_EOL . PHP_EOL;
							break;
					}
				} elseif ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) !== '') {
					// For plain text nodes with content, wrap in paragraph blocks
					$block_content .= '<!-- wp:paragraph -->' . PHP_EOL;
					$block_content .= '<p>' . htmlspecialchars($node->textContent) . '</p>' . PHP_EOL;
					$block_content .= '<!-- /wp:paragraph -->' . PHP_EOL . PHP_EOL;
				}
			}
		}

		// If we couldn't process any blocks (perhaps due to malformed HTML),
		// fall back to wrapping the entire content in a paragraph block
		if (empty($block_content)) {
			$block_content = '<!-- wp:paragraph -->' . PHP_EOL;
			$block_content .= '<p>' . $content . '</p>' . PHP_EOL;
			$block_content .= '<!-- /wp:paragraph -->' . PHP_EOL;
		}

		return $block_content;
	}

	/**
	 * Process tags - use existing ones or create new ones as needed.
	 *
	 * @param array $tag_slugs Tag slugs to process.
	 * @param array $existing_tags Existing tags from the site.
	 * @param string $rest_url Base REST API URL.
	 * @param string $username Username for authentication.
	 * @param string $password App password for authentication.
	 * @return array Array of tag IDs.
	 */
	protected function process_tags( $tag_slugs, $existing_tags, $rest_url, $username, $password ) {
		$tag_ids = array();

		foreach ( $tag_slugs as $slug ) {
			$tag_id = null;

			// Sanitize the slug
			$slug = sanitize_title($slug);

			// Look for existing tag with matching slug
			foreach ( $existing_tags as $tag ) {
				if ( $tag['slug'] === $slug ) {
					$tag_id = $tag['id'];
					break;
				}
			}

			// Create new tag if not found
			if ( null === $tag_id ) {
				$new_tag = $this->create_tag( $slug, $rest_url, $username, $password );
				if ( $new_tag && isset( $new_tag['id'] ) ) {
					$tag_id = $new_tag['id'];
				}
			}

			if ( $tag_id ) {
				$tag_ids[] = $tag_id;
			}
		}

		return $tag_ids;
	}

	/**
	 * Verify REST API credentials by requesting a privileged context on the posts endpoint.
	 *
	 * We avoid /wp/v2/users/me because security plugins commonly block the users
	 * endpoint entirely (returning 403) regardless of credential validity.
	 * context=edit on the posts endpoint requires authentication and is not
	 * typically restricted by hardening plugins.
	 *
	 * @param string $rest_url Base REST API URL.
	 * @param string $username Username for authentication.
	 * @param string $password App password for authentication.
	 * @return true|string True on success, or a diagnostic error string on failure.
	 */
	protected function check_rest_auth( $rest_url, $username, $password ) {
		$url = $rest_url . '/wp/v2/posts?context=edit&per_page=1';

		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $username . ':' . $password ),
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return sprintf( 'Request to %s failed: %s', $url, $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return true;
		}

		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );
		$detail  = isset( $decoded['message'] ) ? $decoded['message'] : $body;

		return sprintf( 'HTTP %d from %s: %s', $code, $url, $detail );
	}

	/**
	 * Create a new tag.
	 *
	 * @param string $slug Tag slug.
	 * @param string $rest_url Base REST API URL.
	 * @param string $username Username for authentication.
	 * @param string $password App password for authentication.
	 * @return array|bool Tag data on success, false on failure.
	 */
	protected function create_tag( $slug, $rest_url, $username, $password ) {
		$tags_endpoint = $rest_url . '/wp/v2/tags';

		// Make plugin/theme slug more readable for the tag name
		$name = ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );

		// Special case for some specific tags
		if ($slug === 'major-update-releases') {
			$name = 'Major Update Releases';
		} elseif (preg_match('/^[\d\.]+x$/', $slug)) {
			// For version series like "2.5.x"
			$name = $slug; // Keep the original format
		} elseif (preg_match('/^[\d\.]+$/', $slug)) {
			// For version numbers like "2.5.6"
			$name = $slug; // Keep the original format
		}

		$response = wp_remote_post(
			$tags_endpoint,
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $username . ':' . $password ),
					'Content-Type'  => 'application/json',
				),
				'body' => json_encode( array(
					'name' => $name,
					'slug' => $slug,
				) ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			WP_CLI::warning( sprintf( 'Failed to create tag "%s": %s', $slug, $response->get_error_message() ) );
			return false;
		}

		$tag_data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $tag_data ) || !isset( $tag_data['id'] ) ) {
			WP_CLI::warning( sprintf( 'Failed to create tag "%s"', $slug ) );
			return false;
		}

		return $tag_data;
	}

	/**
	 * Get existing tags from WordPress.
	 *
	 * @param string $rest_url Base REST API URL.
	 * @param string $username Username for authentication.
	 * @param string $password App password for authentication.
	 * @return array Existing tags.
	 */
	protected function get_existing_tags( $rest_url, $username, $password ) {
		$tags = array();
		$page = 1;
		$per_page = 100;
		$more_tags = true;

		while ( $more_tags ) {
			$tags_endpoint = $rest_url . '/wp/v2/tags?per_page=' . $per_page . '&page=' . $page;

			$response = wp_remote_get(
				$tags_endpoint,
				array(
					'headers' => array(
						'Authorization' => 'Basic ' . base64_encode( $username . ':' . $password ),
					),
					'timeout' => 15,
				)
			);

			if ( is_wp_error( $response ) ) {
				WP_CLI::warning( sprintf( 'Failed to fetch tags: %s', $response->get_error_message() ) );
				return $tags;
			}

			$response_tags = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( empty( $response_tags ) || !is_array( $response_tags ) ) {
				$more_tags = false;
			} else {
				$tags = array_merge( $tags, $response_tags );
				$page++;

				// Check if we've reached the last page
				$total_pages = wp_remote_retrieve_header( $response, 'X-WP-TotalPages' );
				if ( $page > intval( $total_pages ) ) {
					$more_tags = false;
				}
			}
		}

		return $tags;
	}

	/**
	 * Create a post via the REST API.
	 *
	 * @param array $post_data Post data.
	 * @param string $rest_url Base REST API URL.
	 * @param string $username Username for authentication.
	 * @param string $password App password for authentication.
	 * @return array|WP_Error Post data on success, WP_Error on failure.
	 */
	protected function create_post( $post_data, $rest_url, $username, $password ) {
		$posts_endpoint = $rest_url . '/wp/v2/posts';

		$response = wp_remote_post(
			$posts_endpoint,
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $username . ':' . $password ),
					'Content-Type'  => 'application/json',
				),
				'body' => json_encode( array(
					'title'    => $post_data['title'],
					'content'  => $post_data['content'],
					'status'   => $post_data['status'],
					'tags'     => $post_data['tags'],
				) ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( $response_code < 200 || $response_code >= 300 ) {
			return new WP_Error(
				'rest_api_error',
				sprintf( 'REST API returned status code %d: %s', $response_code, wp_remote_retrieve_body( $response ) )
			);
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/**
	 * Fetch a formatted list of items with available updates.
	 *
	 * @param string $type Item type. 'plugin' or 'theme'.
	 * @return array
	 */
	protected function get_available_updates_for_type( $type ) {
		$command = "$type list";

		$assoc_args = '--update=available --format=csv --fields=name,title,update_version,version';

		$results = WP_CLI::runcommand( $command . ' ' . $assoc_args, array(
			'return' => true
		) );

		/*
		 * No results, so bail!
		 *
		 * Here, we're checking if there is a line return. If there isn't, then we
		 * only have the title row, which means no results.
		 */
		if ( false === strpos( $results, "\n" ) ) {
			return false;
		}

		$raw_items = explode( "\n", trim( $results ) );

		$items = array();
		foreach ( $raw_items as $i => $raw_item ) {
			// Discard title row.
			if ( 0 === $i ) {
				continue;
			}

			$item_data = explode( ',', $raw_item );

			$items[ $item_data[0] ] = array(
				'name' => $item_data[0],

				// Titles have been csv-encoded, so strip the quotes.
				'title' => preg_replace( '/^"?([^"]+)"?$/', '\1', $item_data[1] ),
				'update_version' => $item_data[2],
				'version' => $item_data[3],
			);
		}

		return $items;
	}

	/**
	 * Compare version numbers and determine whether it's a major update + the whitelisted update series.
	 *
	 * @param string $new_version
	 * @param string $old_version
	 * @return array
	 */
	protected function version_compare( $new_version, $old_version ) {
		// "Major" means that either x or y is different. Blargh.
		$new_version_a = explode( '.', $new_version );
		$old_version_a = explode( '.', $old_version );

		$is_major_update = false;
		$update_series = array();
		for ( $i = 0; $i <= 1; $i++ ) {
			$new_version_place = isset( $new_version_a[ $i ] ) ? intval( $new_version_a[ $i ] ) : 0;
			$old_version_place = isset( $old_version_a[ $i ] ) ? intval( $old_version_a[ $i ] ) : 0;

			$update_series[] = $new_version_place;
			if ( $new_version_place != $old_version_place ) {
				$is_major_update = true;
			}
		}

		return array(
			'is_major_update' => $is_major_update,
			'update_series' => implode( '.', $update_series ),
		);
	}

	/**
	 * Prepare major update data for an item type.
	 *
	 * @param string $type Item type. 'plugin' or 'theme'.
	 * @return array
	 */
	protected function prepare_major_update_for_type( $type ) {
		if ( 'theme' !== $type ) {
			$type = 'plugin';
		}

		$items = $this->get_available_updates_for_type( $type );

		if ( false === $items ) {
			WP_CLI::error( $results->stderr );
			return;
		}

		$updates = array();
		foreach ( $items as $item_data ) {
			// Ignore items from blacklist.
			if ( in_array( $item_data['name'], $this->update_blacklist[ $type ] ) ) {
				continue;
			}

			// Followers are listed below, from the site that can see their updates.
			if ( $this->is_linked( $type, $item_data['name'], 'follower' ) ) {
				continue;
			}

			$new_version = $item_data['update_version'];
			$old_version = $item_data['version'];

			$version_compare = $this->version_compare( $new_version, $old_version );

			// Not a major update.
			if ( ! $version_compare['is_major_update'] ) {
				continue;
			}

			$item_update = array(
				'name' => $item_data['name'],
				'title' => $item_data['title'],
				'update_series' => $version_compare['update_series'],
			);

			$updates[ $item_data['name'] ] = $item_update;
		}

		if ( 'plugin' === $type ) {
			$updates = $this->add_linked_followers_to_manifest( $updates );
		}

		return $updates;
	}

	protected function generate_major_update_blog_post( $update_data, $assoc_args ) {
		$update_strings = array();
		foreach ( $update_data['data'] as $type => $type_data ) {
			$update_strings[ $type ] = array();

			foreach ( $type_data as $item ) {
				$update_strings[ $type ][] = sprintf(
					'<li>%s (%s)</li>',
					$item['title'],
					$item['update_series']
				);

				sort( $update_strings[ $type ] );
			}
		}

		$text = '';
		$pretty_date = date( 'F j, Y', strtotime( $assoc_args['date'] ) );

		if ( ! empty( $update_strings['plugin'] ) ) {
			$text .= sprintf(
				"<p>The following plugins will receive major updates as part of the %s release of the CUNY Academic Commons, scheduled for %s:</p>\n<ul>%s</ul>",
				$assoc_args['version'],
				$pretty_date,
				implode( "\n", $update_strings['plugin'] )
			);
		}

		if ( ! empty( $update_strings['theme'] ) ) {
			$text .= sprintf(
				"\n\n<p>The following theme will receive major updates as part of the %s release of the CUNY Academic Commons, scheduled for %s:</p>\n<ul>%s</ul>",
				$assoc_args['version'],
				$pretty_date,
				implode( "\n", $update_strings['theme'] )
			);
		}

		$text .= "\n\n" . '<p>For more details on major update releases, please visit <a href="http://dev.commons.gc.cuny.edu/release-schedule-and-procedures/">our release schedule and procedures page</a>.</p>';

		$title = sprintf( 'Major plugin and theme updates for %s', $pretty_date );
		return array(
			'title' => $title,
			'text' => $text,
		);
	}

	protected function do_major_update_for_type( $type, $items ) {
		$this->maybe_register_gh_command();

		// Get a list of available updates. If whitelisted series matches, no need to check svn.
		$available_updates = $this->get_available_updates_for_type( $type );

		$updates = [];
		$notify  = [];
		foreach ( $items as $item ) {
			// Linked items run as a chain from do_major_update().
			if ( $this->is_linked( $type, $item->name ) ) {
				continue;
			}

			if ( ! isset( $available_updates[ $item->name ] ) ) {
				continue;
			}

			$target = $this->resolve_major_target( $type, $item->name, $item->update_series, $available_updates[ $item->name ]['update_version'] );
			if ( null !== $target ) {
				$updates[ $item->name ] = $target;
			}

			// If this needs a notification.
			if ( isset( $this->notify_on_update[ $type ][ $item->name ] ) ) {
				$notify[] = $item->name;
			}
		}

		foreach ( $updates as $plugin_name => $update_version ) {
			$args = array( 'gh', $type, 'update', $plugin_name );

			$assoc_args = array();
			if ( 'latest' !== $update_version ) {
				$assoc_args['version'] = $update_version;
			}

			// Override locale so we can skip translation updates.
			add_filter( 'locale', array( $this, 'set_locale' ) );

			WP_CLI::run_command( $args, $assoc_args );

			remove_filter( 'locale', array( $this, 'set_locale' ) );
		}

		foreach ( $notify as $notify_item => $notify_action ) {
			WP_CLI::warning( sprintf( 'The following %s has been updated and needs attention: %s. Action: %s', $type, $notify_item, $notify_action ) );
		}
	}

	/**
	 * Get all released versions for a wp.org plugin or theme (no scraping).
	 *
	 * @param 'plugin'|'theme' $type
	 * @param string           $slug  The wp.org slug.
	 * @return string[]                Versions, newest -> oldest. Empty array on failure.
	 */
	protected function wporg_get_all_versions( $type, $slug ) {
		$endpoint = ( 'plugin' === $type )
			? 'https://api.wordpress.org/plugins/info/1.2/'
			: 'https://api.wordpress.org/themes/info/1.2/';

		$action = ( 'plugin' === $type ) ? 'plugin_information' : 'theme_information';

		$args = array(
			'timeout' => 15,
			'user-agent' => 'Upgrade-Script/' . ( defined( 'WP_INSTALLING' ) ? 'cli' : 'wp' ) . '; ' . home_url( '/' ),
			'body'   => array(
				'action'  => $action,
				'request' => array(
					'slug'   => $slug,
					'fields' => array(
						'versions' => true, // this is the key bit
					),
				),
			),
		);

		$response = wp_remote_post( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return array();
		}

		$body = wp_remote_retrieve_body( $response );

		// Try JSON first (v1.2).
		$data = json_decode( $body );
		if ( ! $data ) {
			// Fallback to older serialized format (v1.1) if needed.
			$endpoint = ( 'plugin' === $type )
				? 'https://api.wordpress.org/plugins/info/1.1/'
				: 'https://api.wordpress.org/themes/info/1.1/';
			$response = wp_remote_post( $endpoint, $args );
			if ( is_wp_error( $response ) ) {
				return array();
			}
			$body = wp_remote_retrieve_body( $response );
			$data = @unserialize( $body );
		}

		if ( ! $data || empty( $data->versions ) ) {
			return array(); // Closed/no releases/etc.
		}

		// $data->versions is map: version => download_url
		$versions = array_keys( (array) $data->versions );

		// Sort using version_compare, newest first.
		usort(
			$versions,
			static function ( $a, $b ) {
				return version_compare( $b, $a ); // reverse
			}
		);

		return $versions;
	}

	/**
	 * Picks the version a major update moves to: 'latest' when the available version is in the
	 * manifest's series, else the newest wordpress.org release in that series, else null.
	 *
	 * @param string $type              'plugin' or 'theme'.
	 * @param string $slug              Slug.
	 * @param string $update_series     Series from the manifest, e.g. '4.5'.
	 * @param string $available_version Version the update check offers.
	 * @return string|null
	 */
	protected function resolve_major_target( $type, $slug, $update_series, $available_version ) {
		$version_compare = $this->version_compare( $available_version, $update_series );

		if ( ! $version_compare['is_major_update'] ) {
			return 'latest';
		}

		foreach ( $this->wporg_get_all_versions( $type, $slug ) as $v ) {
			$v_version_compare = $this->version_compare( $v, $update_series );

			if ( ! $v_version_compare['is_major_update'] ) {
				return $v;
			}
		}

		return null;
	}

	/**
	 * Whether a slug is part of a linked update chain.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Slug.
	 * @param string $role 'leader', 'follower' or 'any'.
	 * @return bool
	 */
	protected function is_linked( $type, $slug, $role = 'any' ) {
		if ( 'plugin' !== $type ) {
			return false;
		}

		foreach ( $this->linked_updates as $leader => $link ) {
			if ( 'follower' !== $role && $slug === $leader ) {
				return true;
			}
			if ( 'leader' !== $role && $slug === $link['follower'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Adds each follower to the major update manifest when its leader is in it, or when the
	 * follower itself has a major update visible from its check site.
	 *
	 * @param array $updates Manifest items for plugins, keyed by slug.
	 * @return array
	 */
	protected function add_linked_followers_to_manifest( $updates ) {
		foreach ( $this->linked_updates as $leader => $link ) {
			$follower = $link['follower'];

			if ( in_array( $follower, $this->update_blacklist['plugin'], true ) ) {
				continue;
			}

			$licence = $this->check_linked_licence( $link );
			if ( 'valid' !== $licence ) {
				WP_CLI::warning( sprintf( '%s licence on %s is not usable (%s). %s cannot be updated, and %s is held to the series %s is tested with.', $follower, $link['check_url'], $licence, $follower, $leader, $follower ) );
			}

			$follower_update = 'valid' === $licence ? $this->get_linked_follower_update( $link ) : null;
			$follower_major  = $follower_update && $this->version_compare( $follower_update['update_version'], $follower_update['version'] )['is_major_update'];

			if ( ! isset( $updates[ $leader ] ) && ! $follower_major ) {
				continue;
			}

			$updates[ $follower ] = array(
				'name'          => $follower,
				'title'         => $follower_update ? $follower_update['title'] : $follower,
				'update_series' => isset( $updates[ $leader ] ) ? sprintf( 'follows %s', $updates[ $leader ]['title'] ) : $this->version_compare( $follower_update['update_version'], '0' )['update_series'],
			);
		}

		return $updates;
	}

	/**
	 * Runs each linked chain: leader first, then follower from its check site.
	 *
	 * @param string $run      'minor' or 'major'.
	 * @param array  $manifest Major update manifest items for plugins, keyed by slug (objects).
	 */
	protected function process_linked_updates( $run, $manifest ) {
		$this->maybe_register_gh_command();

		$failures = array();
		foreach ( $this->linked_updates as $leader => $link ) {
			$failure = $this->process_linked_update( $run, $leader, $link, $manifest );
			if ( $failure ) {
				$failures[] = $failure;
			}
		}

		if ( $failures ) {
			WP_CLI::error( implode( "\n", $failures ) );
		}
	}

	/**
	 * Runs one linked chain. Returns an error message when the leader ends up past the
	 * follower's tested series, or null.
	 *
	 * @param string $run      'minor' or 'major'.
	 * @param string $leader   Leader slug.
	 * @param array  $link     Entry from $linked_updates.
	 * @param array  $manifest Major update manifest items for plugins, keyed by slug.
	 * @return string|null
	 */
	protected function process_linked_update( $run, $leader, $link, $manifest ) {
		$follower = $link['follower'];

		WP_CLI::log( sprintf( 'Linked update: %s, then %s (checked from %s).', $leader, $follower, $link['check_url'] ) );

		$licence = $this->check_linked_licence( $link );
		if ( 'valid' !== $licence ) {
			WP_CLI::warning( sprintf( '%s licence on %s is not usable (%s). %s will not be updated, and %s is held to the series %s is tested with.', $follower, $link['check_url'], $licence, $follower, $leader, $follower ) );
		}

		// Leader, from the main site's update list.
		if ( ! in_array( $leader, $this->update_blacklist['plugin'], true ) ) {
			$available = $this->get_available_updates_for_type( 'plugin' );
			$target    = null;

			if ( is_array( $available ) && isset( $available[ $leader ] ) ) {
				$installed = $available[ $leader ]['version'];
				$offered   = $available[ $leader ]['update_version'];

				if ( 'minor' === $run ) {
					if ( ! $this->version_compare( $offered, $installed )['is_major_update'] ) {
						$target = 'latest';
					}
				} elseif ( isset( $manifest[ $leader ] ) ) {
					$target = $this->resolve_major_target( 'plugin', $leader, $manifest[ $leader ]->update_series, $offered );
				}

				if ( null !== $target ) {
					$target_version = 'latest' === $target ? $offered : $target;
					$tested         = $this->get_linked_tested_version( $link );

					if ( '' === $tested ) {
						WP_CLI::warning( sprintf( 'Holding %s at %s: %s has no "%s" header.', $leader, $installed, $follower, $link['tested_header'] ) );
						$target = null;
					} elseif ( $this->series_exceeds( $target_version, $tested ) && 'valid' !== $licence ) {
						WP_CLI::warning( sprintf( 'Holding %s at %s: %s is past the %s series that %s is tested with, and %s cannot be updated (%s).', $leader, $installed, $target_version, $this->version_compare( $tested, '0' )['update_series'], $follower, $follower, $licence ) );
						$target = null;
					}
				}
			}

			if ( null !== $target ) {
				add_filter( 'locale', array( $this, 'set_locale' ) );
				WP_CLI::run_command( array( 'gh', 'plugin', 'update', $leader ), 'latest' === $target ? array() : array( 'version' => $target ) );
				remove_filter( 'locale', array( $this, 'set_locale' ) );
			}
		}

		// Follower, from its check site, in a new process so the new leader code loads.
		if ( 'valid' === $licence && ! in_array( $follower, $this->update_blacklist['plugin'], true ) ) {
			$follower_update = $this->get_linked_follower_update( $link );

			if ( ! $follower_update ) {
				WP_CLI::log( sprintf( 'No %s update offered on %s.', $follower, $link['check_url'] ) );
			} elseif ( 'minor' === $run && $this->version_compare( $follower_update['update_version'], $follower_update['version'] )['is_major_update'] ) {
				WP_CLI::log( sprintf( 'Leaving %s %s -> %s for the major release.', $follower, $follower_update['version'], $follower_update['update_version'] ) );
			} else {
				$result = WP_CLI::runcommand(
					sprintf( 'gh plugin update %s --url=%s', escapeshellarg( $follower ), escapeshellarg( $link['check_url'] ) ),
					array(
						'return'     => 'all',
						'launch'     => true,
						'exit_error' => false,
					)
				);
				WP_CLI::log( trim( $result->stdout ) );
				if ( 0 !== (int) $result->return_code ) {
					WP_CLI::warning( sprintf( '%s update failed: %s', $follower, trim( $result->stderr ) ) );
				}
			}
		}

		// The leader must not end up past what the follower is tested with.
		$leader_version = $this->get_plugin_file_header( $link['leader_file'], 'Version' );
		$tested         = $this->get_linked_tested_version( $link );

		if ( '' !== $tested && $this->series_exceeds( $leader_version, $tested ) ) {
			return sprintf(
				'%s is now %s, but %s is tested only with %s. Update %s by hand, or revert the %s commit (%s) before release.',
				$leader,
				$leader_version,
				$follower,
				$tested,
				$follower,
				$leader,
				$this->get_last_commit_for( 'wp-content/plugins/' . dirname( $link['leader_file'] ) )
			);
		}

		return null;
	}

	/**
	 * Runs the link's licence check on its check site.
	 *
	 * @param array $link Entry from $linked_updates.
	 * @return string 'valid', or the reason it is not.
	 */
	protected function check_linked_licence( $link ) {
		$result = WP_CLI::runcommand(
			sprintf( 'eval %s --url=%s', escapeshellarg( $link['licence_check'] ), escapeshellarg( $link['check_url'] ) ),
			array(
				'return'     => 'all',
				'launch'     => true,
				'exit_error' => false,
			)
		);

		if ( 0 !== (int) $result->return_code ) {
			return 'check failed: ' . trim( strtok( (string) $result->stderr, "\n" ) );
		}

		// Keep the last line: plugins can print notices before it.
		$lines = preg_split( '/\R/', trim( $result->stdout ) );

		return '' === end( $lines ) ? 'no answer' : end( $lines );
	}

	/**
	 * Asks the follower's check site whether an update is offered.
	 *
	 * @param array $link Entry from $linked_updates.
	 * @return array|null name, title, version and update_version, or null when none is offered.
	 */
	protected function get_linked_follower_update( $link ) {
		$opts = array(
			'return'     => 'all',
			'launch'     => true,
			'exit_error' => false,
		);
		$url  = escapeshellarg( $link['check_url'] );

		WP_CLI::runcommand( sprintf( 'transient delete update_plugins --network --url=%s', $url ), $opts );

		$result = WP_CLI::runcommand( sprintf( 'plugin list --name=%s --fields=name,title,version,update_version --format=json --url=%s', escapeshellarg( $link['follower'] ), $url ), $opts );
		$rows   = json_decode( trim( $result->stdout ), true );

		if ( empty( $rows[0]['update_version'] ) ) {
			return null;
		}

		return $rows[0];
	}

	/**
	 * Reads the leader series the follower declares it is tested with, from the file on disk.
	 *
	 * @param array $link Entry from $linked_updates.
	 * @return string Version, or '' when the header is missing.
	 */
	protected function get_linked_tested_version( $link ) {
		return $this->get_plugin_file_header( $link['follower_file'], $link['tested_header'] );
	}

	/**
	 * Reads one header from a plugin's main file on disk.
	 *
	 * @param string $file   Plugin basename, e.g. 'elementor/elementor.php'.
	 * @param string $header Header name.
	 * @return string
	 */
	protected function get_plugin_file_header( $file, $header ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( ! file_exists( $path ) ) {
			return '';
		}

		$data = get_file_data( $path, array( 'value' => $header ) );

		return trim( (string) $data['value'] );
	}

	/**
	 * Whether a version's x.y series is past another version's x.y series.
	 *
	 * @param string $version Version to test.
	 * @param string $limit   Version whose series is the limit.
	 * @return bool
	 */
	protected function series_exceeds( $version, $limit ) {
		$v = array_map( 'intval', array_pad( explode( '.', $version ), 2, '0' ) );
		$l = array_map( 'intval', array_pad( explode( '.', $limit ), 2, '0' ) );

		return $v[0] > $l[0] || ( $v[0] === $l[0] && $v[1] > $l[1] );
	}

	/**
	 * Short hash and subject of the last commit touching a path, for revert instructions.
	 *
	 * @param string $path Path relative to the repo root.
	 * @return string
	 */
	protected function get_last_commit_for( $path ) {
		$dir = defined( 'WP_CLI_GIT_HELPER_REPO_ROOT' ) ? WP_CLI_GIT_HELPER_REPO_ROOT : ABSPATH;
		$out = shell_exec( sprintf( 'git -C %s log -1 --format=%s -- %s 2>/dev/null', escapeshellarg( $dir ), escapeshellarg( '%h %s' ), escapeshellarg( $path ) ) );

		return trim( (string) $out ) ?: 'unknown';
	}

	/**
	 * Check for updates to themes and plugins that don't come from wordpress.org.
	 *
	 * Compares installed versions against the vendors' public version feeds (see
	 * $external_update_sources). Nothing is updated: available updates must be downloaded
	 * by hand. Also run at the end of prepare_major_update.
	 */
	public function check_external_updates( $args = array(), $assoc_args = array() ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		WP_CLI::log( 'Checking for updates to items not hosted on wordpress.org...' );

		$rows         = array();
		$failed       = array();
		$update_count = array();

		foreach ( $this->external_update_sources as $source => $config ) {
			$installed = array();
			foreach ( $config['slugs'] as $slug ) {
				$version = $this->get_installed_version( $config['type'], $slug );
				if ( null === $version ) {
					$rows[] = array(
						'name'      => $slug,
						'source'    => $config['label'],
						'installed' => '-',
						'available' => '-',
						'status'    => 'not installed',
					);
					continue;
				}
				$installed[ $slug ] = $version;
			}

			if ( empty( $installed ) ) {
				continue;
			}

			$method    = 'fetch_external_versions_' . str_replace( '-', '_', $source );
			$available = $this->$method( $installed );

			foreach ( $installed as $slug => $installed_version ) {
				if ( is_wp_error( $available ) ) {
					$status            = 'check failed';
					$available_version = '?';
				} elseif ( empty( $available[ $slug ] ) ) {
					$status            = 'not found in feed';
					$available_version = '?';
				} else {
					$available_version = $available[ $slug ];
					if ( version_compare( $this->normalize_external_version( $available_version ), $this->normalize_external_version( $installed_version ), '>' ) ) {
						$status = 'UPDATE AVAILABLE';
						$update_count[ $source ] = isset( $update_count[ $source ] ) ? $update_count[ $source ] + 1 : 1;
					} else {
						$status = 'up to date';
					}
				}

				$rows[] = array(
					'name'      => $slug,
					'source'    => $config['label'],
					'installed' => $installed_version,
					'available' => $available_version,
					'status'    => $status,
				);
			}

			if ( is_wp_error( $available ) ) {
				$failed[ $source ] = $available->get_error_message();
			}
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'source', 'installed', 'available', 'status' ) );

		foreach ( $update_count as $source => $count ) {
			$config = $this->external_update_sources[ $source ];
			WP_CLI::warning( sprintf( '%d %s update(s) available. Download from %s', $count, $config['label'], $config['get_from'] ) );
		}

		foreach ( $failed as $source => $message ) {
			$config = $this->external_update_sources[ $source ];
			WP_CLI::warning( sprintf( 'Could not check %s (%s). Check %s by hand.', $config['label'], $message, $config['get_from'] ) );
		}

		foreach ( $this->manual_update_checks as $message ) {
			WP_CLI::log( 'Check by hand: ' . $message );
		}
	}

	/**
	 * Installed version of a theme or plugin, or null if it isn't installed.
	 *
	 * @param string $type 'theme' or 'plugin'.
	 * @param string $slug Directory name.
	 * @return string|null
	 */
	protected function get_installed_version( $type, $slug ) {
		if ( 'theme' === $type ) {
			$theme = wp_get_theme( $slug );
			return $theme->exists() ? trim( $theme->get( 'Version' ) ) : null;
		}

		$plugins = get_plugins();
		if ( isset( $plugins[ "$slug/$slug.php" ] ) ) {
			return trim( $plugins[ "$slug/$slug.php" ]['Version'] );
		}
		foreach ( $plugins as $file => $data ) {
			if ( 0 === strpos( $file, "$slug/" ) ) {
				return trim( $data['Version'] );
			}
		}

		return null;
	}

	/**
	 * Strip vendor suffixes such as '-wpcom' so versions compare numerically.
	 */
	protected function normalize_external_version( $version ) {
		return preg_replace( '/-wpcom$/', '', trim( $version ) );
	}

	/**
	 * GET a URL and return its body, or a WP_Error.
	 */
	protected function fetch_external_url( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 30 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'http_error', sprintf( 'HTTP %d from %s', $code, $url ) );
		}

		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Versions from the Version: header of each theme's style.css in the wpcom-themes SVN repo.
	 */
	protected function fetch_external_versions_wpcom_svn( $installed ) {
		$versions = array();
		foreach ( array_keys( $installed ) as $slug ) {
			$body = $this->fetch_external_url( 'https://wpcom-themes.svn.automattic.com/' . rawurlencode( $slug ) . '/style.css' );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			if ( preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $body, $matches ) ) {
				$versions[ $slug ] = trim( $matches[1] );
			}
		}
		return $versions;
	}

	/**
	 * Versions from the top entry of each product's woocommerce.com changelog.
	 */
	protected function fetch_external_versions_woocommerce( $installed ) {
		$versions = array();
		foreach ( array_keys( $installed ) as $slug ) {
			$body = $this->fetch_external_url( 'https://woocommerce.com/changelogs/' . rawurlencode( $slug ) . '/changelog.txt' );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			if ( preg_match( '/version\s+([0-9]+(?:\.[0-9]+)+)/i', $body, $matches ) ) {
				$versions[ $slug ] = $matches[1];
			}
		}
		return $versions;
	}

	/**
	 * Versions from Themify's versions.xml, the feed its own updater reads.
	 */
	protected function fetch_external_versions_themify( $installed ) {
		$body = $this->fetch_external_url( 'https://themify.me/versions/versions.xml' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$xml = simplexml_load_string( $body );
		if ( false === $xml ) {
			return new WP_Error( 'bad_xml', 'Could not parse versions.xml' );
		}

		$versions = array();
		foreach ( $xml->version as $version ) {
			$name = (string) $version['name'];
			if ( isset( $installed[ $name ] ) && 'theme' === (string) $version['type'] ) {
				$versions[ $name ] = trim( (string) $version );
			}
		}
		return $versions;
	}

	/**
	 * Versions from the Elegant Themes update API, which answers without credentials.
	 *
	 * The API lists only themes that are out of date, so a theme it leaves out is current.
	 */
	protected function fetch_external_versions_elegantthemes( $installed ) {
		$response = wp_remote_post(
			'https://www.elegantthemes.com/api/api.php',
			array(
				'timeout' => 30,
				'body'    => array(
					'action'           => 'check_theme_updates',
					'installed_themes' => $installed,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'http_error', sprintf( 'HTTP %d from the Elegant Themes API', wp_remote_retrieve_response_code( $response ) ) );
		}

		$data = @unserialize( wp_remote_retrieve_body( $response ), array( 'allowed_classes' => false ) );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'bad_response', 'Unexpected response from the Elegant Themes API' );
		}

		$versions = $installed;
		foreach ( $installed as $slug => $version ) {
			if ( isset( $data[ $slug ]['new_version'] ) ) {
				$versions[ $slug ] = $data[ $slug ]['new_version'];
			}
		}
		return $versions;
	}

	/**
	 * Latest Gravity Forms version, from the top heading of its public changelog.
	 */
	protected function fetch_external_versions_gravityforms( $installed ) {
		$body = $this->fetch_external_url( 'https://docs.gravityforms.com/gravityforms-change-log/' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		if ( ! preg_match( '/<h[1-4][^>]*>\s*(?:<[^>]+>\s*)*([0-9]+(?:\.[0-9]+)+)/', $body, $matches ) ) {
			return new WP_Error( 'bad_response', 'Could not find a version in the changelog' );
		}

		return array( 'gravityforms' => $matches[1] );
	}

	public function set_locale( $locale ) {
		return 'en_US';
	}

	/**
	 * Change a site's domain.
	 *
	 * ## OPTIONS
	 *
	 * --from=<from>
	 * : The current domain of the site being changed.
	 *
	 * --to=<date>
	 * : The domain that the site is being changed to.
	 *
	 * [--dry-run]
	 * : Whether this should be a dry run.
	 */
	public function change_domain( $args, $assoc_args ) {
		global $wpdb;

		if ( empty( $assoc_args['from'] ) || empty( $assoc_args['to'] ) ) {
			WP_CLI::error( "The 'from' and 'to' parameters are required." );
			return;
		}

		$from_domain = $assoc_args['from'];
		$to_domain   = $assoc_args['to'];

		$from_site = get_site_by_path( $from_domain, '/' );
		if ( ! $from_site ) {
			WP_CLI::error( sprintf( 'No site with the domain %s was found. Aborting.', $from_domain ) );
			return;
		}

		$to_site = get_site_by_path( $to_domain, '/' );
		if ( $to_site ) {
			WP_CLI::error( sprintf( 'An existing site was found with the domain %s. Aborting.', $to_domain ) );
		}

		// Blog-specific tables first.
		$base_args = array( 'search-replace', $from_domain, $to_domain );
		$base_assoc_args = array( 'skip-columns' => 'guid', 'precise' => 1, 'all-tables' => 1 );
		if ( isset( $assoc_args['dry-run'] ) ) {
			$base_assoc_args['dry-run'] = 1;
		}

		$blog_tables = $wpdb->get_col( "SHOW TABLES LIKE '" . like_escape( $wpdb->get_blog_prefix( $from_site->blog_id ) ) . "%'" );
		$_args = array_merge( $base_args, $blog_tables );
		$_assoc_args = $base_assoc_args;

		WP_CLI::run_command( $_args, $_assoc_args );

		// Global tables next.
		$global_tables = array_merge( $wpdb->global_tables, $wpdb->ms_global_tables );
		foreach ( $global_tables as &$global_table ) {
			$global_table = $wpdb->base_prefix . $global_table;
		}

		if ( function_exists( 'buddypress' ) ) {
			$bp_prefix = bp_core_get_table_prefix() . 'bp_';
			$bp_prefix = esc_sql( $bp_prefix ); // just in case....
			$bp_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s%', $bp_prefix ) );

			if ( $bp_tables ) {
				$global_tables = array_merge( $global_tables, $bp_tables );
			}
		}

		$_args = array_merge( $base_args, $global_tables );
		$_assoc_args = $base_assoc_args;

		WP_CLI::run_command( $_args, $_assoc_args );

		WP_CLI::success( 'Domains switched!' );
		WP_CLI::error( 'wp-cli cannot flush site caches, so make sure to do it yourself!' );
	}

	/**
	 * Set up the update blacklist, based on arguments passed to the command.
	 *
	 * @param array $assoc_args Associative argument array.
	 * @param string $type Type of update. 'major' or 'minor'.
	 */
	protected function set_up_blacklist( $assoc_args, $type ) {
		if ( isset( $assoc_args['exclude-plugins'] ) ) {
			$this->update_blacklist['plugin'] = array_filter( explode( ',', $assoc_args['exclude-plugins'] ) );
		} else {
			$this->update_blacklist['plugin'] = $this->do_not_update['plugin'];
		}

		if ( isset( $assoc_args['exclude-themes'] ) ) {
			$this->update_blacklist['theme'] = array_filter( explode( ',', $assoc_args['exclude-themes'] ) );
		} else {
			$this->update_blacklist['theme'] = $this->do_not_update['theme'];
		}

		if ( 'major' === $type ) {
			$this->update_blacklist['plugin'] = array_merge( $this->update_blacklist['plugin'], $this->do_not_update_major['plugin'] );
			$this->update_blacklist['theme'] = array_merge( $this->update_blacklist['theme'], $this->do_not_update_major['theme'] );
		}
	}

	protected function maybe_register_gh_command() {
		$root = WP_CLI::get_root_command();
		$commands = $root->get_subcommands();
		if ( ! isset( $commands['gh'] ) ) {
			WP_CLI::add_command( 'gh', '\boonebgorges\WPCLIGitHelper\Command' );
		}
	}
}
