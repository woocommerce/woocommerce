<?php
/**
 * Extensible abilities class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an extension take part in WooCommerce's abilities.
 *
 * An extension adds its own fields to the objects that abilities read and write, such as products and orders,
 * adds filters to the list abilities, and hooks into the writes: to refuse a change, to save related data with
 * it, or to act once it is final. Register everything inside the `woocommerce_extensible_abilities_init`
 * action, which fires only when the experimental `extensible_abilities` feature is on. To check the feature
 * elsewhere, call `FeaturesUtil::feature_is_enabled( 'extensible_abilities' )`.
 *
 * Every registration names a `resource`, the kind of object it applies to, as a constant of
 * `Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource`, such as `ExtensibleAbilitiesResource::PRODUCT`. Its
 * constants also say, for each resource, what the ID and the type of an object are, and which query clauses
 * its list ability runs.
 *
 * The registrations apply to the abilities that WooCommerce registers. An ability that another extension registers,
 * such as one for subscriptions, does not return or write the fields.
 *
 * The API is experimental while the `extensible_abilities` feature exists.
 *
 * @since 11.3.0
 */
class ExtensibleAbilities {

	/**
	 * Add a field that abilities read and write under `extensions.<namespace>.<field>`.
	 *
	 * A readable field has `get_callback` and `output_schema`. A writable field has `input_schema`, and any of
	 * `validate_callback`, `stage_callback` and `after_save_callback`. A field can be both.
	 *
	 * A writable field sets its value on the object in `stage_callback`, such as with a setter of the extension's
	 * own product type. Core then saves the object with the value, so the validators and the save hooks of
	 * WooCommerce see it.
	 *
	 * Set the meta of a WC_Data object, such as a product or an order, in `stage_callback` too, not in
	 * `after_save_callback`, for the same reason. Use `after_save_callback` for what cannot be set on the object in
	 * memory, such as the meta of a WP_Term or a WP_Comment, or a table of the extension.
	 *
	 * Example of a field that reads and writes a property of a WC_Data object. It applies only to the extension's
	 * own product type, which has the setter:
	 *
	 *     ExtensibleAbilities::register_field(
	 *         array(
	 *             'resource'       => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace'      => 'my_extension',
	 *             'field'          => 'rental_days',
	 *             'object_types'   => array( 'include' => array( 'my_rental' ) ),
	 *             'get_callback'   => function ( My_Extension_Rental_Product $product ) {
	 *                 return $product->get_rental_days();
	 *             },
	 *             'output_schema'  => array( 'type' => 'integer' ),
	 *             'input_schema'   => array( 'type' => 'integer', 'minimum' => 1 ),
	 *             'stage_callback' => function ( My_Extension_Rental_Product $product, int $value ) {
	 *                 $product->set_rental_days( $value );
	 *             },
	 *         )
	 *     );
	 *
	 * Example of a field that reads and writes the meta of a WC_Data object. A client can send a string or null,
	 * and null deletes the message:
	 *
	 *     ExtensibleAbilities::register_field(
	 *         array(
	 *             'resource'       => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace'      => 'my_extension',
	 *             'field'          => 'gift_message',
	 *             'get_callback'   => function ( WC_Product $product ) {
	 *                 $message = $product->get_meta( '_my_extension_gift_message' );
	 *                 return '' === $message ? null : $message;
	 *             },
	 *             'output_schema'  => array( 'type' => 'string' ),
	 *             'input_schema'   => array(
	 *                 'anyOf' => array(
	 *                     array( 'type' => 'string', 'maxLength' => 200 ),
	 *                     array( 'type' => 'null' ),
	 *                 ),
	 *             ),
	 *             'stage_callback' => function ( WC_Product $product, ?string $value ) {
	 *                 if ( null === $value ) {
	 *                     $product->delete_meta_data( '_my_extension_gift_message' );
	 *                 } else {
	 *                     $product->update_meta_data( '_my_extension_gift_message', $value );
	 *                 }
	 *             },
	 *         )
	 *     );
	 *
	 * Example of a field that reads and writes the meta of an object that is not WC_Data. A term has no meta in
	 * memory, so the field writes its meta after the term is saved:
	 *
	 *     ExtensibleAbilities::register_field(
	 *         array(
	 *             'resource'            => ExtensibleAbilitiesResource::PRODUCT_TERM,
	 *             'namespace'           => 'my_extension',
	 *             'field'               => 'featured',
	 *             'get_callback'        => function ( WP_Term $term ) {
	 *                 return (bool) get_term_meta( $term->term_id, 'my_extension_featured', true );
	 *             },
	 *             'output_schema'       => array( 'type' => 'boolean' ),
	 *             'input_schema'        => array( 'type' => 'boolean' ),
	 *             'after_save_callback' => function ( WP_Term $term, bool $value ) {
	 *                 $result = update_term_meta( $term->term_id, 'my_extension_featured', $value ? 1 : 0 );
	 *                 return is_wp_error( $result ) ? $result : null;
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Field arguments.
	 *
	 *     @type string   $resource            Kind of object the field belongs to: an ExtensibleAbilitiesResource
	 *                                         constant.
	 *     @type string   $namespace           Slug of the extension that owns the field, such as `my_extension`.
	 *     @type string   $field               Field name inside the namespace, such as `gift_wrap`.
	 *     @type array    $object_types        Optional. The object types the field applies to, as an `include` or an
	 *                                         `exclude` list. For example, this scopes an order field to subscriptions:
	 *                                         `array( 'include' => array( 'shop_subscription' ) )`. Some resources
	 *                                         count an object as more than one type, and the
	 *                                         ExtensibleAbilitiesResource constants say which. Add `'exact' => true` to
	 *                                         match only the type itself. Abilities leave the field out of other
	 *                                         objects and refuse a write to it. Without `object_types`, the field
	 *                                         applies to every type, also the ones other extensions add.
	 *     @type callable $get_callback        `function( object $object, mixed $entry ): mixed`. For a readable field.
	 *                                         Receives the object and the entry that the prime callback of the
	 *                                         namespace returned for it, or null, and returns the value, or null to
	 *                                         leave the field out. Read what the object holds, such as its meta, from
	 *                                         the object, because the ability formats the object it has in memory. Read
	 *                                         data the object does not hold, such as the meta of a WP_Term, from the
	 *                                         database.
	 *     @type array    $output_schema       For a readable field. JSON schema of the value, with one `type` other
	 *                                         than null. When the object has no value, get_callback returns null and
	 *                                         the field is left out.
	 *     @type array    $input_schema        For a writable field. JSON schema of the value a client sends. One
	 *                                         `type`, or an `anyOf` where each branch has one `type`. A value can be
	 *                                         null only where the schema allows null, and null means "clear the value".
	 *                                         WordPress checks the value with draft-04 rules. `exclusiveMinimum` is
	 *                                         a boolean that applies to `minimum`, so `exclusiveMinimum: 0` alone
	 *                                         accepts -1, and clients that read a newer draft reject the boolean.
	 *                                         Check an exclusive bound in `validate_callback` instead. Of the
	 *                                         `format` values, `email`, `date-time`, `uuid`, `ip` and `hex-color`
	 *                                         are checked, and others, such as `date`, are not. An array field
	 *                                         accepts a single value as a list of that value, and splits a string
	 *                                         at its commas.
	 *     @type callable $validate_callback   `function( object $object, mixed $value ): ?WP_Error`. For a writable
	 *                                         field. Checks the sent value against the object, and returns a WP_Error
	 *                                         to refuse the value, or null to accept it. It runs after Core applies the
	 *                                         rest of the input to the object in memory, and before any
	 *                                         `stage_callback` or save. It must not change anything, because the call
	 *                                         can still be refused.
	 *     @type callable $stage_callback      `function( object $object, mixed $value ): void`. For a writable field.
	 *                                         Puts the value on the object in memory, so Core saves it with the object.
	 *                                         Use it for a property or the meta of a WC_Data object, such as a product
	 *                                         or an order. Core saves the object, so the callback does not call save().
	 *                                         It must not cause side effects, such as sending email or making HTTP
	 *                                         requests, because validators run after it and the call can still be
	 *                                         refused. To refuse a value, use `validate_callback`. The ability checks
	 *                                         its own input before this callback runs, so a core value the callback
	 *                                         sets is checked only by the save.
	 *     @type callable $after_save_callback `function( object $object, mixed $value ): ?WP_Error`. For a writable
	 *                                         field. Writes the value after the object is saved, for data that cannot
	 *                                         be set on the object in memory, such as the meta of a WP_Term or a
	 *                                         WP_Comment, or a table of the extension. Receives the saved object, which
	 *                                         has its ID also on a create, and the value. It runs inside the
	 *                                         transaction of the ability, and a WP_Error rolls the whole call back, as
	 *                                         register_after_save() describes. It must not cause side effects, such as
	 *                                         sending email or making HTTP requests, because a rollback does not undo
	 *                                         them. It does not run for an object the call deletes or trashes.
	 * }
	 */
	public static function register_field( array $args ): void {
		ExtensibleAbilitiesRuntime::register_field( $args );
	}

	/**
	 * Add a filter to the list ability of a resource, so a client can narrow the list by the extension's data.
	 *
	 * The client sends the filter under `filters.extensions.<namespace>.<filter>`. The callback turns that value
	 * into query clauses, which the list ability adds to its query with AND. Every list ability runs `include_ids`
	 * and `exclude_ids`. For data that only the extension can query, such as a table of the extension, the
	 * callback runs its own query and returns the matching IDs in one of them. The ExtensibleAbilitiesResource
	 * constants say which other clauses each resource runs.
	 *
	 * Example:
	 *
	 *     ExtensibleAbilities::register_query_filter(
	 *         array(
	 *             'resource'  => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace' => 'my_extension',
	 *             'filter'    => 'gift_wrap',
	 *             'schema'    => array(
	 *                 'type'        => 'boolean',
	 *                 'description' => 'Only products that can be gift wrapped.',
	 *             ),
	 *             'callback'  => function ( bool $value ) {
	 *                 return array(
	 *                     'meta_query' => array(
	 *                         array(
	 *                             'key'   => '_my_extension_gift_wrap',
	 *                             'value' => $value ? 'yes' : 'no',
	 *                         ),
	 *                     ),
	 *                 );
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Filter arguments.
	 *
	 *     @type string   $resource  Kind of object the list ability returns: an ExtensibleAbilitiesResource constant.
	 *     @type string   $namespace Slug of the extension that owns the filter, such as `my_extension`.
	 *     @type string   $filter    Filter name inside the namespace, such as `gift_wrap`.
	 *     @type array    $schema    JSON schema of the value. Its `description` tells agents how to use the filter.
	 *     @type callable $callback  `function( mixed $value ): array|WP_Error`. Receives the value with the type its
	 *                               schema declares, and returns an array of clauses, such as `meta_query`,
	 *                               `include_ids` or `exclude_ids`, or a WP_Error to refuse the value. A clause the
	 *                               list ability does not run fails the call and is logged. An empty `include_ids`
	 *                               matches nothing.
	 * }
	 */
	public static function register_query_filter( array $args ): void {
		ExtensibleAbilitiesRuntime::register_query_filter( $args );
	}

	/**
	 * Add a rule that an object must meet to be saved, such as "a bundle has at least one item".
	 *
	 * Use a validator for a rule on the whole object, or across fields. To check the value of one field, use the
	 * `validate_callback` of the field instead.
	 *
	 * In general, follow the rules that the extension has in WP Admin, so an agent can make the same changes as a
	 * merchant. For example, refuse to remove one component of a composite product from an order if WP Admin does not
	 * allow it.
	 *
	 * Validators run for each object that a write ability is about to save or delete, after Core and each
	 * `stage_callback` have changed it, and before anything is saved. Each validator runs, and the client
	 * gets all refusals in one error, each code prefixed with the namespace as `<namespace>:<code>`. Validators
	 * run even when the call sends none of the extension's fields, so stored data that breaks the rule also
	 * refuses unrelated changes.
	 *
	 * A validator sees what the call and the fields set. A value that WooCommerce or an extension calculates during
	 * the save, such as the active price of a product or the total of an order, still has its old value. Check a
	 * rule on a calculated value in a register_after_save() callback, which can still refuse the change.
	 *
	 * A validator only reads. It can read from an outside service, such as to check a VAT number, but it must not
	 * change the object, save, or cause side effects, such as sending email or changing data in that service, because
	 * the call can still be refused.
	 *
	 * Example:
	 *
	 *     ExtensibleAbilities::register_validator(
	 *         array(
	 *             'resource'  => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace' => 'my_extension',
	 *             'callback'  => function ( ValidationContext $context ) {
	 *                 $product   = $context->object();
	 *                 $gift_wrap = 'yes' === $product->get_meta( '_my_extension_gift_wrap' );
	 *                 if ( ! $context->deleting() && $product->is_virtual() && $gift_wrap ) {
	 *                     return new WP_Error( 'virtual_gift_wrap', 'A virtual product cannot be gift wrapped.' );
	 *                 }
	 *                 return null;
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Validator arguments.
	 *
	 *     @type string   $resource  Kind of object the validator checks: an ExtensibleAbilitiesResource constant.
	 *     @type string   $namespace Slug of the extension that owns the validator, such as `my_extension`.
	 *     @type callable $callback  `function( ValidationContext $context ): ?WP_Error`. Receives the object to check
	 *                               and the call it belongs to, and returns a WP_Error to refuse the change, or null.
	 * }
	 */
	public static function register_validator( array $args ): void {
		ExtensibleAbilitiesRuntime::register_validator( $args );
	}

	/**
	 * Add a callback that writes data about the objects of a call as part of the same save, such as rows in the
	 * extension's own tables that depend on several objects. To write the value of one field, use the
	 * `after_save_callback` of the field instead.
	 *
	 * It runs once for each call that saves, deletes or trashes an object of the resource, after the
	 * `after_save_callback` of each field and before the change is final, inside the transaction of the ability.
	 * A call can save several objects, such as a product and its variations, so the callback handles each saved
	 * object, not only the first. A WP_Error rolls back every save of the call. The rollback covers only database
	 * tables that support transactions, and nothing is rolled back when `WC_USE_TRANSACTIONS` is false. The
	 * callback must not cause side effects, such as sending email or making HTTP requests. Use
	 * register_after_complete() for those.
	 *
	 * The saved objects have their final values, so a rule on a calculated value, such as "a deposit is not more than
	 * the order total", goes here.
	 * Put every other rule in a validator, because a refusal here cannot undo the side effects of
	 * the WooCommerce hooks that ran during the save. The caches of other objects that those hooks changed can also keep
	 * the refused data, such as the stock of a product when an order changes status.
	 *
	 * When a WooCommerce hook loads its own copy of an object during the save and saves it, the object that the callback
	 * gets does not have that change. Load the object again by its ID to read it.
	 *
	 * On a refund, it runs before the payment gateway. When the gateway then refuses the refund, Core deletes it, and the
	 * extension removes what the callback wrote, such as in a `woocommerce_delete_order_refund` listener.
	 *
	 * Example that keeps a lookup table of the extension in step with the products of the call, and refuses the
	 * change when the table cannot be written, so the products are not saved without it:
	 *
	 *     ExtensibleAbilities::register_after_save(
	 *         array(
	 *             'resource'  => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace' => 'my_extension',
	 *             'callback'  => function ( AfterSaveContext $context ) {
	 *                 foreach ( $context->saved() as $product ) {
	 *                     if ( ! my_extension_write_lookup_row( $product ) ) {
	 *                         return new WP_Error( 'lookup_failed', 'The lookup table could not be updated.' );
	 *                     }
	 *                 }
	 *                 foreach ( $context->deleted() as $product ) {
	 *                     if ( ! my_extension_delete_lookup_row( $product->get_id() ) ) {
	 *                         return new WP_Error( 'lookup_failed', 'The lookup table could not be updated.' );
	 *                     }
	 *                 }
	 *                 return null;
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.5.0
	 *
	 * @param array $args {
	 *     After-save callback arguments.
	 *
	 *     @type string   $resource  Kind of object whose save runs the callback: an ExtensibleAbilitiesResource
	 *                               constant.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `my_extension`.
	 *     @type callable $callback  `function( AfterSaveContext $context ): ?WP_Error`. Receives the objects the call
	 *                               saved, deleted and trashed, its primary object, and the field values it sent, and
	 *                               returns a WP_Error to refuse the change, or null.
	 * }
	 */
	public static function register_after_save( array $args ): void {
		ExtensibleAbilitiesRuntime::register_after_save( $args );
	}

	/**
	 * Add a callback for the side effects of a change, such as sending email, making HTTP requests or charging a
	 * payment, once the change is final.
	 *
	 * It runs once for each call that saves, deletes or trashes an object of the resource, after the save is
	 * committed, and cannot refuse the change. Cause side effects from here, not from a WooCommerce hook that fires
	 * during the save, because a rollback does not undo them. This includes the stock hooks, such as
	 * `woocommerce_low_stock`, which Core's own stock changes fire during the save, such as when an order's status
	 * reduces stock.
	 *
	 * When the callback throws, the change stays saved and the other callbacks still run. The client is told the
	 * change is saved, so it does not send it again, and nothing retries the side effect. Retry it from the
	 * extension, such as with a scheduled action.
	 *
	 * Example:
	 *
	 *     ExtensibleAbilities::register_after_complete(
	 *         array(
	 *             'resource'  => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace' => 'my_extension',
	 *             'callback'  => function ( AfterCompleteContext $context ) {
	 *                 foreach ( $context->saved() as $product ) {
	 *                     my_extension_notify_service( $product->get_id() );
	 *                 }
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.5.0
	 *
	 * @param array $args {
	 *     After-complete callback arguments.
	 *
	 *     @type string   $resource  Kind of object whose save runs the callback: an ExtensibleAbilitiesResource
	 *                               constant.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `my_extension`.
	 *     @type callable $callback  `function( AfterCompleteContext $context ): void`. Receives the objects the call
	 *                               saved, deleted and trashed, its primary object, and the field values it sent. It
	 *                               may save and cause side effects. To report a failure, it throws: a returned
	 *                               WP_Error is ignored.
	 * }
	 */
	public static function register_after_complete( array $args ): void {
		ExtensibleAbilitiesRuntime::register_after_complete( $args );
	}

	/**
	 * Add a callback that loads the data of an extension's fields for many objects at once.
	 *
	 * It is a performance optimization. When an ability returns a list, the prime callback gets the whole list,
	 * so the extension loads its data in one query instead of one per object. Each get_callback of the namespace
	 * then receives the entry of its object. A namespace has one prime callback per resource. Prime callbacks run
	 * only when an ability lists objects, not in the response of a write.
	 *
	 * Example:
	 *
	 *     ExtensibleAbilities::register_prime(
	 *         array(
	 *             'resource'  => ExtensibleAbilitiesResource::PRODUCT,
	 *             'namespace' => 'my_extension',
	 *             'callback'  => function ( array $products ) {
	 *                 $ids = array_map( fn( $product ) => $product->get_id(), $products );
	 *                 return my_extension_get_gift_messages( $ids ); // array( product ID => entry ).
	 *             },
	 *         )
	 *     );
	 *
	 * @since 11.4.0
	 *
	 * @param array $args {
	 *     Prime arguments.
	 *
	 *     @type string   $resource  Kind of object the list holds: an ExtensibleAbilitiesResource constant.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `my_extension`.
	 *     @type callable $callback  `function( object[] $objects ): array`. Receives the objects to format and returns
	 *                               an array keyed by object ID, with only the objects that have data. An object it
	 *                               leaves out gets an empty array. A get_callback can get null instead of an entry,
	 *                               such as in the response of a write, so it also loads the data of its object by
	 *                               itself.
	 * }
	 */
	public static function register_prime( array $args ): void {
		ExtensibleAbilitiesRuntime::register_prime( $args );
	}
}
