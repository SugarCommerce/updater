<?php
/**
 * Configuration, hooks and the scheduled check.
 *
 * @package   SugarCommerce\Updater
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Traits\Updater;

use Closure;
use InvalidArgumentException;
use SugarCommerce\Network\Remote\SafeUrl;
use SugarCommerce\Updater\Rest\Controller;
use SugarCommerce\Updater\Updater;

/**
 * Checking what register() was given, attaching what it needs, and keeping
 * the check scheduled while the licence is active or has run out.
 *
 * @since 1.0.0
 */
trait Setup {

	/**
	 * How often the licence may be checked: WordPress's own schedules.
	 *
	 * @var string[]
	 */
	private static array $checks = [ 'hourly', 'twicedaily', 'daily', 'weekly' ];

	/**
	 * Keep the check scheduled while the licence is active, or has run
	 * out -- so a renewal at the store is noticed. What runs on
	 * `admin_init`.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function keep_scheduled(): void {
		// The schedule is loaded on every request anyway; the licence's
		// option is not, so it is only read when there is something to fix.
		if ( false !== wp_next_scheduled( $this->hook_name( 'check' ), [ $this->config['slug'] ] ) ) {
			return;
		}

		if ( in_array( $this->state()['status'], [ 'active', 'expired' ], true ) ) {
			$this->schedule();
		}
	}

	/**
	 * Keep an `autoload` licence's option among those WordPress loads on
	 * every request, there even before a key is entered: a licence read
	 * on every page (whether an add-on may run) is then never a query of
	 * its own, and an option that is not there would be one each time.
	 * What runs on `admin_init`; nothing is read with it already loaded.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function keep_loaded(): void {
		$id = $this->id();

		if ( array_key_exists( $id, wp_load_alloptions() ) ) {
			return;
		}

		if ( false === get_option( $id ) ) {
			add_option( $id, [], '', true );

			return;
		}

		wp_set_option_autoload( $id, true );
	}

	/**
	 * Stop the check. What runs when the plugin is deactivated.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( $this->hook_name( 'check' ), [ $this->config['slug'] ] );
	}

	/**
	 * Start the check, `check` apart (weekly unless set), unless it is
	 * already scheduled.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function schedule(): void {
		$hook  = $this->hook_name( 'check' );
		$args  = [ $this->config['slug'] ];
		$every = $this->config['check'];
		$after = [
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
		][ $every ] ?? WEEK_IN_SECONDS;

		if ( false === wp_next_scheduled( $hook, $args ) ) {
			wp_schedule_event( time() + $after, $every, $hook, $args );
		}
	}

	/**
	 * Attach the hooks.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function hook(): void {
		$basename = $this->config['basename'];

		// A theme: its updates, and a page under Appearance for its box
		// when it has no page of its own.
		if ( $this->is_theme() ) {
			$host = $this->update_host();

			if ( '' !== $host ) {
				add_filter( 'update_themes_' . $host, [ $this->updates, 'offer_theme' ], 10, 3 );
			} else {
				add_filter( 'pre_set_site_transient_update_themes', [ $this->updates, 'themes' ] );
			}

			if ( ! $this->is_member() && '' === $this->config['settings_url'] ) {
				add_action( 'admin_menu', [ $this->admin, 'menu' ] );
			}
		}

		// A plugin: its updates, its "View details" window, its row.
		if ( '' !== $this->config['file'] ) {
			$host = $this->update_host();

			if ( '' !== $host ) {
				add_filter( 'update_plugins_' . $host, [ $this->updates, 'offer' ], 10, 3 );
			} else {
				add_filter( 'pre_set_site_transient_update_plugins', [ $this->updates, 'transient' ] );
			}

			add_filter( 'plugins_api', [ $this->updates, 'info' ], 20, 3 );

			add_action( 'after_plugin_row_' . $basename, [ $this->admin, 'row' ], 10, 0 );
			add_filter( 'plugin_action_links_' . $basename, [ $this->admin, 'links' ] );
		}

		if ( $this->config['notices'] ) {
			add_action( 'admin_notices', [ $this->admin, 'notices' ] );
		}

		// A licence of another's has no key, form or check of its own.
		if ( $this->is_member() ) {
			return;
		}

		// The no-JavaScript form posts to admin-post.php, which fires
		// admin_init before its own action, so the form is handled there
		// either way; listening on admin_init too is what lets an embedded
		// form post from inside a settings page's. The script uses REST.
		add_action( 'admin_post_' . $this->id() . '_license', [ $this->admin, 'listen' ] );
		add_action( 'admin_init', [ $this->admin, 'listen' ] );
		add_action( 'admin_init', [ $this, 'keep_scheduled' ] );

		if ( $this->config['autoload'] ) {
			add_action( 'admin_init', [ $this, 'keep_loaded' ] );
		}

		add_action( 'admin_notices', [ $this->admin, 'outcome' ] );

		if ( '' !== $this->config['file'] ) {
			register_deactivation_hook( $this->config['file'], [ $this, 'unschedule' ] );
		}

		// Switched away from, a theme's code stops loading; its check is
		// put back on the next admin page if it is still in use, as a
		// child theme's parent.
		if ( $this->is_theme() ) {
			add_action( 'switch_theme', [ $this, 'unschedule' ], 10, 0 );
		}

		Controller::listen();

		if ( ! isset( self::$listening[ $this->config['prefix'] ] ) ) {
			self::$listening[ $this->config['prefix'] ] = true;

			add_action( $this->hook_name( 'check' ), [ self::class, 'scheduled' ] );
		}
	}

	/**
	 * The kind of site this is, in the store's words.
	 *
	 * @return string `production`, `staging` or `local`.
	 * @since 1.0.0
	 */
	private static function environment(): string {
		return match ( wp_get_environment_type() ) {
			'staging'              => 'staging',
			'development', 'local' => 'local',
			default                => 'production',
		};
	}

	/**
	 * Check and complete a configuration.
	 *
	 * @param array<string, mixed> $config As given.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When a required key is missing, or
	 *                                  the store or its namespace is not
	 *                                  one to send a licence key to.
	 * @since 1.0.0
	 */
	private static function normalise( array $config ): array {
		$filled = static fn( string $key ): bool => isset( $config[ $key ] ) && is_scalar( $config[ $key ] ) && '' !== trim( (string) $config[ $key ] );

		if ( $filled( 'file' ) && $filled( 'theme' ) ) {
			throw new InvalidArgumentException( 'Updater::register() needs "file" for a plugin or "theme" for a theme, not both.' );
		}

		// Without a file or a theme, a licence on its own: a key for a
		// suite, which names itself.
		$required = $filled( 'file' ) || $filled( 'theme' ) ? [ 'version', 'store', 'product' ] : [ 'slug', 'name', 'store', 'product' ];

		foreach ( $required as $key ) {
			if ( ! $filled( $key ) ) {
				throw new InvalidArgumentException( esc_html( sprintf( 'Updater::register() needs "%s".', $key ) ) );
			}
		}

		$store = untrailingslashit( trim( (string) $config['store'] ) );

		// The key is sent there: over https, to a plain host, nowhere else.
		if ( ! self::is_store_address( $store ) ) {
			throw new InvalidArgumentException( 'Updater::register() needs "store" to be the https address of the store.' );
		}

		$namespace = trim( (string) ( $config['namespace'] ?? 'sugarcart/v1' ), '/' );

		if ( 1 !== preg_match( '#^[A-Za-z0-9_-]+(/[A-Za-z0-9_.-]+)*$#D', $namespace ) || str_contains( $namespace, '..' ) ) {
			throw new InvalidArgumentException( 'Updater::register() needs "namespace" to be a REST namespace, like "sugarcart/v1".' );
		}

		$file     = (string) ( $config['file'] ?? '' );
		$basename = '' !== $file ? plugin_basename( $file ) : '';
		$folder   = dirname( $basename );
		[ $theme, $theme_dir ] = self::theme_folder( (string) ( $config['theme'] ?? '' ) );
		$named    = '' !== $theme ? $theme : ( '.' !== $folder ? $folder : basename( $basename, '.php' ) );
		$slug     = sanitize_key( (string) ( $config['slug'] ?? $named ) );
		$prefix   = sanitize_key( (string) ( $config['prefix'] ?? '' ) );
		$cache    = (int) ( $config['cache'] ?? Updater::CACHE );
		$licence  = sanitize_key( (string) ( $config['licence'] ?? '' ) );
		$check    = (string) ( $config['check'] ?? 'weekly' );

		if ( '' !== $licence && ( ( '' === $file && '' === $theme ) || $licence === $slug ) ) {
			throw new InvalidArgumentException( 'Updater::register() needs "licence" to name another licence, for a plugin with a "file" or a "theme".' );
		}

		return [
			'file'         => $file,
			'basename'     => $basename,
			'theme'        => $theme,
			'theme_dir'    => $theme_dir,
			'slug'         => $slug,
			'licence'      => $licence,
			'check'        => in_array( $check, self::$checks, true ) ? $check : 'weekly',
			'version'      => trim( (string) ( $config['version'] ?? '' ) ),
			'store'        => $store,
			'product'      => trim( (string) $config['product'] ),
			'name'         => (string) ( $config['name'] ?? '' ),
			'description'  => (string) ( $config['description'] ?? '' ),
			'namespace'    => $namespace,
			'prefix'       => '' !== $prefix ? $prefix : 'sugarcommerce_updater',
			'capability'   => (string) ( $config['capability'] ?? ( '' !== $theme ? 'switch_themes' : 'activate_plugins' ) ),
			'renew_url'    => esc_url_raw( (string) ( $config['renew_url'] ?? $store ) ),
			'account_url'  => esc_url_raw( (string) ( $config['account_url'] ?? $store ) ),
			'settings_url' => esc_url_raw( (string) ( $config['settings_url'] ?? '' ) ),
			'cache'        => max( MINUTE_IN_SECONDS, min( Updater::CACHE_LIMIT, $cache ) ),
			'labels'       => ( $config['labels'] ?? [] ) instanceof Closure ? $config['labels'] : (array) ( $config['labels'] ?? [] ),
			'notices'      => (bool) ( $config['notices'] ?? '' === $licence ),
			'resolver'     => is_callable( $config['resolver'] ?? null ) ? $config['resolver'] : null,
			'autoload'     => (bool) ( $config['autoload'] ?? false ),
		];
	}

	/**
	 * A theme's folder name and its directory, from `theme`: the
	 * directory (`__DIR__` in functions.php, get_template_directory()),
	 * or the folder name (get_template()).
	 *
	 * @param string $theme As given; '' for none.
	 *
	 * @return array{0: string, 1: string} The folder name and directory, or two empty strings.
	 *
	 * @throws InvalidArgumentException When it is not a folder name a theme can have.
	 * @since 1.0.0
	 */
	private static function theme_folder( string $theme ): array {
		$theme = trim( $theme );

		if ( '' === $theme ) {
			return [ '', '' ];
		}

		$path   = str_contains( $theme, '/' ) || str_contains( $theme, '\\' );
		$dir    = $path ? untrailingslashit( wp_normalize_path( $theme ) ) : '';
		$folder = $path ? basename( $dir ) : $theme;

		if ( 1 !== preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/D', $folder ) ) {
			throw new InvalidArgumentException( 'Updater::register() needs "theme" to be the theme\'s folder, or its name.' );
		}

		return [ $folder, $path ? $dir : get_theme_root( $folder ) . '/' . $folder ];
	}

	/**
	 * Whether an address is one a store may have: https, a plain host that
	 * is not a metadata service, no credentials, no query or fragment. No
	 * DNS: what register() can say before anything is asked.
	 *
	 * @param string $url The address.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function is_store_address( string $url ): bool {
		if ( null !== ( new SafeUrl( https_only: true ) )->malformed( $url ) ) {
			return false;
		}

		$parts = (array) wp_parse_url( $url );

		return ! isset( $parts['query'] ) && ! isset( $parts['fragment'] );
	}
}
