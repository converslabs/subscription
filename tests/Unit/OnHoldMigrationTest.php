<?php
/**
 * Tests for the migration of `on-hold` subscriptions to `on_hold`.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	// Option and cache stubs. Each is guarded and behaves the same in every
	// test file that declares it, so load order does not matter.
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $key, $value, $autoload = null ) {
			$GLOBALS['wp_options'][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( 'clean_post_cache' ) ) {
		function clean_post_cache( $post_id ) {
			$GLOBALS['wp_cleaned_posts'][] = (int) $post_id;
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Upgrade;

	/**
	 * Subscriptions paused by the old Helper::pause_subscription() are stored
	 * as the unregistered `on-hold`. The upgrade moves them to `on_hold`, a
	 * batch per request, and stops once none is left.
	 */
	class OnHoldMigrationTest extends TestCase {

		/**
		 * The wpdb in use before the test.
		 *
		 * @var mixed
		 */
		private $previous_wpdb;

		/**
		 * An empty posts table and no options.
		 */
		protected function setUp(): void {
			$this->previous_wpdb           = $GLOBALS['wpdb'] ?? null;
			$GLOBALS['wp_options']         = [];
			$GLOBALS['wp_cleaned_posts']   = [];
			$GLOBALS['applied_actions']    = [];
			$GLOBALS['wpdb']               = new class() {
				/**
				 * Posts table name.
				 *
				 * @var string
				 */
				public $posts = 'wp_posts';

				/**
				 * Rows: ID => [ post_type, post_status ].
				 *
				 * @var array
				 */
				public $rows = [];

				/**
				 * Statements run, for counting.
				 *
				 * @var array
				 */
				public $queries = [];

				/**
				 * Keep the query and its arguments together.
				 *
				 * @param string $query Query.
				 * @param mixed  ...$args Arguments, or one array of them.
				 *
				 * @return array
				 */
				public function prepare( $query, ...$args ) {
					if ( 1 === count( $args ) && is_array( $args[0] ) ) {
						$args = $args[0];
					}
					return [ $query, $args ];
				}

				/**
				 * The IDs of posts of a type in a status, in ID order, limited.
				 *
				 * @param array $prepared Prepared query.
				 *
				 * @return string[]
				 */
				public function get_col( $prepared ) {
					list( $type, $status, $limit ) = $prepared[1];

					$ids = [];
					ksort( $this->rows );
					foreach ( $this->rows as $id => $row ) {
						if ( $row[0] === $type && $row[1] === $status ) {
							$ids[] = (string) $id;
						}
					}
					return array_slice( $ids, 0, $limit );
				}

				/**
				 * Set the status of listed posts still of the type and old status.
				 *
				 * @param array $prepared Prepared query.
				 *
				 * @return int Rows changed.
				 */
				public function query( $prepared ) {
					$this->queries[] = $prepared;
					$args            = $prepared[1];
					list( $new, $type, $old ) = array_slice( $args, 0, 3 );

					$changed = 0;
					foreach ( array_slice( $args, 3 ) as $id ) {
						if ( isset( $this->rows[ $id ] ) && $this->rows[ $id ] === [ $type, $old ] ) {
							$this->rows[ $id ][1] = $new;
							++$changed;
						}
					}
					return $changed;
				}
			};
		}

		/**
		 * Put the previous wpdb back.
		 */
		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}

		/**
		 * Add rows.
		 *
		 * @param string $status Status.
		 * @param int    $count  How many.
		 * @param string $type   Post type.
		 */
		private function add_rows( string $status, int $count, string $type = 'subscrpt_order' ): void {
			$next = count( $GLOBALS['wpdb']->rows ) + 1;
			for ( $i = 0; $i < $count; $i++ ) {
				$GLOBALS['wpdb']->rows[ $next + $i ] = [ $type, $status ];
			}
		}

		/**
		 * How many rows of a type are in a status.
		 *
		 * @param string $status Status.
		 * @param string $type   Post type.
		 *
		 * @return int
		 */
		private function count_rows( string $status, string $type = 'subscrpt_order' ): int {
			return count(
				array_filter(
					$GLOBALS['wpdb']->rows,
					static function ( $row ) use ( $status, $type ) {
						return $row === [ $type, $status ];
					}
				)
			);
		}

		/**
		 * Whether the migration recorded itself as done.
		 *
		 * @return bool
		 */
		private function done(): bool {
			return ! empty( $GLOBALS['wp_options'][ Upgrade::ON_HOLD_MIGRATED_OPTION ] );
		}

		/**
		 * A small store is migrated in one request and marked done.
		 */
		public function test_moves_on_hold_subscriptions_and_finishes(): void {
			$this->add_rows( 'on-hold', 3 );
			$this->add_rows( 'active', 2 );

			( new Upgrade() )->migrate_on_hold_status();

			$this->assertSame( 0, $this->count_rows( 'on-hold' ) );
			$this->assertSame( 3, $this->count_rows( 'on_hold' ) );
			$this->assertSame( 2, $this->count_rows( 'active' ) );
			$this->assertSame( [ 1, 2, 3 ], $GLOBALS['wp_cleaned_posts'] );
			$this->assertTrue( $this->done() );
		}

		/**
		 * Other post types keep their status, WooCommerce orders above all.
		 */
		public function test_leaves_other_post_types_alone(): void {
			$this->add_rows( 'on-hold', 2, 'shop_order' );

			( new Upgrade() )->migrate_on_hold_status();

			$this->assertSame( 2, $this->count_rows( 'on-hold', 'shop_order' ) );
			$this->assertTrue( $this->done() );
		}

		/**
		 * A large store is moved one batch per request, then marked done.
		 */
		public function test_runs_in_batches(): void {
			$total = Upgrade::ON_HOLD_BATCH_SIZE * 2 + 5;
			$this->add_rows( 'on-hold', $total );
			$upgrade = new Upgrade();

			$upgrade->migrate_on_hold_status();
			$this->assertSame( Upgrade::ON_HOLD_BATCH_SIZE, $this->count_rows( 'on_hold' ) );
			$this->assertFalse( $this->done() );

			$upgrade->migrate_on_hold_status();
			$this->assertFalse( $this->done() );

			$upgrade->migrate_on_hold_status();
			$this->assertSame( $total, $this->count_rows( 'on_hold' ) );
			$this->assertTrue( $this->done() );
		}

		/**
		 * Once done, it never queries again.
		 */
		public function test_does_nothing_once_done(): void {
			$this->add_rows( 'on-hold', 1 );
			$GLOBALS['wp_options'][ Upgrade::ON_HOLD_MIGRATED_OPTION ] = 1;

			( new Upgrade() )->migrate_on_hold_status();

			$this->assertSame( 1, $this->count_rows( 'on-hold' ) );
			$this->assertSame( [], $GLOBALS['wpdb']->queries );
		}

		/**
		 * Running it again changes nothing and runs no update.
		 */
		public function test_is_idempotent(): void {
			$this->add_rows( 'on-hold', 2 );
			( new Upgrade() )->migrate_on_hold_status();
			unset( $GLOBALS['wp_options'][ Upgrade::ON_HOLD_MIGRATED_OPTION ] );
			$GLOBALS['wpdb']->queries = [];

			( new Upgrade() )->migrate_on_hold_status();

			$this->assertSame( 2, $this->count_rows( 'on_hold' ) );
			$this->assertSame( [], $GLOBALS['wpdb']->queries );
			$this->assertTrue( $this->done() );
		}

		/**
		 * A data fix, not a status change: no lifecycle hook or note.
		 */
		public function test_fires_no_lifecycle_hooks(): void {
			$this->add_rows( 'on-hold', 1 );

			( new Upgrade() )->migrate_on_hold_status();

			$this->assertArrayNotHasKey( 'subscrpt_subscription_on_hold', $GLOBALS['applied_actions'] );
			$this->assertArrayNotHasKey( 'subscrpt_subscription_status_changed', $GLOBALS['applied_actions'] );
		}

		/**
		 * The upgrade entry point runs it.
		 */
		public function test_run_includes_the_migration(): void {
			$GLOBALS['wp_options']['subscrpt_version'] = '9.9.9';
			$this->add_rows( 'on-hold', 1 );

			( new Upgrade() )->run();

			$this->assertSame( 1, $this->count_rows( 'on_hold' ) );
		}
	}
}
