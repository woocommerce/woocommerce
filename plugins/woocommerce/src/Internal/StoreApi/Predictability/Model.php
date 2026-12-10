<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\StoreApi\Predictability;

/**
 * Reads the model of everything on the Store API cart routes that can change a line value of the cart response.
 *
 * The model is the data in model-data.php. This class is the only way to load it, so the answer and the checks that
 * keep it complete apply the same entries.
 *
 * @internal Just for internal use.
 */
class Model {

	/**
	 * Prefixes of the hooks WordPress names after a setting, longest first.
	 *
	 * @var string[]
	 */
	const SETTING_HOOK_PREFIXES = array(
		'expiration_of_site_transient_',
		'pre_set_site_transient_',
		'pre_update_site_option_',
		'default_site_option_',
		'delete_site_transient_',
		'expiration_of_transient_',
		'pre_site_transient_',
		'set_site_transient_',
		'update_site_option_',
		'delete_site_option_',
		'pre_update_option_',
		'pre_set_transient_',
		'add_site_option_',
		'default_option_',
		'delete_transient_',
		'pre_site_option_',
		'sanitize_option_',
		'site_transient_',
		'delete_option_',
		'pre_transient_',
		'set_transient_',
		'update_option_',
		'add_option_',
		'pre_option_',
		'site_option_',
		'transient_',
		'option_',
	);

	/**
	 * Prefixes of the option names WordPress stores transients under, longest first.
	 *
	 * @var string[]
	 */
	const TRANSIENT_OPTION_PREFIXES = array(
		'_site_transient_timeout_',
		'_site_transient_',
		'_transient_timeout_',
		'_transient_',
	);

	/**
	 * The model, once loaded.
	 *
	 * @var array|null
	 */
	private $model = null;

	/**
	 * Loads the model, with the patterns of its families of names compiled. It is loaded once per reader.
	 *
	 * @return array
	 */
	public function get(): array {
		if ( null === $this->model ) {
			$this->model = $this->compile( require __DIR__ . '/model-data.php' );
		}
		return $this->model;
	}

	/**
	 * Compiles the patterns of the families of names in the hooks and settings sections into "families", so lookups
	 * need not build them again.
	 *
	 * @param array $model The model data.
	 * @return array The model, with "families" holding each section's patterns and entries.
	 */
	public function compile( array $model ): array {
		$model['families'] = array();
		foreach ( array( 'hooks', 'settings' ) as $section ) {
			$model['families'][ $section ] = array();
			foreach ( $model[ $section ] ?? array() as $name => $entry ) {
				$pattern = $this->family_pattern( $model, (string) $name );
				if ( null !== $pattern ) {
					$model['families'][ $section ][] = array( $pattern, $entry );
				}
			}
		}
		return $model;
	}

	/**
	 * The setting a hook is named after, such as "woocommerce_manage_stock" for "pre_option_woocommerce_manage_stock"
	 * or "wc_var_prices_15" for "pre_option__transient_wc_var_prices_15".
	 *
	 * @param string $hook Hook name.
	 * @return string|null The setting name, or null when the hook is not named after a setting.
	 */
	public function setting_of_hook( string $hook ): ?string {
		foreach ( self::SETTING_HOOK_PREFIXES as $prefix ) {
			if ( 0 !== strpos( $hook, $prefix ) || strlen( $hook ) === strlen( $prefix ) ) {
				continue;
			}
			$setting = substr( $hook, strlen( $prefix ) );
			foreach ( self::TRANSIENT_OPTION_PREFIXES as $transient_prefix ) {
				if ( 0 === strpos( $setting, $transient_prefix ) && strlen( $setting ) > strlen( $transient_prefix ) ) {
					return substr( $setting, strlen( $transient_prefix ) );
				}
			}
			return $setting;
		}
		return null;
	}

	/**
	 * The entry for a hook: the union of every entry of the hooks section whose name or family matches it.
	 *
	 * @param array  $model The model.
	 * @param string $hook  Hook name.
	 * @return array|null The entry, or null when the model does not know the hook.
	 */
	public function hook_entry( array $model, string $hook ): ?array {
		return $this->section_entry( $model, 'hooks', $hook );
	}

	/**
	 * The entry for a setting: the union of every entry of the settings section whose name or family matches it.
	 *
	 * @param array  $model   The model.
	 * @param string $setting Setting name.
	 * @return array|null The entry, or null when the model does not know the setting.
	 */
	public function setting_entry( array $model, string $setting ): ?array {
		return $this->section_entry( $model, 'settings', $setting );
	}

	/**
	 * The values an entry says it can change: all of them when it states none.
	 *
	 * @param array $model The model.
	 * @param array $entry Entry.
	 * @return string[]
	 */
	public function values_of( array $model, array $entry ): array {
		return array_key_exists( 'values', $entry ) ? $entry['values'] : $model['values'];
	}

	/**
	 * Whether an entry takes part in a kind of change or a route.
	 *
	 * An entry without "in" takes part everywhere, and an entry that names a kind's route takes part in every kind of
	 * that route.
	 *
	 * @param array  $model The model.
	 * @param array  $entry Entry.
	 * @param string $where A kind or a route identifier.
	 * @return bool
	 */
	public function takes_part( array $model, array $entry, string $where ): bool {
		if ( ! array_key_exists( 'in', $entry ) || in_array( $where, $entry['in'], true ) ) {
			return true;
		}
		return isset( $model['kinds'][ $where ] ) && in_array( $model['kinds'][ $where ], $entry['in'], true );
	}

	/**
	 * The regular expression a name with placeholders matches, or null for a plain name.
	 *
	 * @param array  $model The model.
	 * @param string $name  Name, such as "get_pa_{attribute}".
	 * @return string|null
	 */
	public function family_pattern( array $model, string $name ): ?string {
		if ( false === strpos( $name, '{' ) ) {
			return null;
		}
		$regex = '';
		foreach ( (array) preg_split( '/(\{[a-z_]+\})/', $name, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $part ) {
			$regex .= $model['placeholders'][ $part ] ?? preg_quote( (string) $part, '#' );
		}
		return '#^' . $regex . '$#';
	}

	/**
	 * The union of every entry of a section whose name or family matches a name: values, routes and kinds are joined,
	 * and an entry without them makes the union have none, which means all.
	 *
	 * @param array  $model   The model.
	 * @param string $section Section: "hooks" or "settings".
	 * @param string $name    Name.
	 * @return array|null
	 */
	private function section_entry( array $model, string $section, string $name ): ?array {
		if ( ! isset( $model['families'] ) ) {
			$model = $this->compile( $model );
		}
		$matches = isset( $model[ $section ][ $name ] ) ? array( $model[ $section ][ $name ] ) : array();
		foreach ( $model['families'][ $section ] as list( $pattern, $entry ) ) {
			if ( preg_match( $pattern, $name ) ) {
				$matches[] = $entry;
			}
		}
		if ( ! $matches ) {
			return null;
		}
		$union = array_shift( $matches );
		foreach ( $matches as $entry ) {
			foreach ( array( 'values', 'in' ) as $field ) {
				if ( ! array_key_exists( $field, $entry ) || ! array_key_exists( $field, $union ) ) {
					unset( $union[ $field ] );
				} else {
					$union[ $field ] = array_values( array_unique( array_merge( $union[ $field ], $entry[ $field ] ) ) );
				}
			}
			if ( ! empty( $entry['every_setting'] ) ) {
				$union['every_setting'] = true;
			}
		}
		return $union;
	}
}
