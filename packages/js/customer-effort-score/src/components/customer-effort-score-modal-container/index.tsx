/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { optionsStore, userStore, type WCUser } from '@woocommerce/data';
import { createElement } from '@wordpress/element';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { CustomerFeedbackModal } from '../customer-feedback-modal';
import { getStoreAgeInWeeks } from '../../utils';
import { ADMIN_INSTALL_TIMESTAMP_OPTION_NAME } from '../../constants';
import store from '../../store';

export const CustomerEffortScoreModalContainer = () => {
	const { createSuccessNotice } = useDispatch( 'core/notices' );
	const { hideCesModal } = useDispatch( store );
	const {
		storeAgeInWeeks,
		resolving: isLoading,
		visibleCESModalData,
	} = useSelect( ( select ) => {
		const { getOption, hasFinishedResolution } = select( optionsStore );
		const { getVisibleCESModalData } = select( store );
		const user = select( userStore ).getCurrentUser() as WCUser;

		// The options endpoint rejects this option without manage_woocommerce,
		// so other users get the survey without a store age.
		const canReadInstallTimestamp =
			user?.is_super_admin || user?.capabilities?.manage_woocommerce;

		const adminInstallTimestamp = canReadInstallTimestamp
			? ( getOption( ADMIN_INSTALL_TIMESTAMP_OPTION_NAME ) as number ) ||
				0
			: 0;

		const resolving =
			! user ||
			( canReadInstallTimestamp &&
				! hasFinishedResolution( 'getOption', [
					ADMIN_INSTALL_TIMESTAMP_OPTION_NAME,
				] ) );

		return {
			storeAgeInWeeks: getStoreAgeInWeeks( adminInstallTimestamp ),
			visibleCESModalData: getVisibleCESModalData(),
			resolving,
		};
	}, [] );

	const recordScore = (
		score: number,
		secondScore: number,
		comments: string,
		extraFieldsValues: { [ key: string ]: string } = {}
	) => {
		recordEvent( 'ces_feedback', {
			action: visibleCESModalData.action,
			score,
			score_second_question: secondScore ?? null,
			score_combined: score + ( secondScore ?? 0 ),
			comments: comments || '',
			...extraFieldsValues,
			store_age: storeAgeInWeeks,
			...visibleCESModalData.tracksProps,
		} );

		createSuccessNotice(
			visibleCESModalData.onSubmitLabel ||
				__(
					"Thanks for the feedback. We'll put it to good use!",
					'woocommerce'
				),
			visibleCESModalData.onSubmitNoticeProps || {}
		);
	};

	if ( ! visibleCESModalData || isLoading ) {
		return null;
	}

	return (
		<CustomerFeedbackModal
			title={ visibleCESModalData.title }
			description={ visibleCESModalData.description }
			showDescription={ visibleCESModalData.showDescription }
			firstQuestion={ visibleCESModalData.firstQuestion }
			secondQuestion={ visibleCESModalData.secondQuestion }
			recordScoreCallback={ ( ...args ) => {
				recordScore( ...args );
				void hideCesModal();
				visibleCESModalData.props?.onRecordScore?.();
			} }
			onCloseModal={ () => {
				visibleCESModalData.props?.onCloseModal?.();
				void hideCesModal();
			} }
			shouldShowComments={ visibleCESModalData.props?.shouldShowComments }
			getExtraFieldsToBeShown={
				visibleCESModalData.getExtraFieldsToBeShown
			}
			validateExtraFields={ visibleCESModalData.validateExtraFields }
		/>
	);
};
