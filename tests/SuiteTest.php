<?php
/**
 * A suite of plugins under one key.
 *
 * @package SugarCommerce\Updater
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Tests;

use InvalidArgumentException;
use stdClass;
use SugarCommerce\Updater\Updater;
use WP_Error;

/**
 * A licence with no plugin of its own, and plugins that update through it.
 */
final class SuiteTest extends TestCase {

	/**
	 * The suite's licence: a key, no plugin.
	 *
	 * @param array<string, mixed> $config Anything to change.
	 *
	 * @return Updater
	 */
	private function suite( array $config = [] ): Updater {
		return Updater::register(
			array_merge(
				[
					'slug'     => 'suite',
					'name'     => 'Suite Pro',
					'store'    => 'https://store.example',
					'product'  => 'suite-pro',
					'resolver' => 'updater_test_resolve',
				],
				$config
			)
		);
	}

	/**
	 * The fixture plugin, as one of the suite's.
	 *
	 * @return Updater
	 */
	private function member(): Updater {
		return $this->register( [ 'licence' => 'suite' ] );
	}

	/**
	 * The bodies the store was sent, in order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function sent(): array {
		return array_map( static fn( array $request ): array => (array) ( $request['args']['body'] ?? [] ), $GLOBALS['up_requests'] );
	}

	/**
	 * A licence on its own needs a name and a slug, and adds nothing to
	 * the Plugins screen or the update list.
	 */
	public function test_a_licence_with_no_plugin(): void {
		$suite = $this->suite();

		$this->assertSame( '', $suite->basename() );
		$this->assertSame( 'Suite Pro', $suite->name() );
		$this->assertSame( '', $suite->header( 'Name' ) );
		$this->assertFalse( has_filter( 'pre_set_site_transient_update_plugins' ) );
		$this->assertFalse( has_filter( 'plugins_api' ) );
		$this->assertSame( [], $GLOBALS['up_deactivate'] );
		$this->assertTrue( has_filter( 'admin_post_sugarcommerce_updater_suite_license' ) );

		$this->expectException( InvalidArgumentException::class );
		Updater::register(
			[
				'store'   => 'https://store.example',
				'product' => 'other',
				'slug'    => 'other',
			]
		);
	}

	/**
	 * A plugin of the suite's has the suite's key and state, and no form,
	 * key, check or notices of its own; its buttons are the suite's.
	 */
	public function test_a_member_uses_the_suites_key(): void {
		$suite  = $this->suite();
		$member = $this->member();

		$this->assertSame( '', $member->key() );
		$this->assertSame( 'none', $member->state()['status'] );

		$this->activated( $suite );

		$this->assertSame( 'KEY-1234-ABCD', $member->key() );
		$this->assertSame( 'active', $member->state()['status'] );
		$this->assertSame( $suite->form(), $member->form() );
		$this->assertFalse( (bool) $member->config( 'notices' ) );
		$this->assertSame( '', (string) ( get_option( 'sugarcommerce_updater_seller', [] )['key'] ?? '' ), 'The key is kept once, by the suite.' );

		// Deactivate on the member is the suite's.
		$this->store( [ 'deactivate' => self::answer( true, 'deactivated' ) ] );
		$this->assertTrue( $member->deactivate() );
		$this->assertSame( 'deactivated', $suite->state()['reason'] );
	}

	/**
	 * A member's update is asked with the suite's key, for its own product
	 * and version, and offered.
	 */
	public function test_a_member_is_updated_through_the_suites_key(): void {
		$suite  = $this->suite();
		$member = $this->member();

		$this->activated( $suite );
		$this->store( [ 'latest' => self::latest( '1.2.0' ) ] );

		$transient = apply_filters( 'pre_set_site_transient_update_plugins', new stdClass() );

		$this->assertSame( '1.2.0', $transient->response['seller/seller.php']->new_version );
		$this->assertSame( [ 'latest' ], $this->asked() );
		$this->assertSame( 'KEY-1234-ABCD', $this->sent()[0]['key'] );
		$this->assertSame( 'seller-pro', $this->sent()[0]['product'] );
		$this->assertSame( '1.0.0', $this->sent()[0]['current'] );
		$this->assertTrue( $member->is_member() );
	}

	/**
	 * What the store says on a member's update check is not kept as the
	 * suite's state: its seats are counted for that product alone.
	 */
	public function test_a_members_answer_is_not_the_suites_state(): void {
		$suite  = $this->suite();
		$member = $this->member();

		$this->activated( $suite, [ 'activations' => 1 ] );
		$before = $suite->state();

		$this->store( [ 'latest' => self::latest( '1.2.0', [ 'license' => [ 'status' => 'active', 'activations' => 0, 'max' => 9 ] ] ) ] );
		$this->assertIsArray( $member->latest() );

		$this->assertSame( $before, $suite->state() );
	}

	/**
	 * Without a suite licence active here, a member offers nothing and the
	 * store is not asked.
	 */
	public function test_no_update_without_an_active_suite_licence(): void {
		$suite  = $this->suite();
		$member = $this->member();

		$this->activated( $suite );
		$this->store( [ 'validate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->check();
		$GLOBALS['up_requests'] = [];

		$result = $member->latest( true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'expired', $result->get_error_code() );
		$this->assertSame( [], $this->asked() );
		$this->assertArrayNotHasKey( 'seller/seller.php', (array) ( apply_filters( 'pre_set_site_transient_update_plugins', new stdClass() )->response ?? [] ) );
	}

	/**
	 * Activating or deactivating the suite forgets its members' kept
	 * answers, so they are asked again.
	 */
	public function test_the_suite_forgets_its_members_answers(): void {
		$suite  = $this->suite();
		$member = $this->member();

		$this->activated( $suite );
		$this->store( [ 'latest' => self::latest( '1.2.0' ) ] );
		$member->latest();
		$this->assertNotNull( get_option( 'sugarcommerce_updater_seller' )['latest'] );

		$this->store( [ 'deactivate' => self::answer( true, 'deactivated' ) ] );
		$suite->deactivate();

		$this->assertNull( get_option( 'sugarcommerce_updater_seller' )['latest'] );
	}

	/**
	 * The download of a product the key is for: asked every time, for a
	 * key active here, and only a link on the store's host.
	 */
	public function test_a_package_for_another_product(): void {
		$suite = $this->suite();

		$this->assertSame( 'no_key', $suite->package( 'extra' )->get_error_code() );

		$this->activated( $suite );
		$this->store( [ 'latest' => static fn( array $body ): array => self::latest( '2.0.0', [ 'package' => 'https://store.example/download/' . $body['product'] . '.zip' ] ) ] );

		$this->assertSame( 'https://store.example/download/extra.zip', $suite->package( 'extra' ) );
		$this->assertSame( 'https://store.example/download/extra.zip', $suite->package( 'extra' ) );
		$this->assertSame( [ 'latest', 'latest' ], $this->asked() );
		$this->assertSame( 'extra', $this->sent()[0]['product'] );

		// A link anywhere else is no link.
		$GLOBALS['up_hooks']['pre_http_request'] = [];
		$this->store( [ 'latest' => self::latest( '2.0.0', [ 'package' => 'https://evil.example/x.zip' ] ) ] );
		$this->assertSame( 'no_package', $suite->package( 'extra' )->get_error_code() );

		// Refused by the store: its word.
		$GLOBALS['up_hooks']['pre_http_request'] = [];
		$this->store( [ 'latest' => self::answer( false, 'not_found', null ) ] );
		$this->assertSame( 'not_found', $suite->package( 'other' )->get_error_code() );
	}

	/**
	 * A key that has run out gives no package, and the store is not asked.
	 */
	public function test_no_package_for_a_licence_that_ran_out(): void {
		$suite = $this->suite();

		$this->activated( $suite );
		$this->store( [ 'validate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->check();
		$GLOBALS['up_requests'] = [];

		$this->assertSame( 'expired', $suite->package( 'extra' )->get_error_code() );
		$this->assertSame( [], $this->asked() );
	}

	/**
	 * A plugin cannot be its own suite, and a suite's member needs a file.
	 */
	public function test_a_member_names_another_licence(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->register( [ 'licence' => 'seller' ] );
	}

	/**
	 * A key first active here says when; one that ran out before it was
	 * ever active here says it never was; a new key starts again.
	 */
	public function test_when_the_key_was_first_active_here(): void {
		$suite = $this->suite();

		// Never active here: pasted when it had already run out.
		$this->store( [ 'activate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->activate( 'OLD-KEY-0000' );
		$this->assertSame( 'expired', $suite->state()['status'] );
		$this->assertNull( $suite->state()['activated_at'] );

		$GLOBALS['up_hooks']['pre_http_request'] = [];
		$this->activated( $suite );
		$first = $suite->state()['activated_at'];
		$this->assertIsInt( $first );

		// Ran out since: it was active here.
		$this->store( [ 'validate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->check();
		$this->assertSame( 'expired', $suite->state()['status'] );
		$this->assertSame( $first, $suite->state()['activated_at'] );

		// Another key, refused: not this one's history.
		$GLOBALS['up_hooks']['pre_http_request'] = [];
		$this->store( [ 'activate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->activate( 'NEW-KEY-9999' );
		$this->assertNull( $suite->state()['activated_at'] );
	}

	/**
	 * A check that cannot reach the store keeps what was known, and says
	 * since when; an answer clears it.
	 */
	public function test_a_store_that_cannot_be_reached_is_noted(): void {
		$suite = $this->suite();

		$this->activated( $suite );
		$this->assertNull( $suite->state()['unreachable_since'] );

		$this->store( [ 'validate' => new WP_Error( 'http_request_failed', 'down' ) ] );
		$suite->check();

		$since = $suite->state()['unreachable_since'];

		$this->assertIsInt( $since );
		$this->assertSame( 'active', $suite->state()['status'] );

		// Still down later: the first failure is what counts.
		$stored                      = get_option( 'sugarcommerce_updater_suite' );
		$stored['unreachable_since'] = $since - 1000;
		update_option( 'sugarcommerce_updater_suite', $stored );
		$suite->check();
		$this->assertSame( $since - 1000, $suite->state()['unreachable_since'] );

		// Answered: cleared.
		$GLOBALS['up_hooks']['pre_http_request'] = [];
		$this->store( [ 'validate' => self::answer( true, 'ok' ) ] );
		$suite->check();
		$this->assertNull( $suite->state()['unreachable_since'] );
	}

	/**
	 * The check runs as often as `check` says, and stays scheduled for a
	 * licence that has run out, so a renewal is noticed.
	 */
	public function test_the_check_is_kept_for_a_licence_that_ran_out(): void {
		$suite = $this->suite( [ 'check' => 'daily' ] );
		$hook  = 'sugarcommerce_updater_check' . serialize( [ 'suite' ] );

		$this->activated( $suite );
		$this->assertSame( 'daily', $GLOBALS['up_cron'][ $hook ]['recurrence'] );

		$this->store( [ 'validate' => self::answer( false, 'expired', [ 'status' => 'expired' ] ) ] );
		$suite->check();

		$GLOBALS['up_cron'] = [];
		$suite->keep_scheduled();

		$this->assertSame( 'daily', $GLOBALS['up_cron'][ $hook ]['recurrence'] );
	}
}
