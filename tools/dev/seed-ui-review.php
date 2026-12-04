<?php
/**
 * Seed a previously empty, project-owned WordPress site for UI review.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (!class_exists('WP_CLI') || '1' !== getenv('APPOINTBRIDGE_ALLOW_FIXTURES') || 'local' !== wp_get_environment_type()
	|| 'http://127.0.0.1:18432' !== home_url() || 'wp_' !== $GLOBALS['wpdb']->prefix) {
	exit(2);
}

if (get_option('appointbridge_ui_review_pages')) {
	echo wp_json_encode(get_option('appointbridge_ui_review_pages')), PHP_EOL;
	return;
}

$db = Connection::fromWordPress();
try {
	$tables = Lifecycle::tableNames();
	foreach (['services', 'staff', 'bookings', 'customers'] as $suffix) {
		if ((int) $db->select('SELECT COUNT(*) AS total FROM ' . $tables->sql($suffix))[0]['total'] > 0) {
			throw new RuntimeException('Use an empty project-local fixture before seeding UI review records.');
		}
	}
	$tx = new Transactions($db, $tables);
	$catalog = new Catalog($tx, $tables);
	$engine = new BookingEngine($tx, $tables);
	$catalog->updatePolicy(['zone' => 'Asia/Dhaka', 'notice_minutes' => 30, 'horizon_days' => 60]);
	$services = [];
	foreach ([
		['Discovery consultation', 'An introductory conversation to clarify your goals and plan the next steps.', 30, 'Complimentary'],
		['Strategy session', 'Work through a focused challenge and leave with a practical action plan.', 60, 'BDT 2,500'],
		['Project review', 'Review current progress, resolve open questions and agree on priorities.', 45, 'BDT 1,800'],
		['Follow-up appointment', 'Review the changes since your last session and refine your next steps.', 30, null],
	] as [$name, $description, $duration, $price]) {
		$services[] = $catalog->createService(['name' => $name, 'description' => $description, 'duration_minutes' => $duration, 'display_price' => $price]);
	}
	$staff = [];
	foreach (['Avery Rahman', 'Morgan Sen', 'Riley Chowdhury'] as $name) {
		$id = $catalog->createStaff(['name' => $name, 'service_ids' => $services]);
		$staff[] = $id;
		$catalog->replaceWeekly($id, array_fill(1, 7, [['start_minute' => 540, 'end_minute' => 720], ['start_minute' => 780, 'end_minute' => 1020]]));
	}
	for ($index = 0; $index < 4; $index++) {
		$future = (new DateTimeImmutable('tomorrow', new DateTimeZone('UTC')))->modify("+$index days")->setTime(4, 0);
		$packed = str_pad(dechex(time() * 1000), 12, '0', STR_PAD_LEFT);
		$extra = bin2hex(random_bytes(9));
		$key = substr($packed, 0, 8) . '-' . substr($packed, 8) . '-7' . substr($extra, 0, 3) . '-8' . substr($extra, 3, 3) . '-' . substr($extra, 6);
		$engine->create([
			'service_id' => $services[$index],
			'staff_id' => $staff[$index % count($staff)],
			'start_utc' => $future->format('Y-m-d\TH:i:s\Z'),
			'name' => 'Fixture Visitor ' . ($index + 1),
			'email' => 'review-' . ($index + 1) . '@example.test',
			'privacy_acknowledged' => true,
			'privacy_notice_version' => 1,
		], $key, null, '1');
	}
} finally {
	$db->close();
}

$pages = [];
foreach ([
	'privacy' => ['Demo privacy notice', 'This isolated review site accepts synthetic booking information only. Use a fictional name and an email address under example.test.'],
	'block' => ['Book an appointment', '<!-- wp:appointbridge/booking /-->'],
	'shortcode' => ['Request an appointment', '[appointbridge_booking]'],
	'multiple' => ['Multiple appointment forms', '<!-- wp:appointbridge/booking /--><!-- wp:shortcode -->[appointbridge_booking]<!-- /wp:shortcode -->'],
] as $key => [$title, $content]) {
	$id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content], true);
	if (is_wp_error($id) || !$id) {
		throw new RuntimeException('Could not publish an isolated review page.');
	}
	if ('privacy' === $key) {
		update_option('wp_page_for_privacy_policy', $id);
	}
	$pages[$key] = get_permalink($id);
}
update_option('appointbridge_ui_review_pages', $pages, false);
echo wp_json_encode($pages), PHP_EOL;
