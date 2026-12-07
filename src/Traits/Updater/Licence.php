<?php
/**
 * The key, and this site's seat.
 *
 * @package   SugarCommerce\Updater
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Updater\Traits\Updater;

use SugarCommerce\Updater\Models\Answer;
use SugarCommerce\Updater\Models\Licence as State;
use SugarCommerce\Updater\Models\Status;
use SugarCommerce\Updater\Updater;
use WP_Error;

/**
 * Activate, Deactivate, the scheduled check, and what is kept about them.
 *
 * A plugin whose licence is another's (`licence`) keeps none of this: its
 * key, its state and the buttons are the other's, asked through holder().
 *
 * @since 1.0.0
 */
trait Licence {

	/**
	 * The licence key, as entered. Empty when there is none.
	 *
	 * Never printed: the form shows it masked, the REST route its last four.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function key(): string {
		if ( $this->is_member() ) {
			return $this->holder()?->key() ?? '';
		}

		return (string) $this->stored()['key'];
	}

	/**
	 * What is known about the licence.
	 *
	 * What the store said the last time it answered; nothing here asks
	 * it. check() does. `activated_at` is when this site first held a
	 * seat with this key -- null for a key that has never been active
	 * here -- and `unreachable_since` when the check first failed to reach
	 * the store, while it still does.
	 *
	 * @return array{status: string, reason: string, expires_at: int|null, activations: int|null, max: int|null, checked_at: int|null, activated_at: int|null, unreachable_since: int|null}
	 * @since 1.0.0
	 */
	public function state(): array {
		if ( $this->is_member() ) {
			return $this->holder()?->state() ?? ( new State() )->to_array();
		}

		return $this->licence()->to_array();
	}

	/**
	 * Whether this plugin's licence is another's: one key for a suite of
	 * plugins, entered once.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_member(): bool {
		return '' !== $this->config['licence'];
	}

	/**
	 * The plugin whose licence this one's is: itself, or the one named in
	 * `licence` -- null while that one is not registered.
	 *
	 * @return Updater|null
	 * @since 1.0.0
	 */
	public function holder(): ?Updater {
		return $this->is_member() ? Updater::get( $this->config['licence'] ) : $this;
	}

	/**
	 * The plugins whose licence is this one's.
	 *
	 * @return array<string, Updater> By slug.
	 * @since 1.0.0
	 */
	public function members(): array {
		return array_filter(
			Updater::all(),
			fn( Updater $updater ): bool => $updater->config( 'licence' ) === $this->config['slug']
		);
	}

	/**
	 * The download link of a product this key is for: the newest version
	 * of one of a suite's plugins that is not installed yet, to install.
	 *
	 * Asked of the store every time, for a key active here; never kept.
	 *
	 * @param string $product The store's product id or slug.
	 *
	 * @return string|WP_Error The link -- https, on the store's host -- or
	 *                         why there is none.
	 * @since 1.0.0
	 */
	public function package( string $product ): string|WP_Error {
		$holder = $this->holder();
		$key    = $this->key();

		if ( null === $holder || '' === $key ) {
			return $this->error( 'no_key' );
		}

		$refusal = self::refusal( $this->state() );

		if ( '' !== $refusal ) {
			return $this->error( $refusal );
		}

		$answer = $this->client->send(
			'latest',
			[
				'key'      => $key,
				'product'  => trim( $product ),
				'location' => $this->location(),
			]
		);

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		if ( ! $answer->ok ) {
			return $this->error( $answer->reason, $answer->to_array() );
		}

		$package = $answer->release->package ?? '';

		return '' !== $package ? $package : $this->error( 'no_package' );
	}

	/**
	 * Claim this site's seat with a key.
	 *
	 * Whatever the store says about the key is kept, so a key it does not
	 * know stays to be corrected and the notices say why. A store that
	 * cannot be reached, or asks to be asked again, changes nothing.
	 *
	 * @param string $key The key. Empty: the one kept here, so activating
	 *                    again after Deactivate is one click.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	public function activate( #[\SensitiveParameter] string $key = '' ): true|WP_Error {
		if ( $this->is_member() ) {
			return $this->holder()?->activate( $key ) ?? $this->error( 'no_key' );
		}

		$key = trim( sanitize_text_field( $key ) );
		$key = '' !== $key ? $key : $this->key();

		if ( '' === $key ) {
			return $this->error( 'key_required' );
		}

		if ( ! $this->attempt() ) {
			return $this->error( 'too_many_attempts' );
		}

		$answer = $this->client->send(
			'activate',
			[
				'key'         => $key,
				'product'     => $this->config['product'],
				'location'    => $this->location(),
				'environment' => self::environment(),
				'version'     => $this->config['version'],
			]
		);

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		if ( ! in_array( $answer->reason, Updater::ANSWERS, true ) ) {
			return $this->error( $answer->reason, $answer->to_array() );
		}

		$this->record( $key, $answer );
		$this->forget();

		if ( ! $answer->ok ) {
			return $this->error( $answer->reason, $answer->to_array() );
		}

		$this->schedule();

		return true;
	}

	/**
	 * Release this site's seat.
	 *
	 * The key is kept, so activating again is one click. A seat the store
	 * says this site does not hold, or a key it no longer knows, is
	 * already released, and that is what was asked for.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	public function deactivate(): true|WP_Error {
		if ( $this->is_member() ) {
			return $this->holder()?->deactivate() ?? $this->error( 'no_key' );
		}

		$key = $this->key();

		if ( '' === $key ) {
			return $this->error( 'no_key' );
		}

		$answer = $this->client->send(
			'deactivate',
			[
				'key'      => $key,
				'product'  => $this->config['product'],
				'location' => $this->location(),
			]
		);

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		if ( ! $answer->ok && ! in_array( $answer->reason, [ 'location_not_active', 'not_found' ], true ) ) {
			return $this->error( $answer->reason, $answer->to_array() );
		}

		$this->record( $key, new Answer( false, 'deactivated', $answer->license ) );

		$this->forget();
		$this->unschedule();

		return true;
	}

	/**
	 * Ask the store whether the key is still good, and keep the answer.
	 *
	 * What the scheduled check runs. Finds out about a licence that ran
	 * out, was renewed, was taken away, or had this site's seat released
	 * from the account page -- without waiting for an update to be
	 * refused. A store that cannot be reached changes nothing that is
	 * known, but is noted: `unreachable_since` in the state, from the
	 * first check that failed until one is answered.
	 *
	 * @return array The state afterwards. See state().
	 * @since 1.0.0
	 */
	public function check(): array {
		if ( $this->is_member() ) {
			return $this->holder()?->check() ?? $this->state();
		}

		$key = $this->key();

		if ( '' === $key ) {
			return $this->state();
		}

		$answer = $this->client->send(
			'validate',
			[
				'key'      => $key,
				'product'  => $this->config['product'],
				'location' => $this->location(),
			]
		);

		if ( ! is_wp_error( $answer ) && in_array( $answer->reason, Updater::ANSWERS, true ) ) {
			$this->record( $key, $answer );
		} elseif ( is_wp_error( $answer ) && 'unreachable' === $answer->get_error_code() ) {
			$stored = $this->stored();

			if ( (int) $stored['unreachable_since'] < 1 ) {
				$stored['unreachable_since'] = time();
				$this->save( $stored );
			}
		}

		return $this->state();
	}

	/**
	 * Why a licence in this state gets no updates or downloads, as the
	 * store would say it, or '' for one that does.
	 *
	 * @param array $state See state().
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function refusal( array $state ): string {
		return match ( $state['status'] ) {
			'active'   => '',
			'expired'  => 'expired',
			'revoked'  => 'revoked',
			'invalid'  => 'not_found',
			'inactive' => 'location_not_active',
			default    => 'no_key',
		};
	}

	/**
	 * The state, as its model.
	 *
	 * @return State
	 * @since 1.0.0
	 */
	private function licence(): State {
		$kept   = (array) $this->stored()['state'];
		$status = Status::tryFrom( (string) ( $kept['status'] ?? '' ) ) ?? Status::None;
		$int    = static fn( mixed $value ): ?int => is_numeric( $value ) ? (int) $value : null;

		$stored = $this->stored();
		$since  = static fn( mixed $value ): ?int => is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;

		// No key is no licence, whatever was said about the last one.
		if ( '' === $this->key() ) {
			return new State();
		}

		return new State(
			$status,
			(string) ( $kept['reason'] ?? '' ),
			$int( $kept['expires_at'] ?? null ),
			$int( $kept['activations'] ?? null ),
			$int( $kept['max'] ?? null ),
			$int( $kept['checked_at'] ?? null ),
			$since( $stored['activated_at'] ),
			$since( $stored['unreachable_since'] )
		);
	}

	/**
	 * Count one activation, unless there have been too many lately.
	 *
	 * @return bool False when this one is over the limit.
	 * @since 1.0.0
	 */
	private function attempt(): bool {
		$name  = $this->id() . '_attempts';
		$kept  = get_transient( $name );
		$now   = time();
		$count = is_array( $kept ) && (int) ( $kept['until'] ?? 0 ) > $now ? (int) ( $kept['count'] ?? 0 ) : 0;
		$until = 0 === $count ? $now + Updater::ATTEMPT_WINDOW : (int) $kept['until'];

		if ( $count >= Updater::ATTEMPTS ) {
			return false;
		}

		set_transient(
			$name,
			[
				'count' => $count + 1,
				'until' => $until,
			],
			max( 1, $until - $now )
		);

		return true;
	}

	/**
	 * Keep what the store said about a key.
	 *
	 * @param string $key    The key it was about.
	 * @param Answer $answer The store's answer.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function record( #[\SensitiveParameter] string $key, Answer $answer ): void {
		$previous = $this->state();
		$stored   = $this->stored();
		$license  = $answer->license ?? [];
		$status   = Status::for_reason( $answer->reason );

		// When this site first held a seat with this key: forgotten with
		// the key it was for. A key that has run out stays usable -- as
		// far as the plugin decides -- only where it was active before.
		if ( $key !== $stored['key'] ) {
			$stored['activated_at'] = 0;
		}

		if ( Status::Active === $status && (int) $stored['activated_at'] < 1 ) {
			$stored['activated_at'] = time();
		}

		$stored['unreachable_since'] = 0;
		$stored['key']               = $key;
		$stored['state'] = ( new State(
			$status,
			$answer->reason,
			$license['expires_at'] ?? null,
			$license['activations'] ?? null,
			$license['max'] ?? null,
			time()
		) )->to_array();

		$this->save( $stored );

		$state = $this->state();

		if ( $state['status'] !== $previous['status'] || $state['reason'] !== $previous['reason'] ) {
			/**
			 * Fires when what is known about a licence changes.
			 *
			 * @param array   $state    The state now. See Updater::state().
			 * @param array   $previous The state before.
			 * @param Updater $updater  The plugin it is about.
			 */
			do_action( $this->hook_name( 'state_changed' ), $state, $previous, $this );
		}
	}

	/**
	 * Everything kept for this plugin.
	 *
	 * @return array{key: string, state: array, latest: array|null, retry_at: int, activated_at: int, unreachable_since: int}
	 * @since 1.0.0
	 */
	private function stored(): array {
		$stored = get_option( $this->id(), [] );

		return array_merge(
			[
				'key'               => '',
				'state'             => [],
				'latest'            => null,
				'retry_at'          => 0,
				'activated_at'      => 0,
				'unreachable_since' => 0,
			],
			is_array( $stored ) ? $stored : []
		);
	}

	/**
	 * Keep it, in one option: loaded on every page for a licence read on
	 * every page (`autoload`), otherwise only when it is asked for.
	 *
	 * @param array $stored Everything kept.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function save( array $stored ): void {
		update_option( $this->id(), $stored, $this->config['autoload'] );
	}
}
