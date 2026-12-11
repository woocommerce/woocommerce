<?php
/**
 * Product term write helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the `WP_Term` of the product term create and update abilities, which extend ActionableAbility.
 */
trait ProductTermWriteTrait {

	/**
	 * The term as load() returned it, so save() writes only what the call changed on it.
	 *
	 * @var array<string, mixed>
	 */
	private array $loaded_term = array();

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'product_term';
	}

	/**
	 * Keep the term as it was loaded, so save() can tell what the call changed on it.
	 *
	 * @param \WP_Term $term Loaded term.
	 * @return \WP_Term
	 */
	private function remember_loaded_term( \WP_Term $term ): \WP_Term {
		$this->loaded_term = get_object_vars( $term );
		return $term;
	}

	/**
	 * Set the checked term fields on the term in memory, so validators see the change and save() writes it.
	 *
	 * @param \WP_Term                                                                $term Term.
	 * @param array{name?: string, slug?: string, parent?: int, description?: string} $args Checked term fields, as wp_insert_term() and wp_update_term() take them.
	 */
	private function stage_term_args( \WP_Term $term, array $args ): void {
		foreach ( $args as $field => $value ) {
			$term->$field = $value;
		}
	}

	/**
	 * Create or update the term with what the call changed on it in memory, Core's fields and those of a field's `stage_callback`
	 * alike, then give the object its stored values, so the after-save callbacks get the term ID and the final slug.
	 * A new term gets its ID when WordPress inserts it, before other `create_term` hooks run, so a rollback cleans its cache.
	 *
	 * @param \WP_Term $subject Term.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$code = $subject->term_id > 0 ? 'woocommerce_ability_product_term_update_failed' : 'woocommerce_ability_product_term_create_failed';
		$args = array_diff_assoc( get_object_vars( $subject ), $this->loaded_term );
		if ( 0 === $subject->term_id ) {
			$name = (string) ( $args['name'] ?? '' );
			unset( $args['name'] );
			$marker                             = wp_generate_uuid4();
			$args['woocommerce_ability_insert'] = $marker;
			$track                              = static function ( $term_id, $tt_id, $taxonomy, $insert_args ) use ( $subject, $marker, &$track ) {
				if ( ( $insert_args['woocommerce_ability_insert'] ?? null ) === $marker ) {
					$subject->term_id = (int) $term_id;
					remove_action( 'create_term', $track, PHP_INT_MIN );
				}
			};
			add_action( 'create_term', $track, PHP_INT_MIN, 4 );
			try {
				$result = wp_insert_term( wp_slash( $name ), $subject->taxonomy, wp_slash( $args ) );
			} finally {
				remove_action( 'create_term', $track, PHP_INT_MIN );
			}
		} elseif ( ! empty( $args ) ) {
			$result = wp_update_term( $subject->term_id, $subject->taxonomy, wp_slash( $args ) );
		} else {
			// Nothing on the term changed, so only the after-save callbacks write.
			$result = array( 'term_id' => $subject->term_id );
		}
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $code, $result->get_error_message(), array( 'status' => 500 ) );
		}

		$subject->term_id = (int) $result['term_id'];
		$stored           = get_term( $subject->term_id, $subject->taxonomy );
		if ( ! $stored instanceof \WP_Term ) {
			return new \WP_Error( $code, __( 'The term was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		foreach ( get_object_vars( $stored ) as $field => $value ) {
			$subject->$field = $value;
		}
		return null;
	}

	/**
	 * Return the saved term.
	 *
	 * @param \WP_Term $subject Saved term.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$output = self::format_term( $subject );
		return is_wp_error( $output ) ? $output : array( 'term' => $output );
	}
}
