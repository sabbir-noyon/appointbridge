<?php
/**
 * Disposable WordPress install, HTTP router and database cleanup for REST tests.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Infrastructure\WordPress\Operations;

requireFixtureEnvironment();

if ('cli-server' === PHP_SAPI) {
	return routeFixtureRequest();
}

$action = $argv[1] ?? '';
if (!in_array($action, ['setup', 'cleanup', 'retain', 'purge', 'release-classic', 'release-cron', 'release-cron-prepare', 'release-cron-check'], true)) {
	exit(2);
}

ob_start();
try {
	$prefix = (string) getenv('AB_REST_PREFIX');
	$site = fixtureSite();
	$db = openFixtureDatabase();
	try {
		if ('setup' === $action) {
			if (fixtureTableNames($db, $prefix)) {
				throw new RuntimeException('Fixture tables already exist.');
			}
			writeFixtureOwnership($site, $prefix);
			writeFixtureConfig($site);
			$sessions = installFixture($site, $prefix);
		} elseif ('cleanup' === $action) {
			removeFixture($site, $db, $prefix);
		} elseif ('release-classic' === $action) {
			switchReleaseFixtureTheme($site, $prefix);
		} elseif (str_starts_with($action, 'release-cron')) {
			runReleaseFixtureCron($site, $prefix, $action);
		} else {
			verifyFixtureLifecycle($site, $db, $prefix, 'purge' === $action);
		}
	} finally {
		$db->close();
	}
	ob_end_clean();
	if (isset($sessions)) {
		echo json_encode($sessions, JSON_THROW_ON_ERROR), PHP_EOL;
	} elseif (in_array($action, ['retain', 'purge'], true)) {
		echo "PASS WordPress uninstall $action.\n";
	} elseif ('release-classic' === $action) {
		echo "PASS installed and activated the pinned Twenty Twenty-One classic theme.\n";
	} elseif ('release-cron' === $action) {
		echo "PASS dispatched the scheduled notification hook and captured the installed package booking receipt in loopback Mailpit.\n";
	} elseif ('release-cron-prepare' === $action) {
		echo "PASS due receipt remained queued during ordinary traffic while automatic WP-Cron was disabled.\n";
	} elseif ('release-cron-check' === $action) {
		echo "PASS native WP-Cron rescheduled notification and retention events, captured one local receipt, and erased the aged terminal snapshot while preserving the active booking.\n";
	}
} catch (Throwable $failure) {
	if (ob_get_level() > 0) {
		ob_end_clean();
	}
	$detail = RuntimeException::class === $failure::class && __FILE__ === $failure->getFile()
		? $failure->getMessage()
		: sprintf('%s at %s:%d', $failure::class, basename($failure->getFile()), $failure->getLine());
	fwrite(STDERR, "REST fixture $action failed. $detail\n");
	exit(1);
}

function requireFixtureEnvironment(): void {
	$prefix = getenv('AB_REST_PREFIX');
	$url = getenv('AB_REST_URL');
	if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) ||
		'1' !== getenv('APPOINTBRIDGE_ALLOW_FIXTURES') ||
		!is_string($prefix) || !preg_match('/\Aabrest_[a-f0-9]{12}_\z/D', $prefix) ||
		!is_string($url) || !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $url) ||
		!in_array(getenv('AB_REST_DB_HOST'), ['127.0.0.1:18431', '127.0.0.1:18435'], true) ||
		!preg_match('/\A[a-f0-9]{32}\z/D', (string) getenv('AB_REST_OWNER'))
	) {
		exit(2);
	}
}

function fixtureSite(): string {
	$site = realpath((string) getenv('AB_REST_SITE_PATH'));
	if (false === $site || 'wordpress' !== basename($site) || !is_file($site . '/wp-load.php')) {
		throw new RuntimeException('WordPress fixture files are unavailable.');
	}
	return $site;
}

function routeFixtureRequest(): bool {
	$site = fixtureSite();
	$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
	if ('/__appointbridge_fixture_' . getenv('AB_REST_PREFIX') === $path) {
		header('Content-Type: text/plain');
		echo getenv('AB_REST_PREFIX');
		return true;
	}
	$requested = realpath($site . '/' . ltrim(rawurldecode((string) $path), '/'));
	if (false !== $requested && str_starts_with($requested, $site . DIRECTORY_SEPARATOR) && is_file($requested)) {
		return false;
	}
	$_SERVER['SCRIPT_NAME'] = '/index.php';
	$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';
	$_SERVER['PHP_SELF'] = '/index.php';
	require $site . '/index.php';
	return true;
}

function openFixtureDatabase(): mysqli {
	// The production archive has not been installed yet, or may already have been deleted.
	list($host, $port) = explode(':', (string) getenv('AB_REST_DB_HOST'));
	$db = mysqli_init();
	$ca = realpath((string) getenv('AB_REST_DB_CA'));
	if (!$db || false === $ca || !$db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3) || !$db->ssl_set(null, null, $ca, null, null)
		|| !$db->real_connect($host, 'appointbridge_dev', (string) getenv('AB_REST_DB_PASSWORD'), 'appointbridge_dev', (int) $port,
			null, MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT)) {
		throw new RuntimeException('Could not establish a fixture database session with TLS.');
	}
	$tls = $db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Ssl_cipher', 'Ssl_version')")->fetch_all(MYSQLI_ASSOC);
	$status = array_column($tls, 'Value', 'Variable_name');
	if (empty($status['Ssl_cipher']) || !in_array($status['Ssl_version'] ?? '', ['TLSv1.2', 'TLSv1.3'], true)) {
		$db->close();
		throw new RuntimeException('Fixture database TLS is missing.');
	}
	return $db;
}

function fixtureTableNames(mysqli $db, string $prefix): array {
	return array_column($db->execute_query(
		'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ?) = ?',
		[strlen($prefix), $prefix]
	)->fetch_all(MYSQLI_ASSOC), 'TABLE_NAME');
}

function writeFixtureOwnership(string $site, string $prefix): void {
	$handle = fopen(dirname($site) . '/fixture-owner', 'x');
	if (false === $handle) {
		throw new RuntimeException('Could not reserve a fresh fixture.');
	}
	try {
		$marker = $prefix . getenv('AB_REST_OWNER');
		if (strlen($marker) !== fwrite($handle, $marker)) {
			throw new RuntimeException('Could not record the fixture owner.');
		}
	} finally {
		fclose($handle);
	}
}

function removeFixture(string $site, mysqli $db, string $prefix): void {
	$file = dirname($site) . '/fixture-owner';
	if (!is_file($file)) {
		return;
	}
	if (!hash_equals($prefix . getenv('AB_REST_OWNER'), (string) file_get_contents($file))) {
		throw new RuntimeException('Fixture ownership could not be verified.');
	}
	$tables = fixtureTableNames($db, $prefix);
	foreach ($tables as $table) {
		if (!str_starts_with($table, $prefix) || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $table)) {
			throw new RuntimeException('Unexpected fixture table name.');
		}
	}
	foreach ($tables as $table) {
		$db->query(sprintf('DROP TABLE `%s`', $table));
	}
	if (fixtureTableNames($db, $prefix)) {
		throw new RuntimeException('Fixture cleanup left tables behind.');
	}
}

function loadOwnedFixture(string $site, string $prefix, bool $fileChanges = false): void {
	$ownerFile = dirname($site) . '/fixture-owner';
	if (!is_file($ownerFile) || !hash_equals($prefix . getenv('AB_REST_OWNER'), (string) file_get_contents($ownerFile))) {
		throw new RuntimeException('Fixture ownership could not be verified.');
	}
	if ($fileChanges) {
		define('DISALLOW_FILE_MODS', false);
		define('FS_METHOD', 'direct');
	}
	require $site . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ('local' !== wp_get_environment_type() || $prefix !== $GLOBALS['wpdb']->prefix || !is_blog_installed()) {
		throw new RuntimeException('Use the isolated fixture WordPress installation.');
	}
}

function verifyFixtureLifecycle(string $site, mysqli $db, string $prefix, bool $purge): void {
	$release = (bool) getenv('AB_REST_RELEASE_SHA256');
	loadOwnedFixture($site, $prefix, $release);
	$entry = 'appointbridge/appointbridge.php';
	$businessOption = 'appointbridge_business_name';
	$schemaOption = 'appointbridge_schema_version';
	if (!is_plugin_active($entry) || false === get_option($schemaOption)) {
		throw new RuntimeException('Fixture plugin is not active.');
	}
	$tablesPrefix = $prefix . 'stlabab_';
	$tablesBefore = $release ? fixtureTableNames($db, $tablesPrefix) : [];
	$counts = static fn () => $db->query("SELECT (SELECT COUNT(*) FROM `{$tablesPrefix}bookings`), (SELECT COUNT(*) FROM `{$tablesPrefix}notification_outbox`)")->fetch_row();
	$recordsBefore = $release ? $counts() : [];
	Operations::schedule();
	Operations::schedule();
	verifyFixtureSchedules(1);
	update_option($businessOption, 'Fictional fixture business');
	update_option('appointbridge_purge_on_uninstall', $purge ? '1' : '0');
	deactivate_plugins($entry);
	verifyFixtureSchedules(0);
	if ($release) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		add_filter('wp_die_handler', static fn () => static function (): never {
			throw new RuntimeException('WordPress rejected the native uninstall request.');
		});
		if (true !== delete_plugins([$entry]) || file_exists(WP_PLUGIN_DIR . '/appointbridge')) {
			throw new RuntimeException('WordPress did not remove the installed archive during uninstall.');
		}
	} else {
		uninstall_plugin($entry);
	}

	$role = get_role('administrator');
	if ($purge) {
		if (false !== get_option($businessOption) || false !== get_option($schemaOption)
			|| false !== get_option('appointbridge_purge_on_uninstall') || $role->has_cap(Capabilities::MANAGE_BOOKINGS)
			|| !get_user_by('login', 'ab_admin') || ($release && fixtureTableNames($db, $tablesPrefix))
		) {
			throw new RuntimeException('Purge did not respect the fixture ownership boundary.');
		}
		return;
	}
	if ($release) {
		installFixtureRelease($site);
	}
	if ('Fictional fixture business' !== get_option($businessOption) || false === get_option($schemaOption)
		|| !$role->has_cap(Capabilities::MANAGE_BOOKINGS) || is_wp_error(activate_plugin($entry))
	) {
		throw new RuntimeException('Default WordPress uninstall did not retain plugin data.');
	}
	verifyFixtureSchedules(1);
	if ($release) {
		$tablesAfter = fixtureTableNames($db, $tablesPrefix);
		sort($tablesBefore);
		sort($tablesAfter);
		if ($tablesBefore !== $tablesAfter || $recordsBefore !== $counts() || (int) $recordsBefore[0] < 1) {
			throw new RuntimeException('Retain uninstall and archive reinstallation did not preserve populated plugin tables.');
		}
	}
}

function verifyFixtureSchedules(int $expected): void {
	$hooks = ['appointbridge_process_notifications' => 0, 'appointbridge_process_retention' => 0];
	foreach (_get_cron_array() as $events) {
		foreach ($hooks as $hook => $count) {
			$hooks[$hook] = $count + count($events[$hook] ?? []);
		}
	}
	if ([$expected, $expected] !== array_values($hooks)) {
		throw new RuntimeException('Phase 4 fixture schedules were duplicated or not removed.');
	}
}

function writeFixtureConfig(string $site): void {
	$config = <<<'PHP'
<?php
define('DB_NAME', 'appointbridge_dev');
define('DB_USER', 'appointbridge_dev');
define('DB_PASSWORD', getenv('AB_REST_DB_PASSWORD'));
$relay = getenv('AB_REST_PLUGIN_DB_HOST');
if ($relay && !preg_match('~\A127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $relay)) {
	exit(2);
}
define('DB_HOST', $relay ?: getenv('AB_REST_DB_HOST'));
define('WP_CACHE', (bool) $relay);
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('APPOINTBRIDGE_DB_CA_FILE', getenv('AB_REST_DB_CA'));
define('WP_HOME', getenv('AB_REST_URL'));
define('WP_SITEURL', WP_HOME);
define('COOKIEHASH', md5(WP_SITEURL));
define('WP_ENVIRONMENT_TYPE', 'local');
define('DISABLE_WP_CRON', '1' !== getenv('AB_REST_TRAFFIC_CRON'));
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISALLOW_FILE_EDIT', true);
defined('DISALLOW_FILE_MODS') || define('DISALLOW_FILE_MODS', true);
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key) {
	define($key, hash_hmac('sha256', $key, getenv('AB_REST_OWNER')));
}
$table_prefix = getenv('AB_REST_PREFIX');
require_once ABSPATH . 'wp-settings.php';
PHP;
	// The optional second fixture worker sends only the owned AppointBridge
	// session through the relay. WordPress keeps its ordinary direct wpdb.
	$coreDatabase = <<<'PHP'
<?php
require_once ABSPATH . WPINC . '/class-wpdb.php';
$GLOBALS['wpdb'] = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, getenv('AB_REST_DB_HOST'));
PHP;
	$mail = <<<'PHP'
<?php
add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);

function appointbridge_fixture_mail(string $recipient): void {
	remove_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
	add_filter('pre_wp_mail', static fn ($pre, array $args) => $args['to'] === [$recipient] && $args['attachments'] === [] ? $pre : false, PHP_INT_MAX, 2);
	add_filter('wp_mail_from', static fn () => 'appointments@example.test', PHP_INT_MAX);
	add_action('phpmailer_init', static function ($mailer) use ($recipient): void {
		$mailer->isSMTP();
		$mailer->Host = '127.0.0.1';
		$mailer->Port = 18433;
		$mailer->SMTPAuth = false;
		$mailer->SMTPSecure = '';
		$mailer->SMTPAutoTLS = false;
		$mailer->Timeout = 5;
		if ([$recipient] !== array_column($mailer->getToAddresses(), 0) || $mailer->getCcAddresses() || $mailer->getBccAddresses()) {
			throw new RuntimeException('Unexpected fixture transport recipient.');
		}
	}, PHP_INT_MAX);
}

$prefix = getenv('AB_REST_PREFIX');
if (defined('DOING_CRON') && DOING_CRON && '1' === getenv('AB_REST_TRAFFIC_CRON') && getenv('AB_REST_RELEASE_SHA256')
	&& preg_match('/\Aabrest_[a-f0-9]{12}_\z/D', $prefix)
) {
	appointbridge_fixture_mail(str_replace('_', '-', rtrim($prefix, '_')) . '@example.test');
}
PHP;
	$mu = $site . '/wp-content/mu-plugins';
	if (!mkdir($mu) || false === file_put_contents($mu . '/fixture-mail.php', $mail)
		|| false === file_put_contents($site . '/wp-content/advanced-cache.php', $coreDatabase)
		|| false === file_put_contents(dirname($site) . '/wp-config.php', $config)
	) {
		throw new RuntimeException('Could not configure the fixture.');
	}
}

function installFixture(string $site, string $prefix): array {
	$release = (bool) getenv('AB_REST_RELEASE_SHA256');
	if ($release) {
		define('DISALLOW_FILE_MODS', false);
		define('FS_METHOD', 'direct');
	}
	define('WP_INSTALLING', true);
	require $site . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
	if ('local' !== wp_get_environment_type() || $prefix !== $GLOBALS['wpdb']->prefix || is_blog_installed()) {
		throw new RuntimeException('A fresh local WordPress instance is required.');
	}

	$installation = wp_install('AppointBridge REST Fixture', 'ab_admin', 'admin@example.test', false, '', bin2hex(random_bytes(24)));
	wp_installing(false);
	$privacyId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fixture Privacy Notice', 'post_content' => 'Synthetic booking fixture data is used only for integration verification.'], true);
	if (is_wp_error($privacyId) || !$privacyId) {
		throw new RuntimeException('Could not configure the synthetic privacy notice.');
	}
	update_option('wp_page_for_privacy_policy', $privacyId);
	if ($release) {
		installFixtureRelease($site);
	}
	$activation = activate_plugin('appointbridge/appointbridge.php');
	if (is_wp_error($activation) || !is_plugin_active('appointbridge/appointbridge.php')) {
		throw new RuntimeException('Could not activate AppointBridge in the fixture.');
	}
	$GLOBALS['wp_rewrite']->set_permalink_structure('/%postname%/');
	flush_rewrite_rules(false);
	if ($release) {
		verifyFixtureSchedules(1);
		if (!get_role('administrator')->has_cap(Capabilities::MANAGE_BOOKINGS) || 2 !== (int) get_option('appointbridge_schema_version')) {
			throw new RuntimeException('The clean archive activation did not initialize capabilities and schema v2.');
		}
		createReleasePages();
	}

	$sessions = ['admin' => fixtureSession((int) $installation['user_id'])];
	$accounts = [
		'bookings' => Capabilities::MANAGE_BOOKINGS,
		'customers' => Capabilities::VIEW_CUSTOMERS,
		'none' => null,
	];
	foreach ($accounts as $label => $capability) {
		$userId = wp_create_user('ab_' . $label, bin2hex(random_bytes(24)), $label . '@example.test');
		if (!is_int($userId) || $userId < 1) {
			throw new RuntimeException('Could not create a synthetic fixture user.');
		}
		$user = new WP_User($userId);
		$user->set_role('subscriber');
		if (null !== $capability) {
			$user->add_cap($capability);
		}
		$sessions[$label] = fixtureSession($userId);
	}
	return $sessions;
}

function installFixtureRelease(string $site): void {
	$archive = dirname($site) . '/release.zip';
	$digest = (string) getenv('AB_REST_RELEASE_SHA256');
	if (!preg_match('/\A[a-f0-9]{64}\z/D', $digest) || !is_file($archive)
		|| !hash_equals($digest, (string) hash_file('sha256', $archive))
		|| file_exists(WP_PLUGIN_DIR . '/appointbridge')) {
		throw new RuntimeException('Clean plugin installation archive or destination is invalid.');
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	$skin = new Automatic_Upgrader_Skin();
	$installer = new Plugin_Upgrader($skin);
	if (true !== $installer->install($archive, ['clear_update_cache' => false])
		|| 'appointbridge/appointbridge.php' !== $installer->plugin_info()) {
		throw new RuntimeException('Native WordPress plugin ZIP installation failed.');
	}
	$zip = new ZipArchive();
	if (true !== $zip->open($archive, ZipArchive::RDONLY)) {
		throw new RuntimeException('Could not verify the installed package archive.');
	}
	try {
		$expected = [];
		$plugin = WP_PLUGIN_DIR . '/appointbridge';
		for ($index = 0; $index < $zip->numFiles; ++$index) {
			$entry = $zip->getNameIndex($index);
			if (str_ends_with($entry, '/')) {
				continue;
			}
			if (!preg_match('~\Aappointbridge/(?:[\w.@+-]+/)*[\w.@+-]+\z~D', $entry) || in_array('..', explode('/', $entry), true)) {
				throw new RuntimeException('Unexpected package entry.');
			}
			$relative = substr($entry, strlen('appointbridge/'));
			$contents = $zip->getFromIndex($index);
			if (isset($expected[$relative]) || false === $contents || !is_file($plugin . '/' . $relative)
				|| !hash_equals(hash('sha256', $contents), (string) hash_file('sha256', $plugin . '/' . $relative))) {
				throw new RuntimeException('Installed file is missing or differs from the production ZIP.');
			}
			$expected[$relative] = true;
		}
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS)) as $file) {
			$relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($plugin) + 1);
			if ($file->isLink() || !isset($expected[$relative])) {
				throw new RuntimeException('The installed plugin contains content not in the production ZIP.');
			}
		}
	} finally {
		$zip->close();
	}
}

function createReleasePages(): void {
	$theme = wp_get_theme('twentytwentyfive');
	if (!$theme->exists() || !$theme->is_block_theme()) {
		throw new RuntimeException('The pinned WordPress bundle is missing Twenty Twenty-Five.');
	}
	switch_theme($theme->get_stylesheet());
	$block = '<!-- wp:appointbridge/booking /-->';
	$shortcode = '<!-- wp:shortcode -->[appointbridge_booking]<!-- /wp:shortcode -->';
	$pages = [
		'release-unrelated' => '<!-- wp:paragraph --><p>Theme boundary control.</p><!-- /wp:paragraph -->',
		'release-block' => $block,
		'release-shortcode' => $shortcode,
		'release-multiple' => $block . $shortcode,
		'release-wide' => '<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"wrap"}} -->'
			. '<div class="wp-block-group alignwide"><!-- wp:group {"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group" data-release-narrow="true" style="width:min(100%,360px)">' . $block
			. '</div><!-- /wp:group --></div><!-- /wp:group -->',
	];
	foreach ($pages as $slug => $content) {
		$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug,
			'post_title' => ucwords(str_replace('-', ' ', $slug)), 'post_content' => $content], true);
		if (is_wp_error($page) || !$page) {
			throw new RuntimeException('Could not publish a disposable test embed.');
		}
	}
}

function switchReleaseFixtureTheme(string $site, string $prefix): void {
	if (!getenv('AB_REST_RELEASE_SHA256')) {
		throw new RuntimeException('A production-archive fixture is required.');
	}
	$archive = dirname($site) . '/classic-theme.zip';
	if (!is_file($archive) || !hash_equals('51d4ac1dcaef18b0e35a1a313bce8115d3aa4ff315bb1143f95c223c38817d8b', (string) hash_file('sha256', $archive))) {
		throw new RuntimeException('Unexpected classic theme archive.');
	}
	loadOwnedFixture($site, $prefix, true);
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	$installer = new Theme_Upgrader(new Automatic_Upgrader_Skin());
	if (true !== $installer->install($archive, ['clear_update_cache' => false])) {
		throw new RuntimeException('WordPress did not install the classic theme.');
	}
	switch_theme('twentytwentyone');
	if ('twentytwentyone' !== get_stylesheet() || wp_is_block_theme() || '2.9' !== wp_get_theme()->get('Version')) {
		throw new RuntimeException('Unexpected classic theme version or type after activation.');
	}
}

function runReleaseFixtureCron(string $site, string $prefix, string $action): void {
	if (!getenv('AB_REST_RELEASE_SHA256') || '1' !== getenv('AB_REST_RELEASE_MAIL')) {
		throw new RuntimeException('An isolated production-archive mail fixture is required.');
	}
	loadOwnedFixture($site, $prefix);
	$recipient = str_replace('_', '-', rtrim($prefix, '_')) . '@example.test';
	$hook = 'appointbridge_process_notifications';
	$retentionHook = 'appointbridge_process_retention';
	$proof = dirname($site) . '/scheduled-release-test.json';

	$db = openFixtureDatabase();
	try {
		$table = $prefix . 'stlabab_';
		$outbox = "`{$table}notification_outbox`";
		$bookings = "`{$table}bookings`";
		$requests = "`{$table}booking_requests`";
		$receipt = static fn () => $db->execute_query("SELECT n.id, n.state, b.status AS booking_status, LOWER(HEX(b.public_ref)) AS reference FROM $bookings b "
			. "JOIN `{$table}notification_outbox` n ON n.booking_id=b.id WHERE b.contact_email=? AND n.event_code=1", [$recipient])->fetch_assoc();
		if ('release-cron-check' === $action) {
			if (!is_file($proof)) {
				throw new RuntimeException('Expected a prepared isolated traffic-Cron receipt.');
			}
			$prepared = json_decode((string) file_get_contents($proof), true, 8, JSON_THROW_ON_ERROR);
			try {
				$deadline = microtime(true) + 12.0;
				do {
					$current = $receipt();
					$terminal = $db->execute_query("SELECT status, erased_utc, public_ref, customer_id, contact_email FROM $bookings WHERE id=?",
						[$prepared['terminal']['id']])->fetch_assoc();
					if (5 === (int) ($current['state'] ?? 0) && !empty($terminal['erased_utc'])) {
						break;
					}
					usleep(100000);
				} while (microtime(true) < $deadline);
				wp_cache_delete('alloptions', 'options');
				wp_cache_delete('cron', 'options');
				$next = wp_get_scheduled_event($hook);
				$retention = wp_get_scheduled_event($retentionHook);
				if (5 !== (int) ($current['state'] ?? 0) || 1 !== (int) $current['booking_status'] || $prepared['reference'] !== $current['reference']
					|| !$next || $next->timestamp <= $prepared['due'] || $next->timestamp <= time()
				) {
					throw new RuntimeException('Normal loopback traffic did not automatically process and reschedule the due receipt.');
				}
				$tombstone = $db->execute_query("SELECT tombstone, booking_id, fingerprint, receipt_ref FROM $requests WHERE scope_digest=UNHEX(?) AND key_hash=UNHEX(?)",
					[$prepared['terminal']['scope_hex'], $prepared['terminal']['key_hex']])->fetch_assoc();
				if (!$retention || 'hourly' !== $retention->schedule || $retention->timestamp <= time()
					|| empty($terminal['erased_utc']) || (int) $prepared['terminal']['status'] !== (int) $terminal['status']
					|| null !== $terminal['public_ref'] || null !== $terminal['customer_id'] || null !== $terminal['contact_email']
					|| 1 !== (int) ($tombstone['tombstone'] ?? 0) || null !== $tombstone['booking_id'] || null !== $tombstone['fingerprint']
					|| null !== $tombstone['receipt_ref'] || $db->execute_query("SELECT id FROM $outbox WHERE booking_id=? LIMIT 1", [$prepared['terminal']['id']])->fetch_row()
				) {
					throw new RuntimeException('Native retention did not preserve the terminal booking and remove its protected fields and obsolete jobs.');
				}
				verifyFixtureSchedules(1);
				verifyReleaseMail($recipient, $current['reference']);
			} finally {
				restoreFixtureMailDates($db, $outbox, $prepared['other']);
			}
			if ($db->query("SELECT id FROM $outbox WHERE state IN (3, 7) LIMIT 1")->fetch_row()) {
				throw new RuntimeException('Native WP-Cron left a protected notification unresolved.');
			}
			return;
		}

		$event = wp_get_scheduled_event($hook);
		verifyFixtureSchedules(1);
		if (!DISABLE_WP_CRON || !$event || $event->timestamp > time() || !has_action($hook) || !has_action($retentionHook)) {
			throw new RuntimeException('Expected a due, registered background event with automatic Cron disabled.');
		}
		$before = $receipt();
		if (1 !== (int) ($before['state'] ?? 0) || !preg_match('/\A[a-f0-9]{32}\z/D', $before['reference'] ?? '')) {
			throw new RuntimeException('The installed package did not create its expected queued receipt.');
		}
		if ($db->query("SELECT id FROM $outbox WHERE state IN (3, 7) LIMIT 1")->fetch_row()) {
			throw new RuntimeException('An earlier disposable test left a protected notification unresolved.');
		}
		// Keep unrelated synthetic receipts in the queue without presenting a test-only
		// transport refusal as an unknown submission by the installed package.
		$other = $db->execute_query("SELECT id, next_attempt_utc FROM $outbox WHERE state=1 AND next_attempt_utc <= UTC_TIMESTAMP() AND id <> ?", [$before['id']])->fetch_all(MYSQLI_ASSOC);
		$prepared = false;
		try {
			foreach ($other as $job) {
				$db->execute_query("UPDATE $outbox SET next_attempt_utc=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id=? AND state=1", [$job['id']]);
			}
			if ('release-cron-prepare' === $action) {
				$terminal = $db->query("SELECT b.id, b.status, HEX(r.scope_digest) AS scope_hex, HEX(r.key_hash) AS key_hex FROM $bookings b"
					. " JOIN $requests r ON r.booking_id=b.id WHERE b.status IN (3,4,5) AND b.erased_utc IS NULL AND b.public_ref IS NOT NULL"
					. ' AND b.contact_email IS NOT NULL AND r.tombstone=0 ORDER BY b.id LIMIT 1')->fetch_assoc();
				$retention = wp_get_scheduled_event($retentionHook);
				if (!$terminal || !$retention || 'hourly' !== $retention->schedule
					|| true !== wp_unschedule_event($retention->timestamp, $retentionHook, $retention->args, true)
					|| true !== wp_schedule_event(time() - 1, $retention->schedule, $retentionHook, $retention->args, true)
				) {
					throw new RuntimeException('Could not prepare the owned terminal-booking retention schedule.');
				}
				$db->execute_query("UPDATE $bookings SET terminal_utc=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3651 DAY) WHERE id=?", [$terminal['id']]);
				if (file_exists($proof) || false === file_put_contents($proof, json_encode(['due' => $event->timestamp,
					'reference' => $before['reference'], 'other' => $other, 'terminal' => $terminal], JSON_THROW_ON_ERROR), LOCK_EX)) {
					throw new RuntimeException('Could not record owned scheduled fixture state.');
				}
				$prepared = true;
				return;
			}
			appointbridge_fixture_mail($recipient);
			do_action_ref_array($hook, $event->args);
		} finally {
			if (!$prepared) {
				restoreFixtureMailDates($db, $outbox, $other);
			}
		}
		if ($db->query("SELECT id FROM $outbox WHERE state IN (3, 7) LIMIT 1")->fetch_row()) {
			throw new RuntimeException('The isolated scheduled callback left a protected notification unresolved.');
		}
		if (5 !== (int) ($receipt()['state'] ?? 0)) {
			throw new RuntimeException('The scheduled callback did not record transport acceptance.');
		}
		verifyReleaseMail($recipient, $before['reference']);
	} finally {
		$db->close();
	}
}

function restoreFixtureMailDates(mysqli $db, string $outbox, array $jobs): void {
	foreach ($jobs as $job) {
		$db->execute_query("UPDATE $outbox SET next_attempt_utc=? WHERE id=? AND state=1", [$job['next_attempt_utc'], $job['id']]);
	}
}

function verifyReleaseMail(string $recipient, string $reference): void {
	$context = stream_context_create(['http' => ['timeout' => 5, 'follow_location' => 0, 'max_redirects' => 0]]);
	$mailpit = static fn (string $path) => json_decode((string) file_get_contents('http://127.0.0.1:18434/api/v1/' . $path, false, $context), true, 32, JSON_THROW_ON_ERROR);
	$messages = $mailpit('search?query=' . rawurlencode('to:' . $recipient))['messages'];
	if (count($messages) !== 1 || 'Booking request received' !== $messages[0]['Subject']) {
		throw new RuntimeException('Expected one genuine booking receipt in the local mail catcher.');
	}
	$message = $mailpit('message/' . rawurlencode($messages[0]['ID']));
	if (!str_contains(strtolower($message['Text']), $reference)) {
		throw new RuntimeException('The captured message does not contain the committed booking reference.');
	}
}

function fixtureSession(int $userId): array {
	$expires = time() + 1800;
	$token = WP_Session_Tokens::get_instance($userId)->create($expires);
	$cookie = wp_generate_auth_cookie($userId, $expires, 'logged_in', $token);
	$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
	wp_set_current_user($userId);
	return [
		'cookie' => LOGGED_IN_COOKIE . '=' . rawurlencode($cookie),
		'adminCookie' => AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($userId, $expires, 'auth', $token)),
		'nonce' => wp_create_nonce('wp_rest'),
	];
}
