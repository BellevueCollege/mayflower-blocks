<?php
/**
 * Authorization spec for the TablePress post type REST routes.
 *
 * These tests boot the WordPress and TablePress versions this run read, with this
 * plugin active on a supported theme. They fail while a logged-out request can
 * read table titles, descriptions, or cell JSON, and they pass once those reads
 * are limited to users who can edit posts or edit TablePress tables.
 *
 * Run from the repository root:
 *   php tests/tablepress-rest-authorization.php
 *
 * @package MayflowerBlocks
 */

declare(strict_types=1);

const WORDPRESS_VERSION = '7.1.5';
const TABLEPRESS_VERSION = '3.5';
const SQLITE_PLUGIN_VERSION = '3.1.3';
const COLLECTION_PAGE_SIZE = 100;
const SINGLE_PAGE_SIZE = 1;
const SECOND_PAGE = 2;
const DENIED_STATUS_MINIMUM = 400;
const SUCCESS_STATUS = 200;
const SERVER_START_ATTEMPTS = 50;
const SERVER_POLL_MICROSECONDS = 100000;

/**
 * Runs the authorization spec against a temporary WordPress site.
 *
 * @return int Process exit status.
 */
function run_tablepress_rest_authorization_tests(): int {
	$paths = prepare_wordpress_site();
	$port = reserve_local_port();
	configure_site_urls( $paths['site'], $port );
	$state = seed_tables( $paths['site'] );
	$failures = assert_role_reads_match_edit_capability( $paths['site'], $state );
	$server = start_http_server( $paths['site'], $port );

	try {
		$failures = array_merge( $failures, assert_anonymous_http_reads_are_denied( $port, $state ) );
		$failures = array_merge( $failures, assert_public_pages_hide_unpublished_cells( $port, $state ) );
	} finally {
		stop_http_server( $server );
	}

	return report_results( $failures );
}

/**
 * Downloads pinned dependencies and installs a fresh site.
 *
 * Mayflower is activated before TablePress. Both plugins hook init at the
 * default priority, so this order registers the REST filter before TablePress
 * registers tablepress_table. That is the order in which the block editor's
 * table list request can succeed.
 *
 * @return array{cache: string, site: string}
 */
function prepare_wordpress_site(): array {
	$cache = sys_get_temp_dir() . '/mayflower-blocks-rest-cache';
	$site = sys_get_temp_dir() . '/mayflower-blocks-rest-site';
	ensure_cached_package( $cache, 'wordpress-' . WORDPRESS_VERSION . '.tar.gz', 'https://wordpress.org/wordpress-' . WORDPRESS_VERSION . '.tar.gz' );
	ensure_cached_package( $cache, 'tablepress.' . TABLEPRESS_VERSION . '.zip', 'https://downloads.wordpress.org/plugin/tablepress.' . TABLEPRESS_VERSION . '.zip' );
	ensure_cached_package(
		$cache,
		'sqlite-database-integration.' . SQLITE_PLUGIN_VERSION . '.zip',
		'https://downloads.wordpress.org/plugin/sqlite-database-integration.' . SQLITE_PLUGIN_VERSION . '.zip'
	);
	extract_cached_packages( $cache );

	if ( file_exists( $site ) ) {
		remove_directory( $site );
	}
	copy_directory( $cache . '/wordpress', $site );
	copy_directory( $cache . '/tablepress', $site . '/wp-content/plugins/tablepress' );
	copy_directory( $cache . '/sqlite-database-integration', $site . '/wp-content/plugins/sqlite-database-integration' );
	copy( $cache . '/sqlite-database-integration/db.copy', $site . '/wp-content/db.php' );
	link_plugin_under_test( $site );
	write_supported_theme( $site );
	write_wp_config( $site );
	write_router( $site );
	run_wordpress_script( $site, 'install' );
	run_wordpress_script( $site, 'activate' );

	return array(
		'cache' => $cache,
		'site'  => $site,
	);
}

/**
 * Downloads a public package once into the local cache.
 *
 * @param string $cache Directory for downloaded archives.
 * @param string $filename Archive file name.
 * @param string $url Public release URL.
 */
function ensure_cached_package( string $cache, string $filename, string $url ): void {
	if ( ! is_dir( $cache ) && ! mkdir( $cache, 0777, true ) && ! is_dir( $cache ) ) {
		throw new RuntimeException( 'Could not create the test cache.' );
	}
	$destination = $cache . '/' . $filename;
	if ( file_exists( $destination ) ) {
		return;
	}
	$command = 'curl -fsSL -o ' . escapeshellarg( $destination ) . ' ' . escapeshellarg( $url );
	execute_command( $command, 'Download failed for ' . $filename );
}

/**
 * Extracts the cached WordPress, TablePress, and SQLite plugin archives.
 *
 * @param string $cache Cache directory.
 */
function extract_cached_packages( string $cache ): void {
	if ( ! is_dir( $cache . '/wordpress' ) ) {
		execute_command( 'tar -xzf ' . escapeshellarg( $cache . '/wordpress-' . WORDPRESS_VERSION . '.tar.gz' ) . ' -C ' . escapeshellarg( $cache ), 'Could not extract WordPress.' );
	}
	if ( ! is_dir( $cache . '/tablepress' ) ) {
		execute_command( 'unzip -q ' . escapeshellarg( $cache . '/tablepress.' . TABLEPRESS_VERSION . '.zip' ) . ' -d ' . escapeshellarg( $cache ), 'Could not extract TablePress.' );
	}
	if ( ! is_dir( $cache . '/sqlite-database-integration' ) ) {
		execute_command(
			'unzip -q ' . escapeshellarg( $cache . '/sqlite-database-integration.' . SQLITE_PLUGIN_VERSION . '.zip' ) . ' -d ' . escapeshellarg( $cache ),
			'Could not extract the SQLite integration plugin.'
		);
	}
}

/**
 * Symlinks this repository into the deployed plugin directory.
 *
 * @param string $site WordPress root.
 */
function link_plugin_under_test( string $site ): void {
	$target = dirname( __DIR__ );
	$link = $site . '/wp-content/plugins/mayflower-blocks-g4';
	if ( ! symlink( $target, $link ) ) {
		throw new RuntimeException( 'Could not link the plugin under test.' );
	}
}

/**
 * Creates the minimum theme whose name enables this plugin.
 *
 * @param string $site WordPress root.
 */
function write_supported_theme( string $site ): void {
	$theme = $site . '/wp-content/themes/mayflower-g4';
	if ( ! mkdir( $theme, 0777, true ) && ! is_dir( $theme ) ) {
		throw new RuntimeException( 'Could not create the test theme.' );
	}
	file_put_contents( $theme . '/style.css', "/*\nTheme Name: Mayflower G4\n*/\n" );
	file_put_contents(
		$theme . '/index.php',
		"<?php\nif ( have_posts() ) {\n\twhile ( have_posts() ) {\n\t\tthe_post();\n\t\tthe_content();\n\t}\n}\n"
	);
}

/**
 * Writes a wp-config.php that loads the SQLite drop-in.
 *
 * @param string $site WordPress root.
 */
function write_wp_config( string $site ): void {
	$config = <<<'PHP'
<?php
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'placeholder' );
define( 'DB_PASSWORD', 'placeholder' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'placeholder' );
define( 'SECURE_AUTH_KEY', 'placeholder' );
define( 'LOGGED_IN_KEY', 'placeholder' );
define( 'NONCE_KEY', 'placeholder' );
define( 'AUTH_SALT', 'placeholder' );
define( 'SECURE_AUTH_SALT', 'placeholder' );
define( 'LOGGED_IN_SALT', 'placeholder' );
define( 'NONCE_SALT', 'placeholder' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP;
	file_put_contents( $site . '/wp-config.php', $config );
}

/**
 * Writes the router used by PHP's built-in server.
 *
 * @param string $site WordPress root.
 */
function write_router( string $site ): void {
	$router = <<<'PHP'
<?php
$uri = urldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
$file = __DIR__ . $uri;
if ( '/' !== $uri && is_file( $file ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require __DIR__ . '/index.php';
PHP;
	file_put_contents( $site . '/router.php', $router );
}

/**
 * Points the site at the local server and flushes permalinks.
 *
 * @param string $site WordPress root.
 * @param int    $port Local port.
 */
function configure_site_urls( string $site, int $port ): void {
	$origin = 'http://127.0.0.1:' . $port;
	$script = '$origin = ' . var_export( $origin, true ) . ';'
		. 'update_option( "siteurl", $origin );'
		. 'update_option( "home", $origin );'
		. 'update_option( "permalink_structure", "/%postname%/" );'
		. 'flush_rewrite_rules( false );';
	run_wordpress_script( $site, 'eval', $script );
}

/**
 * Creates one embedded table and one table that no public page contains.
 *
 * @param string $site WordPress root.
 * @return array<string, mixed>
 */
function seed_tables( string $site ): array {
	$state_path = state_path();
	$script = 'seed_tablepress_tables( ' . var_export( $state_path, true ) . ' );';
	run_wordpress_script( $site, 'seed', $script );
	$state = json_decode( (string) file_get_contents( $state_path ), true );
	if ( ! is_array( $state ) ) {
		throw new RuntimeException( 'The table seed did not write its state.' );
	}
	return $state;
}

/**
 * @return string Absolute path of the seed state file, outside the web root.
 */
function state_path(): string {
	return sys_get_temp_dir() . '/mayflower-blocks-rest-state.json';
}

/**
 * Requests every anonymous read the open route exposes.
 *
 * @param int                  $port Local server port.
 * @param array<string, mixed> $state Seeded table identifiers and markers.
 * @return string[] Failure messages.
 */
function assert_anonymous_http_reads_are_denied( int $port, array $state ): array {
	$origin = 'http://127.0.0.1:' . $port;
	$markers = secret_markers( $state );
	$failures = array();
	$reads = array(
		'anonymous collection' => '/wp-json/wp/v2/tablepress_table?per_page=' . COLLECTION_PAGE_SIZE,
		'anonymous plain permalink collection' => '/index.php?rest_route=/wp/v2/tablepress_table&per_page=' . COLLECTION_PAGE_SIZE,
		'anonymous second page' => '/wp-json/wp/v2/tablepress_table?per_page=' . SINGLE_PAGE_SIZE . '&page=' . SECOND_PAGE,
		'anonymous embedded table' => '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'],
		'anonymous unembedded table' => '/wp-json/wp/v2/tablepress_table/' . $state['unembedded_post_id'],
		'anonymous revisions' => '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'] . '/revisions',
		'anonymous revision item' => '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'] . '/revisions/' . $state['revision_id'],
		'anonymous autosaves' => '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'] . '/autosaves',
	);

	foreach ( $reads as $name => $path ) {
		$response = http_request( $origin . $path );
		$failures = array_merge( $failures, assert_read_denied( $name, $response, $markers ) );
	}

	$before = (int) $state['table_count'];
	$create = http_request(
		$origin . '/wp-json/wp/v2/tablepress_table',
		'POST',
		'{"title":"Injected table"}'
	);
	$failures = array_merge( $failures, assert_read_denied( 'anonymous create', $create, $markers ) );
	$update = http_request(
		$origin . '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'],
		'POST',
		'{"title":"Replaced table"}'
	);
	$failures = array_merge( $failures, assert_read_denied( 'anonymous update', $update, $markers ) );
	$delete = http_request(
		$origin . '/wp-json/wp/v2/tablepress_table/' . $state['embedded_post_id'] . '?force=true',
		'DELETE'
	);
	$failures = array_merge( $failures, assert_read_denied( 'anonymous delete', $delete, $markers ) );
	$after = count_tables_over_http( $origin );
	if ( null !== $after && $after !== $before ) {
		$failures[] = 'anonymous write changed the published table count from ' . $before . ' to ' . $after;
	}

	return $failures;
}

/**
 * Confirms the public page does not already contain the hidden or unembedded cells.
 *
 * @param int                  $port Local server port.
 * @param array<string, mixed> $state Seeded markers and page paths.
 * @return string[] Failure messages.
 */
function assert_public_pages_hide_unpublished_cells( int $port, array $state ): array {
	$origin = 'http://127.0.0.1:' . $port;
	$failures = array();
	$embedded = http_request( $origin . $state['embedded_page_path'] );
	$plain = http_request( $origin . $state['plain_page_path'] );

	if ( SUCCESS_STATUS !== $embedded['status'] ) {
		$failures[] = 'public embedded page status ' . $embedded['status'];
	}
	if ( ! str_contains( $embedded['body'], (string) $state['visible_marker'] ) ) {
		$failures[] = 'public embedded page did not render the visible cell';
	}
	foreach ( array( 'embedded page', 'plain page' ) as $index => $name ) {
		$body = 0 === $index ? $embedded['body'] : $plain['body'];
		foreach ( secret_markers( $state ) as $marker ) {
			if ( str_contains( $body, $marker ) ) {
				$failures[] = $name . ' published a private table marker';
			}
		}
	}

	return $failures;
}

/**
 * Checks readers with and without table-editing access.
 *
 * @param string               $site WordPress root.
 * @param array<string, mixed> $state Seeded post ids and markers.
 * @return string[] Failure messages.
 */
function assert_role_reads_match_edit_capability( string $site, array $state ): array {
	$result_path = sys_get_temp_dir() . '/mayflower-blocks-rest-roles.json';
	$script = 'assert_tablepress_role_reads( ' . var_export( state_path(), true ) . ', ' . var_export( $result_path, true ) . ' );';
	run_wordpress_script( $site, 'roles', $script );
	$failures = json_decode( (string) file_get_contents( $result_path ), true );
	if ( ! is_array( $failures ) ) {
		return array( 'role checks did not report a result' );
	}
	return $failures;
}

/**
 * @param array<string, mixed> $state Seeded markers.
 * @return string[] Markers that must not be returned to an unauthorized reader.
 */
function secret_markers( array $state ): array {
	return array(
		(string) $state['embedded_hidden_marker'],
		(string) $state['embedded_title'],
		(string) $state['embedded_description'],
		(string) $state['unembedded_hidden_marker'],
		(string) $state['unembedded_title'],
		(string) $state['unembedded_description'],
		(string) $state['previous_hidden_marker'],
	);
}

/**
 * @param string               $name Assertion name.
 * @param array{status: int, body: string} $response HTTP or REST response.
 * @param string[]             $markers Private values.
 * @return string[] Failure messages.
 */
function assert_read_denied( string $name, array $response, array $markers ): array {
	$failures = array();
	if ( $response['status'] < DENIED_STATUS_MINIMUM ) {
		$failures[] = $name . ' returned status ' . $response['status'];
	}
	foreach ( $markers as $marker ) {
		if ( '' !== $marker && str_contains( $response['body'], $marker ) ) {
			$failures[] = $name . ' included private table data';
		}
	}
	return $failures;
}

/**
 * Counts tables only when the collection is readable.
 *
 * A denied collection cannot change the count, so the caller keeps the seeded count.
 *
 * @param string $origin Server origin.
 * @return int|null Table count when the collection is readable, otherwise null.
 */
function count_tables_over_http( string $origin ): ?int {
	$response = http_request( $origin . '/wp-json/wp/v2/tablepress_table?per_page=' . COLLECTION_PAGE_SIZE );
	if ( SUCCESS_STATUS !== $response['status'] ) {
		return null;
	}
	$decoded = json_decode( $response['body'], true );
	return is_array( $decoded ) ? count( $decoded ) : null;
}

/**
 * @param string $url Request URL.
 * @param string $method HTTP method.
 * @param string $body Optional raw body.
 * @return array{status: int, body: string}
 */
function http_request( string $url, string $method = 'GET', string $body = '' ): array {
	$temporary = tempnam( sys_get_temp_dir(), 'rest-body-' );
	$command = 'curl -sS -o ' . escapeshellarg( (string) $temporary )
		. ' -w %{http_code} -X ' . escapeshellarg( $method )
		. ' -H ' . escapeshellarg( 'Content-Type: application/json' );
	if ( '' !== $body ) {
		$command .= ' --data-binary ' . escapeshellarg( $body );
	}
	$command .= ' ' . escapeshellarg( $url );
	$status = trim( (string) shell_exec( $command ) );
	$response_body = (string) file_get_contents( (string) $temporary );
	unlink( (string) $temporary );
	return array(
		'status' => (int) $status,
		'body'   => $response_body,
	);
}

/**
 * @param string $site WordPress root.
 * @param int    $port Port to bind.
 * @return array{pid: int}
 */
function start_http_server( string $site, int $port ): array {
	$command = array( 'php', '-S', '127.0.0.1:' . $port, 'router.php' );
	$process = proc_open(
		$command,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', '/tmp/mayflower-blocks-rest-server.log', 'w' ),
			2 => array( 'file', '/tmp/mayflower-blocks-rest-server.log', 'a' ),
		),
		$pipes,
		$site
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start the test server.' );
	}
	fclose( $pipes[0] );
	$status = proc_get_status( $process );
	wait_until_server_accepts( $port );
	return array( 'pid' => (int) $status['pid'], 'process' => $process );
}

/**
 * @param int $port Server port.
 */
function wait_until_server_accepts( int $port ): void {
	$url = 'http://127.0.0.1:' . $port . '/';
	for ( $attempt = 0; $attempt < SERVER_START_ATTEMPTS; $attempt++ ) {
		$probe = @file_get_contents( $url );
		if ( false !== $probe ) {
			return;
		}
		usleep( SERVER_POLL_MICROSECONDS );
	}
	throw new RuntimeException( 'The test server did not accept connections.' );
}

/**
 * @param array{pid: int, process: resource} $server Server process.
 */
function stop_http_server( array $server ): void {
	if ( isset( $server['process'] ) && is_resource( $server['process'] ) ) {
		proc_terminate( $server['process'] );
		proc_close( $server['process'] );
	}
}

/**
 * @param string[] $failures Failure messages.
 * @return int Exit status.
 */
function report_results( array $failures ): int {
	if ( array() === $failures ) {
		echo "PASSED tablepress REST authorization\n";
		return 0;
	}
	echo "FAILED tablepress REST authorization\n";
	foreach ( $failures as $failure ) {
		echo ' - ' . $failure . "\n";
	}
	return 1;
}

/**
 * @return int Unused TCP port on localhost.
 */
function reserve_local_port(): int {
	$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error_message );
	if ( false === $socket ) {
		throw new RuntimeException( 'Could not reserve a local port.' );
	}
	$name = stream_socket_get_name( $socket, false );
	fclose( $socket );
	$port = (int) substr( (string) $name, strrpos( (string) $name, ':' ) + 1 );
	if ( $port < 1 ) {
		throw new RuntimeException( 'Could not read the reserved port.' );
	}
	return $port;
}

/**
 * @param string $site WordPress root.
 * @param string $mode install, activate, seed, roles, or eval.
 * @param string $eval Optional PHP statements for eval mode.
 */
function run_wordpress_script( string $site, string $mode, string $eval = '' ): void {
	$runner = sys_get_temp_dir() . '/mayflower-blocks-rest-runner.php';
	file_put_contents( $runner, wordpress_runner_source() );
	$command = 'php ' . escapeshellarg( $runner ) . ' ' . escapeshellarg( $site ) . ' ' . escapeshellarg( $mode );
	if ( 'eval' === $mode || 'seed' === $mode || 'roles' === $mode ) {
		$command .= ' ' . escapeshellarg( $eval );
	}
	execute_command( $command, 'WordPress ' . $mode . ' step failed.' );
}

/**
 * @param string $command Shell command.
 * @param string $message Failure message.
 */
function execute_command( string $command, string $message ): void {
	passthru( $command, $status );
	if ( 0 !== $status ) {
		throw new RuntimeException( $message );
	}
}

/**
 * @param string $path Directory to delete.
 */
function remove_directory( string $path ): void {
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $entry ) {
		if ( $entry->isLink() || $entry->isFile() ) {
			unlink( $entry->getPathname() );
		} else {
			rmdir( $entry->getPathname() );
		}
	}
	rmdir( $path );
}

/**
 * @param string $source Directory to copy.
 * @param string $destination Destination directory.
 */
function copy_directory( string $source, string $destination ): void {
	if ( ! mkdir( $destination, 0777, true ) && ! is_dir( $destination ) ) {
		throw new RuntimeException( 'Could not create ' . $destination );
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $iterator as $entry ) {
		$target = $destination . substr( $entry->getPathname(), strlen( $source ) );
		if ( $entry->isDir() ) {
			if ( ! is_dir( $target ) && ! mkdir( $target, 0777, true ) && ! is_dir( $target ) ) {
				throw new RuntimeException( 'Could not create ' . $target );
			}
			continue;
		}
		copy( $entry->getPathname(), $target );
	}
}

/**
 * PHP source for the WordPress subprocess.
 *
 * The subprocess source is kept in this test file so the spec has one entry point.
 *
 * @return string
 */
function wordpress_runner_source(): string {
	return <<<'PHP'
<?php
$site = $argv[1];
$mode = $argv[2];
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
if ( 'install' === $mode ) {
	define( 'WP_INSTALLING', true );
}
require $site . '/wp-load.php';
if ( 'install' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	add_filter( 'pre_wp_mail', '__return_true' );
	wp_install( 'Authorization Test', 'rest-admin', 'rest-admin@example.com', false, '', wp_generate_password( 24, true, true ) );
	return;
}
if ( 'activate' === $mode ) {
	switch_theme( 'mayflower-g4' );
	update_option( 'active_plugins', array( 'mayflower-blocks-g4/plugin.php', 'tablepress/tablepress.php' ) );
	return;
}
eval( $argv[3] );

function seed_tablepress_tables( $state_path ) {
	wp_set_current_user( 1 );
	$embedded = create_authorization_table( 'Embedded', true );
	$unembedded = create_authorization_table( 'Unembedded', false );
	$loaded = TablePress::$model_table->load( $embedded['table_id'] );
	$loaded['data'][2][0] = $embedded['previous_hidden_marker'];
	TablePress::$model_table->save( $loaded );
	$loaded['data'][2][0] = $embedded['hidden_marker'];
	TablePress::$model_table->save( $loaded );
	$revisions = wp_get_post_revisions( $embedded['post_id'] );
	$revision = reset( $revisions );
	if ( ! $revision ) {
		throw new RuntimeException( 'Saving the table did not create a revision.' );
	}
	$embedded_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Embedded table page', 'post_content' => '[table id=' . $embedded['table_id'] . ' /]' ) );
	$plain_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Plain page', 'post_content' => 'No table on this page.' ) );
	$state = array(
		'embedded_post_id' => $embedded['post_id'],
		'embedded_table_id' => $embedded['table_id'],
		'embedded_hidden_marker' => $embedded['hidden_marker'],
		'embedded_title' => $embedded['title'],
		'embedded_description' => $embedded['description'],
		'visible_marker' => $embedded['visible_marker'],
		'previous_hidden_marker' => $embedded['previous_hidden_marker'],
		'revision_id' => $revision ? (int) $revision->ID : 0,
		'unembedded_post_id' => $unembedded['post_id'],
		'unembedded_hidden_marker' => $unembedded['hidden_marker'],
		'unembedded_title' => $unembedded['title'],
		'unembedded_description' => $unembedded['description'],
		'embedded_page_path' => wp_parse_url( (string) get_permalink( $embedded_page ), PHP_URL_PATH ),
		'plain_page_path' => wp_parse_url( (string) get_permalink( $plain_page ), PHP_URL_PATH ),
		'table_count' => 2,
	);
	file_put_contents( $state_path, wp_json_encode( $state ) );
}

function create_authorization_table( $prefix, $with_visible_row ) {
	$suffix = wp_generate_password( 12, false, false );
	$title = $prefix . 'Title' . $suffix;
	$description = $prefix . 'Description' . $suffix;
	$visible = 'VisibleCell' . $suffix;
	$hidden = 'HiddenCell' . $suffix;
	$previous = 'PreviousHiddenCell' . $suffix;
	$template = TablePress::$model_table->get_table_template();
	$template['name'] = $title;
	$template['description'] = $description;
	$template['data'] = array( array( 'Item', 'Amount' ), array( $visible, '10' ), array( $hidden, '99999' ) );
	$template['visibility'] = array( 'rows' => array( 1, $with_visible_row ? 1 : 0, 0 ), 'columns' => array( 1, 1 ) );
	$table_id = TablePress::$model_table->add( $template );
	if ( is_wp_error( $table_id ) ) {
		throw new RuntimeException( $table_id->get_error_code() );
	}
	$option = json_decode( (string) get_option( 'tablepress_tables' ) );
	return array(
		'table_id' => (string) $table_id,
		'post_id' => (int) $option->table_post->{$table_id},
		'title' => $title,
		'description' => $description,
		'visible_marker' => $visible,
		'hidden_marker' => $hidden,
		'previous_hidden_marker' => $previous,
	);
}

function assert_tablepress_role_reads( $state_path, $result_path ) {
	$state = json_decode( (string) file_get_contents( $state_path ), true );
	$failures = array();
	$subscriber = create_role_user( 'subscriber-user', 'subscriber@example.com', 'subscriber' );
	$contributor = create_role_user( 'contributor-user', 'contributor@example.com', 'contributor' );
	add_role( 'tablepress_only', 'TablePress Only', array( 'read' => true, 'tablepress_edit_tables' => true ) );
	$tablepress_only = create_role_user( 'tablepress-only-user', 'tablepress-only@example.com', 'tablepress_only' );
	$editor = create_role_user( 'editor-user', 'editor@example.com', 'editor' );
	$failures = array_merge( $failures, expect_denied_role( $subscriber, 'subscriber', $state ) );
	$failures = array_merge( $failures, expect_allowed_role( $contributor, 'contributor', $state, 'edit_posts' ) );
	$failures = array_merge( $failures, expect_allowed_role( $tablepress_only, 'tablepress editor', $state, 'tablepress_edit_tables' ) );
	$failures = array_merge( $failures, expect_allowed_role( $editor, 'editor', $state, 'edit_posts' ) );
	file_put_contents( $result_path, wp_json_encode( $failures ) );
}

function create_role_user( $login, $email, $role ) {
	$user_id = wp_insert_user( array(
		'user_login' => $login,
		'user_pass' => wp_generate_password( 24, true, true ),
		'user_email' => $email,
		'role' => $role,
	) );
	if ( is_wp_error( $user_id ) ) {
		throw new RuntimeException( $user_id->get_error_code() );
	}
	return (int) $user_id;
}

function expect_denied_role( $user_id, $label, $state ) {
	wp_set_current_user( $user_id );
	$failures = array();
	foreach ( role_read_requests( $state ) as $name => $request ) {
		$response = rest_do_request( $request );
		$body = wp_json_encode( $response->get_data() );
		if ( $response->get_status() < 400 ) {
			$failures[] = $label . ' ' . $name . ' returned status ' . $response->get_status();
		}
		foreach ( array( $state['embedded_hidden_marker'], $state['unembedded_hidden_marker'], $state['previous_hidden_marker'] ) as $marker ) {
			if ( str_contains( (string) $body, (string) $marker ) ) {
				$failures[] = $label . ' ' . $name . ' included private table data';
			}
		}
	}
	return $failures;
}

function expect_allowed_role( $user_id, $label, $state, $capability ) {
	wp_set_current_user( $user_id );
	$failures = array();
	if ( ! current_user_can( $capability ) ) {
		$failures[] = $label . ' is missing ' . $capability;
	}
	$request = new WP_REST_Request( 'GET', '/wp/v2/tablepress_table/' . $state['embedded_post_id'] );
	$response = rest_do_request( $request );
	$body = (string) wp_json_encode( $response->get_data() );
	$data = $response->get_data();
	if ( 200 !== $response->get_status() ) {
		$failures[] = $label . ' single read returned status ' . $response->get_status();
	}
	if ( ! is_array( $data ) || (int) ( $data['id'] ?? 0 ) !== (int) $state['embedded_post_id'] ) {
		$failures[] = $label . ' single read did not return the requested table';
	}
	if ( ! str_contains( $body, (string) $state['embedded_hidden_marker'] ) ) {
		$failures[] = $label . ' single read omitted the requested table cell data';
	}
	if ( str_contains( $body, (string) $state['unembedded_hidden_marker'] ) ) {
		$failures[] = $label . ' single read returned a different table';
	}
	$collection = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/tablepress_table' ) );
	$collection_body = (string) wp_json_encode( $collection->get_data() );
	if ( 200 !== $collection->get_status() || ! str_contains( $collection_body, (string) $state['unembedded_title'] ) ) {
		$failures[] = $label . ' collection did not include the unembedded table';
	}
	return $failures;
}

function role_read_requests( $state ) {
	return array(
		'collection' => new WP_REST_Request( 'GET', '/wp/v2/tablepress_table' ),
		'single' => new WP_REST_Request( 'GET', '/wp/v2/tablepress_table/' . $state['embedded_post_id'] ),
		'revisions' => new WP_REST_Request( 'GET', '/wp/v2/tablepress_table/' . $state['embedded_post_id'] . '/revisions' ),
	);
}
PHP;
}

exit( run_tablepress_rest_authorization_tests() );
