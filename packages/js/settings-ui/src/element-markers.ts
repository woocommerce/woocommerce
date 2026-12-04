/**
 * DataForm draws the groups and the fields without any trace of their ids, so
 * code outside the form (the settings search, a tour, a test) has no way to
 * find the element of a setting. This puts the ids on the elements, as data
 * attributes, after DataForm has drawn them.
 *
 * DataForm gives no hook to do it while it draws, so the elements are matched
 * to the groups and fields by their order. A group whose elements don't add up
 * is left unmarked: no id is better than a wrong one.
 */

export const GROUP_ID_ATTRIBUTE = 'data-settings-group-id';
export const FIELD_ID_ATTRIBUTE = 'data-setting-id';

const GROUP_SELECTOR = '.dataforms-layouts-card__field';
const FIELD_SELECTOR = '.dataforms-layouts-regular__field';

export type VisibleSettingsGroup = {
	id: string;
	fieldIds: string[];
};

const setAttribute = ( element: Element, name: string, value: string ) => {
	if ( element.getAttribute( name ) !== value ) {
		element.setAttribute( name, value );
	}
};

/**
 * Mark the elements of the groups and fields that are drawn inside a container.
 *
 * @param container The element that DataForm draws in.
 * @param groups    The groups that are visible, each with its visible fields, in the order they are drawn.
 */
export const markSettingsElements = (
	container: Element,
	groups: VisibleSettingsGroup[]
) => {
	const groupElements = Array.from(
		container.querySelectorAll( GROUP_SELECTOR )
	);
	const isMatch = groupElements.length === groups.length;

	groupElements.forEach( ( groupElement, index ) => {
		const group = isMatch ? groups[ index ] : undefined;
		// A control can draw a form of its own: only the fields of this group count.
		const fieldElements = Array.from(
			groupElement.querySelectorAll( FIELD_SELECTOR )
		).filter(
			( fieldElement ) =>
				fieldElement.closest( GROUP_SELECTOR ) === groupElement &&
				fieldElement.parentElement?.closest( FIELD_SELECTOR ) === null
		);

		if ( ! group || fieldElements.length !== group.fieldIds.length ) {
			groupElement.removeAttribute( GROUP_ID_ATTRIBUTE );
			fieldElements.forEach( ( fieldElement ) =>
				fieldElement.removeAttribute( FIELD_ID_ATTRIBUTE )
			);
			return;
		}

		setAttribute( groupElement, GROUP_ID_ATTRIBUTE, group.id );
		fieldElements.forEach( ( fieldElement, fieldIndex ) =>
			setAttribute(
				fieldElement,
				FIELD_ID_ATTRIBUTE,
				group.fieldIds[ fieldIndex ]
			)
		);
	} );
};
