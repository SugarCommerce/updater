<?php
/**
 * A theme's licence and updates.
 *
 * @package SugarCommerce\Updater
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use SugarCommerce\Updater\Updater;

/**
 * A theme registers as a plugin does, and is updated on the Themes screen.
 */
final class ThemeTest extends TestCase {

	/**
	 * The fixture theme's folder.
	 */
	private const DIR = __DIR__ . '/fixtures/themes/seller-theme';

	/**
	 * Register the fixture theme.
	 *
	 * @param array<string, mixed> $config Anything to change.
	 *
	 * @return Updater
	 */
	private function theme( array $config = [] ): Updater {
		return Updater::register(
			array_merge(
				[
					'theme'    => self::DIR,
					'version'  => '1.0.0',
					'store'    => 'https://store.example',
					'product'  => 'seller-theme',
					'resolver' => 'updater_test_resolve',
				],
				$config
			)
		);
	}

	/**
	 * Run the themes' update list through the filter, as WordPress saves it.
	 *
	 * @param object|null $transient The list. A fresh one by default.
	 *
	 * @return object
	 */
	private function saved( ?object $transient = null ): object {
		return apply_filters( 'pre_set_site_transient_update_themes', $transient ?? new stdClass() );
	}

	/**
	 * A theme is named by its folder, read from its style.css, and hooked
	 * on the themes' update list -- nothing of a plugin's.
	 */
	public function test_a_theme_registers(): void {
		$theme = $this->theme();

		$this->assertTrue( $theme->is_theme() );
		$this->assertSame( 'seller-theme', $theme->slug() );
		$this->assertSame( 'seller-theme', $theme->stylesheet() );
		$this->assertSame( '', $theme->basename() );
		$this->assertSame( 'Seller Theme', $theme->name() );
		$this->assertSame( '8.3', $theme->header( 'RequiresPHP' ) );
		$this->assertSame( 'switch_themes', $theme->config( 'capability' ) );
		$this->assertSame( 'https://site.test/wp-admin/themes.php?page=seller-theme-licence', $theme->settings_url() );

		$this->assertTrue( has_filter( 'pre_set_site_transient_update_themes' ) );
		$this->assertFalse( has_filter( 'pre_set_site_transient_update_plugins' ) );
		$this->assertFalse( has_filter( 'plugins_api' ) );
		$this->assertSame( [], $GLOBALS['up_deactivate'] );
		$this->assertTrue( has_filter( 'admin_post_sugarcommerce_updater_seller_theme_license' ) );

		// By its folder name, as get_template() gives it, too.
		updater_test_reset();
		$this->assertSame( self::DIR, $this->theme( [ 'theme' => 'seller-theme' ] )->config( 'theme_dir' ) );
	}

	/**
	 * A plugin and a theme at once, or a folder that is no theme's, is the
	 * author's mistake.
	 *
	 * @param array<string, mixed> $config What is wrong.
	 */
	#[DataProvider( 'mistakes' )]
	public function test_a_mistake_is_refused( array $config ): void {
		$this->expectException( InvalidArgumentException::class );

		$this->theme( $config );
	}

	/**
	 * Both, a folder that is dots, a path ending in dots, no version, and
	 * itself as its licence.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function mistakes(): array {
		return [
			'both'        => [ [ 'file' => self::FILE ] ],
			'dots'        => [ [ 'theme' => '..' ] ],
			'up a folder' => [ [ 'theme' => '/var/www/themes/..' ] ],
			'no version'  => [ [ 'version' => '' ] ],
			'own licence' => [ [ 'licence' => 'seller-theme' ] ],
		];
	}

	/**
	 * Without a page of its own, the box is on a page under Appearance.
	 */
	public function test_the_box_is_under_appearance(): void {
		$this->theme();

		do_action( 'admin_menu' );

		$page = $GLOBALS['up_pages']['seller-theme-licence'];

		$this->assertSame( 'Seller Theme Licence', $page['title'] );
		$this->assertSame( 'Seller Theme Licence', $page['menu'] );
		$this->assertSame( 'switch_themes', $page['capability'] );

		$GLOBALS['up_can'] = [ 'switch_themes' => true ];

		$html = $this->printed( $page['callback'] );

		$this->assertStringContainsString( '<h1>Seller Theme Licence</h1>', $html );
		$this->assertStringContainsString( 'name="sugarcommerce_updater_seller_theme_key"', $html );
		$this->assertStringContainsString( '>Activate Licence</button>', $html );

		$GLOBALS['up_can'] = [];

		$this->assertSame( '', $this->printed( $page['callback'] ) );
	}

	/**
	 * A theme that places the box itself gets no page.
	 */
	public function test_a_theme_with_its_own_page_gets_none(): void {
		$theme = $this->theme( [ 'settings_url' => 'https://site.test/wp-admin/themes.php?page=seller-options' ] );

		do_action( 'admin_menu' );

		$this->assertSame( [], $GLOBALS['up_pages'] );
		$this->assertStringContainsString( 'data-licence="/sugarcommerce-updater/v1/licences/seller-theme"', $theme->form() );
	}

	/**
	 * A good licence offers the newer version, in the shape WordPress keeps
	 * for a theme.
	 */
	public function test_a_good_licence_is_offered_the_update(): void {
		$theme = $this->theme();

		$this->activated( $theme );
		$this->store(
			[
				'latest' => self::latest(
					'1.2.0',
					[
						'homepage'     => 'https://store.example/products/seller-theme',
						'requires'     => '7.1',
						'requires_php' => '8.4',
					]
				),
			]
		);

		$transient = $this->saved();

		$this->assertSame(
			[
				'id'           => 'https://store.example#seller-theme',
				'theme'        => 'seller-theme',
				'version'      => '1.2.0',
				'new_version'  => '1.2.0',
				'url'          => 'https://store.example/products/seller-theme',
				'package'      => 'https://store.example/download/seller.zip?sig=abc',
				'requires'     => '7.1',
				'requires_php' => '8.4',
			],
			$transient->response['seller-theme']
		);
		$this->assertArrayNotHasKey( 'seller-theme', (array) ( $transient->no_update ?? [] ) );
		$this->assertSame( 'seller-theme', $GLOBALS['up_requests'][0]['args']['body']['product'] );
	}

	/**
	 * Without a home page from the store, the details are the theme's own
	 * `Theme URI`.
	 */
	public function test_the_details_fall_back_to_the_theme_uri(): void {
		$theme = $this->theme();

		$this->activated( $theme );
		$this->store( [ 'latest' => self::latest() ] );

		$this->assertSame( 'https://store.example/seller-theme', $this->saved()->response['seller-theme']['url'] );
	}

	/**
	 * The same version goes in `no_update`, so the auto-update toggle shows.
	 */
	public function test_the_same_version_is_no_update(): void {
		$theme = $this->theme();

		$this->activated( $theme );
		$this->store( [ 'latest' => self::latest( '1.0.0' ) ] );

		$old           = new stdClass();
		$old->response = [ 'seller-theme' => [ 'new_version' => '0.9' ] ];
		$transient     = $this->saved( $old );

		$this->assertSame( '1.0.0', $transient->no_update['seller-theme']['new_version'] );
		$this->assertArrayNotHasKey( 'seller-theme', $transient->response );
	}

	/**
	 * The answer is kept: the Themes screen opened again costs the store
	 * nothing.
	 */
	public function test_the_answer_is_kept(): void {
		$theme = $this->theme();

		$this->activated( $theme );
		$this->store( [ 'latest' => self::latest() ] );

		$this->saved();
		$second = $this->saved();

		$this->assertSame( '1.2.0', $second->response['seller-theme']['new_version'] );
		$this->assertSame( [ 'latest' ], $this->asked() );
	}

	/**
	 * Without a key nothing is offered, and the store is not asked.
	 */
	public function test_nothing_without_a_key(): void {
		$this->theme();
		$this->store( [ 'latest' => self::latest() ] );

		$this->assertSame( [], (array) $this->saved() );
		$this->assertSame( [], $this->asked() );
	}

	/**
	 * A store that is down, or a key it does not take, offers nothing and
	 * leaves the list as it was.
	 *
	 * @param mixed  $answer The store's answer; null for none.
	 * @param string $status The licence's state afterwards.
	 */
	#[DataProvider( 'refusals' )]
	public function test_nothing_when_the_store_says_no( mixed $answer, string $status ): void {
		$theme = $this->theme();

		$this->activated( $theme );

		if ( null !== $answer ) {
			$this->store( [ 'latest' => $answer ] );
		}

		$old           = new stdClass();
		$old->response = [ 'other-theme' => [ 'new_version' => '2.0' ] ];

		$this->assertEquals( $old, $this->saved( clone $old ) );
		$this->assertSame( $status, $theme->state()['status'] );
	}

	/**
	 * Down, a key it does not know, run out, taken away.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public static function refusals(): array {
		return [
			'down'    => [ null, 'active' ],
			'invalid' => [ self::answer( false, 'not_found', null ), 'invalid' ],
			'expired' => [ self::answer( false, 'expired' ), 'expired' ],
			'revoked' => [ self::answer( false, 'revoked' ), 'revoked' ],
		];
	}

	/**
	 * A store that is down is left alone for an hour.
	 */
	public function test_a_store_that_is_down_is_left_alone(): void {
		$theme = $this->theme();

		$this->activated( $theme );

		$this->saved();
		$this->saved();

		$this->assertSame( [ 'latest' ], $this->asked() );
		$this->assertGreaterThan( time(), get_option( 'sugarcommerce_updater_seller_theme' )['retry_at'] );
	}

	/**
	 * An Update URI on the store's host is answered on update_themes_{host},
	 * for this theme only.
	 */
	public function test_an_update_uri_on_the_stores_host_uses_its_filter(): void {
		$theme = $this->theme( [ 'theme' => __DIR__ . '/fixtures/themes/seller-theme-uri' ] );

		$this->assertSame( 'store.example', $theme->update_host() );
		$this->assertTrue( has_filter( 'update_themes_store.example' ) );
		$this->assertFalse( has_filter( 'pre_set_site_transient_update_themes' ) );

		// No key: nothing.
		$this->assertFalse( apply_filters( 'update_themes_store.example', false, [], 'seller-theme-uri', [] ) );

		$this->activated( $theme );
		$this->store( [ 'latest' => self::latest() ] );

		$this->assertFalse( apply_filters( 'update_themes_store.example', false, [], 'other-theme', [] ) );
		$this->assertSame( [], $this->asked() );

		$update = apply_filters( 'update_themes_store.example', false, [ 'Version' => '1.0.0' ], 'seller-theme-uri', [] );

		$this->assertIsArray( $update );
		$this->assertSame( '1.2.0', $update['version'] );
		$this->assertSame( 'seller-theme-uri', $update['theme'] );
		$this->assertSame( 'https://store.example/seller-theme-uri', $update['id'] );
		$this->assertSame( 'https://store.example/download/seller.zip?sig=abc', $update['package'] );
	}

	/**
	 * Activating forgets the themes' update list, and leaves the plugins'.
	 */
	public function test_activating_forgets_the_themes_update_list(): void {
		$theme = $this->theme();

		$this->activated( $theme );

		$this->assertArrayNotHasKey( 'update_themes', $GLOBALS['up_site'] );
		$this->assertArrayHasKey( 'update_plugins', $GLOBALS['up_site'] );
	}

	/**
	 * Switched away from, the theme's check stops.
	 */
	public function test_switching_theme_stops_the_check(): void {
		$theme = $this->theme();

		$this->activated( $theme );
		$this->assertNotFalse( wp_next_scheduled( 'sugarcommerce_updater_check', [ 'seller-theme' ] ) );

		do_action( 'switch_theme', 'other-theme', null, null );

		$this->assertFalse( wp_next_scheduled( 'sugarcommerce_updater_check', [ 'seller-theme' ] ) );
	}

	/**
	 * The notices are on the Themes screen and the licence's page, not the
	 * Plugins screen.
	 */
	public function test_the_notices_are_on_the_themes_screens(): void {
		$this->theme();

		$GLOBALS['up_can'] = [ 'switch_themes' => true ];

		$GLOBALS['up_screen'] = 'themes';
		$this->assertStringContainsString( 'Enter your licence key for Seller Theme', $this->printed( static fn() => do_action( 'admin_notices' ) ) );
		$this->assertStringContainsString( 'themes.php?page=seller-theme-licence', $this->printed( static fn() => do_action( 'admin_notices' ) ) );

		$GLOBALS['up_screen'] = 'plugins';
		$this->assertSame( '', $this->printed( static fn() => do_action( 'admin_notices' ) ) );

		$GLOBALS['up_screen'] = 'appearance_page_seller-theme-licence';
		$GLOBALS['pagenow']   = 'themes.php';
		$_GET['page']         = 'seller-theme-licence';
		$this->assertStringContainsString( 'data-notice="missing"', $this->printed( static fn() => do_action( 'admin_notices' ) ) );
	}

	/**
	 * Words that would say "plugin" say "theme".
	 */
	public function test_the_words_are_a_themes(): void {
		$this->assertSame( 'The store could not tell which product this licence is for. Contact the theme\'s author.', $this->theme()->label( 'error_product_required' ) );
		$this->assertSame( 'The store could not tell which product this licence is for. Contact the plugin\'s author.', $this->register()->label( 'error_product_required' ) );
	}

	/**
	 * A theme of a suite is updated with the suite's key, for its own
	 * product, and has no page of its own.
	 */
	public function test_a_theme_in_a_suite(): void {
		$suite = Updater::register(
			[
				'slug'     => 'suite',
				'name'     => 'Suite Pro',
				'store'    => 'https://store.example',
				'product'  => 'suite-pro',
				'resolver' => 'updater_test_resolve',
			]
		);
		$theme = $this->theme( [ 'licence' => 'suite' ] );

		do_action( 'admin_menu' );
		$this->assertSame( [], $GLOBALS['up_pages'] );
		$this->assertFalse( (bool) $theme->config( 'notices' ) );

		// Not active yet: nothing, and nothing asked.
		$this->store( [ 'latest' => self::latest() ] );
		$this->assertSame( [], (array) $this->saved() );
		$this->assertSame( [], $this->asked() );

		$this->activated( $suite );
		$this->store( [ 'latest' => self::latest() ] );

		$this->assertSame( '1.2.0', $this->saved()->response['seller-theme']['new_version'] );
		$this->assertSame( 'KEY-1234-ABCD', $GLOBALS['up_requests'][0]['args']['body']['key'] );
		$this->assertSame( 'seller-theme', $GLOBALS['up_requests'][0]['args']['body']['product'] );
		$this->assertSame( 'active', $suite->state()['status'] );
	}
}
