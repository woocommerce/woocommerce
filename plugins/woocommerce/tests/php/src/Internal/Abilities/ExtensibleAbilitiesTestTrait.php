<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesLoader;

/**
 * Turns the extensible abilities feature on for one test, and puts the registries back after it.
 * The WordPress test case restores the hooks and the action counts.
 */
trait ExtensibleAbilitiesTestTrait {

	/**
	 * The registries from before the test changed them. Null when it did not.
	 *
	 * @var array<string, array>|null
	 */
	private ?array $extensible_abilities_before = null;

	/**
	 * Abilities that the test registered again, so their input schemas read the test's fields.
	 *
	 * @var string[]
	 */
	private array $abilities_registered_again = array();

	/**
	 * Empty the registries of ExtensibleAbilities, so the test starts with Core's resources and without fields.
	 * The resources are also registered with the feature off, because a write reads the ID of an object from its resource.
	 */
	private function isolate_extensible_abilities(): void {
		$registries = array();
		foreach ( array( 'resources', 'fields', 'validators', 'after_save', 'after_complete', 'primes', 'filters' ) as $name ) {
			$property = new \ReflectionProperty( ExtensibleAbilities::class, $name );
			$property->setAccessible( true );
			$registries[ $name ] = $property->getValue();
			$property->setValue( null, array() );
		}
		$this->extensible_abilities_before ??= $registries;

		add_action( 'woocommerce_extensible_abilities_resources_init', array( ExtensibleAbilitiesLoader::class, 'register_core_resources' ), 0 );
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in ExtensibleAbilitiesLoader::init_extensions().
		do_action( 'woocommerce_extensible_abilities_resources_init' );
	}

	/**
	 * Turn the feature on with Core's resources registered, as a request does that starts with the feature on.
	 *
	 * @param callable|null $register Registers fields, validators, save callbacks or filters inside woocommerce_extensible_abilities_init.
	 */
	private function enable_extensible_abilities( ?callable $register = null ): void {
		$this->isolate_extensible_abilities();
		update_option( 'woocommerce_feature_' . ExtensibleAbilities::FEATURE_ID . '_enabled', 'yes' );

		if ( $register ) {
			add_action( 'woocommerce_extensible_abilities_init', $register );
		}
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in ExtensibleAbilitiesLoader::init_extensions().
		do_action( 'woocommerce_extensible_abilities_init' );
	}

	/**
	 * Register abilities again, so their input schemas read the fields that the test registered.
	 *
	 * @param string ...$names Ability names.
	 */
	private function register_abilities_again( string ...$names ): void {
		foreach ( $names as $name ) {
			wp_unregister_ability( $name );
		}
		$callback = array( AbilitiesLoader::class, 'register_abilities' );
		add_action( 'wp_abilities_api_init', $callback );
		do_action( 'wp_abilities_api_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WordPress core action.
		remove_action( 'wp_abilities_api_init', $callback );
		$this->abilities_registered_again = array_unique( array_merge( $this->abilities_registered_again, $names ) );
	}

	/**
	 * Put the registries back, then register again the abilities that the test registered again, so their
	 * input schemas lose the test's fields. The test transaction rolls the feature option back.
	 *
	 * @after
	 */
	public function restore_extensible_abilities(): void {
		foreach ( $this->extensible_abilities_before ?? array() as $name => $value ) {
			$property = new \ReflectionProperty( ExtensibleAbilities::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		$this->extensible_abilities_before = null;

		$names                            = $this->abilities_registered_again;
		$this->abilities_registered_again = array();
		if ( ! empty( $names ) ) {
			$this->register_abilities_again( ...$names );
			$this->abilities_registered_again = array();
		}
	}
}
