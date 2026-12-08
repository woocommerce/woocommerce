/**
 * External dependencies
 */
import { Modal } from '@wordpress/components';
import { Link } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { LinkModal } from './link-modal';
import { PersonalizationTagsList } from './personalization-tags-list';
import { recordEvent, recordEventOnce } from '../../events';
import { storeName } from '../../store';

const PersonalizationTagsModal = ( {
	onInsert,
	isOpened,
	closeCallback,
	canInsertLink = false,
	openedBy = '',
} ) => {
	const [ selectedTag, setSelectedTag ] = useState( null );
	const [ isLinkModalOpened, setIsLinkModalOpened ] = useState( false );

	const list = useSelect(
		( select ) => select( storeName ).getPersonalizationTagsList(),
		[]
	);

	if ( isLinkModalOpened ) {
		return (
			<LinkModal
				onInsert={ ( tag, linkText ) => {
					onInsert( tag, linkText );
					setIsLinkModalOpened( false );
				} }
				isOpened={ isLinkModalOpened }
				closeCallback={ () => setIsLinkModalOpened( false ) }
				tag={ selectedTag }
			/>
		);
	}

	if ( ! isOpened ) {
		return null;
	}

	recordEventOnce( 'personalization_tags_modal_opened', { openedBy } );

	return (
		<Modal
			size="large"
			title={ __( 'Personalization Tags', __i18n_text_domain__ ) }
			onRequestClose={ () => {
				closeCallback();
				recordEvent( 'personalization_tags_modal_closed', {
					openedBy,
				} );
			} }
			className="woocommerce-personalization-tags-modal"
		>
			<p>
				{ __(
					'Insert personalization tags to dynamically fill in information and personalize your emails.',
					__i18n_text_domain__
				) }{ ' ' }
				<Link
					href="https://kb.mailpoet.com/article/435-a-guide-to-personalisation-tags-for-tailored-newsletters#list"
					openInNewTab
					rel="external noreferrer noopener"
					onClick={ () =>
						recordEvent(
							'personalization_tags_modal_learn_more_link_clicked',
							{ openedBy }
						)
					}
				>
					{ __( 'Learn more', __i18n_text_domain__ ) }
				</Link>
			</p>
			<PersonalizationTagsList
				tags={ list }
				onInsert={ onInsert }
				canInsertLink={ canInsertLink }
				closeCallback={ closeCallback }
				openLinkModal={ ( tag ) => {
					setSelectedTag( tag );
					setIsLinkModalOpened( true );
				} }
				openedBy={ openedBy }
			/>
		</Modal>
	);
};

export { PersonalizationTagsModal };
