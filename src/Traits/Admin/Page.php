<?php
/**
 * A theme's licence page under Appearance.
 *
 * @package   SugarCommerce\Updater
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Traits\Admin;

/**
 * Where a theme's licence box goes when the theme has no page of its own.
 *
 * A plugin's box can sit in a row under it on the Plugins screen; the
 * Themes screen has no rows, so a theme gets the WordPress way of adding
 * one screen for it: Appearance › "{Theme} Licence", the box and nothing
 * else. A theme that names a `settings_url` places the box itself and gets
 * no page.
 *
 * @since 1.0.0
 */
trait Page {

	/**
	 * Add the page under Appearance. What runs on `admin_menu`.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function menu(): void {
		$title = $this->updater->label( 'page_title', $this->updater->name() );

		add_theme_page( $title, $title, (string) $this->updater->config( 'capability' ), $this->updater->page(), [ $this, 'page' ] );
	}

	/**
	 * Print the page: a heading, and the box.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function page(): void {
		if ( ! current_user_can( (string) $this->updater->config( 'capability' ) ) ) {
			return;
		}

		printf(
			'<div class="wrap %1$s"><h1>%2$s</h1>%3$s</div>',
			esc_attr( $this->updater->id() . '-page' ),
			esc_html( $this->updater->label( 'page_title', $this->updater->name() ) ),
			$this->form() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in form().
		);
	}
}
