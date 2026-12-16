<?php
/**
 * What the plugin or theme is, and what everything is named.
 *
 * @package   SugarCommerce\Updater
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Traits\Updater;

use Closure;
use SugarCommerce\Updater\Labels;
use WP_Error;

/**
 * The plugin's or theme's names, headers and addresses, its words, and
 * its errors.
 *
 * @since 1.0.0
 */
trait Plugin {

	/**
	 * The configuration, normalised.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * The plugin's headers, read when first asked for.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $headers = null;

	/**
	 * Every word, translated when first asked for.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $labels = null;

	/**
	 * The plugin's slug.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function slug(): string {
		return $this->config['slug'];
	}

	/**
	 * The plugin's basename, `folder/file.php`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function basename(): string {
		return $this->config['basename'];
	}

	/**
	 * The theme's folder name -- its stylesheet, what WordPress keys its
	 * updates by -- or '' for a plugin or a licence on its own.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function stylesheet(): string {
		return $this->config['theme'];
	}

	/**
	 * Whether this is a theme's licence and updates.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_theme(): bool {
		return '' !== $this->config['theme'];
	}

	/**
	 * The plugin's name: as configured, or its `Plugin Name` (a theme's
	 * `Theme Name`) header.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function name(): string {
		if ( '' !== $this->config['name'] ) {
			return $this->config['name'];
		}

		return '' !== $this->header( 'Name' ) ? $this->header( 'Name' ) : $this->config['slug'];
	}

	/**
	 * The version installed.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function version(): string {
		return $this->config['version'];
	}

	/**
	 * One configuration value, normalised.
	 *
	 * @param string $key The key.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	public function config( string $key ): mixed {
		return $this->config[ $key ] ?? null;
	}

	/**
	 * One of the plugin's own headers, or the theme's (from its
	 * style.css).
	 *
	 * `Name`, `PluginURI` (a theme's `ThemeURI`), `Description`, `Author`,
	 * `AuthorURI`, `RequiresWP`, `RequiresPHP` or `UpdateURI`.
	 *
	 * @param string $key The header.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function header( string $key ): string {
		$theme = $this->is_theme();

		// A licence with no plugin or theme of its own has no headers.
		if ( '' === $this->config['file'] && ! $theme ) {
			return '';
		}

		$this->headers ??= array_map(
			'strval',
			get_file_data(
				$theme ? $this->config['theme_dir'] . '/style.css' : $this->config['file'],
				[
					'Name'        => $theme ? 'Theme Name' : 'Plugin Name',
					'PluginURI'   => 'Plugin URI',
					'ThemeURI'    => 'Theme URI',
					'Description' => 'Description',
					'Author'      => 'Author',
					'AuthorURI'   => 'Author URI',
					'RequiresWP'  => 'Requires at least',
					'RequiresPHP' => 'Requires PHP',
					'UpdateURI'   => 'Update URI',
				],
				$theme ? 'theme' : 'plugin'
			)
		);

		return $this->headers[ $key ] ?? '';
	}

	/**
	 * Where the licence form lives: the `settings_url`, or without one,
	 * the Plugins screen for a plugin and the page under Appearance for a
	 * theme.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function settings_url(): string {
		if ( '' !== $this->config['settings_url'] ) {
			return $this->config['settings_url'];
		}

		return $this->is_theme() ? admin_url( 'themes.php?page=' . $this->page() ) : admin_url( 'plugins.php' );
	}

	/**
	 * The `page` of a theme's licence page under Appearance:
	 * `{slug}-licence`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function page(): string {
		return $this->config['slug'] . '-licence';
	}

	/**
	 * The host whose `update_plugins_{host}` (a theme's
	 * `update_themes_{host}`) filter answers for this plugin, or an empty
	 * string when updates come through the update list instead.
	 *
	 * Only when the plugin's `Update URI` header names the store's own
	 * host. Then WordPress does not ask wordpress.org about the plugin at
	 * all -- so a free plugin there with the same folder name can never
	 * be offered over it -- and asks this instead.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function update_host(): string {
		$uri = trim( $this->header( 'UpdateURI' ) );

		if ( '' === $uri ) {
			return '';
		}

		// As core reads it: a URI without a scheme is given one.
		$host  = (string) wp_parse_url( str_contains( $uri, '://' ) ? $uri : 'http://' . $uri, PHP_URL_HOST );
		$store = (string) wp_parse_url( $this->config['store'], PHP_URL_HOST );

		return '' !== $host && strtolower( $host ) === strtolower( $store ) ? $host : '';
	}

	/**
	 * The address of one of the store's licence routes.
	 *
	 * @param string $action `activate`, `validate`, `deactivate` or `latest`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function endpoint( string $action ): string {
		return sprintf( '%s/wp-json/%s/licenses/%s', $this->config['store'], $this->config['namespace'], rawurlencode( $action ) );
	}

	/**
	 * Where this site is, to the store: its home URL.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function location(): string {
		return home_url();
	}

	/**
	 * The name everything this plugin keeps or listens for is built from:
	 * `{prefix}_{slug}`, with the slug's hyphens as underscores.
	 *
	 * The option is called this, the form's fields start with it, and
	 * admin-post.php's action is it plus `_license`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function id(): string {
		return $this->config['prefix'] . '_' . str_replace( '-', '_', $this->config['slug'] );
	}

	/**
	 * One hook's name: `{prefix}_{name}`.
	 *
	 * @param string $name The hook, without the prefix.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function hook_name( string $name ): string {
		return $this->config['prefix'] . '_' . $name;
	}

	/**
	 * One word or sentence, as configured or translated.
	 *
	 * The plugin's own words are asked for here, the first time one is
	 * shown, when it gave them as a function: a plugin that registers before
	 * `init` may not translate anything yet.
	 *
	 * @param string $key       The label.
	 * @param mixed  ...$values Anything it has placeholders for.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function label( string $key, mixed ...$values ): string {
		if ( null === $this->labels ) {
			$own = $this->config['labels'];
			$own = $own instanceof Closure ? $own() : $own;

			$this->labels = array_merge( Labels::defaults(), $this->is_theme() ? Labels::theme() : [], array_map( 'strval', (array) $own ) );
		}

		$label = $this->labels[ $key ] ?? $key;

		return [] === $values ? $label : vsprintf( $label, array_map( 'strval', $values ) );
	}

	/**
	 * The error for a reason, in plain English.
	 *
	 * The code is the reason as the store said it; the message is what a
	 * person is shown -- always one of the labels, never the store's own
	 * words. The store's answer, when there was one, is the error's data.
	 *
	 * @param string     $reason The reason.
	 * @param array|null $answer The store's answer.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	public function error( string $reason, ?array $answer = null ): WP_Error {
		$key = 'error_' . $reason;

		$message = $this->label( $key );

		if ( $message === $key ) {
			$message = $this->label( 'error_unknown' );
		}

		return new WP_Error( '' !== $reason ? $reason : 'unknown', $message, null === $answer ? null : [ 'answer' => $answer ] );
	}

	/**
	 * A date as the site writes them.
	 *
	 * @param int $timestamp The moment.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function date( int $timestamp ): string {
		$format = (string) get_option( 'date_format' );

		return (string) wp_date( '' !== $format ? $format : 'j F Y', $timestamp );
	}
}
