/**
 * Internal dependencies
 */
import TYPES from './action-types';
import { getOnSubmitLabel } from './get-on-submit-label';

const DEFAULT_STATE = {
	queue: [],
	cesModalData: undefined,
	showCESModal: false,
	showProductMVPFeedbackModal: false,
};

// A survey queued for another page isn't a duplicate: each is shown only on its own page.
const isQueued = ( queue, { action, pagenow, adminpage } ) =>
	queue.some(
		( track ) =>
			track.action === action &&
			track.pagenow === pagenow &&
			track.adminpage === adminpage
	);

const reducer = ( state = DEFAULT_STATE, action ) => {
	switch ( action.type ) {
		case TYPES.SET_CES_SURVEY_QUEUE:
			// The queue can arrive twice, preloaded and fetched, if it was read before the preload landed.
			const newSurveys = action.queue.filter(
				( item ) => ! isQueued( state.queue, item )
			);
			if ( ! newSurveys.length ) {
				return state;
			}
			return {
				...state,
				queue: [
					...state.queue,
					...newSurveys.map( ( item ) => ( {
						...item,
						onSubmitLabel: getOnSubmitLabel( item ),
					} ) ),
				],
			};
		case TYPES.HIDE_CES_MODAL:
			return {
				...state,
				showCESModal: false,
				cesModalData: undefined,
			};
		case TYPES.SHOW_CES_MODAL:
			const cesModalData = {
				action: action.surveyProps.action,
				description: action.surveyProps.description,
				showDescription: action.surveyProps.showDescription,
				title: action.surveyProps.title,
				onSubmitLabel: getOnSubmitLabel( action ),
				firstQuestion: action.surveyProps.firstQuestion,
				secondQuestion: action.surveyProps.secondQuestion,
				onSubmitNoticeProps: action.onSubmitNoticeProps || {},
				props: action.props,
				tracksProps: action.tracksProps,
				getExtraFieldsToBeShown:
					action.surveyProps.getExtraFieldsToBeShown,
				validateExtraFields: action.surveyProps.validateExtraFields,
			};
			return {
				...state,
				showCESModal: true,
				cesModalData,
			};
		case TYPES.ADD_CES_SURVEY:
			if (
				isQueued( state.queue, {
					action: action.action,
					pagenow: action.pageNow,
					adminpage: action.adminPage,
				} )
			) {
				return state;
			}
			const newTrack = {
				action: action.action,
				title: action.title,
				description: action.description,
				noticeLabel: action.noticeLabel,
				firstQuestion: action.firstQuestion,
				secondQuestion: action.secondQuestion,
				icon: action.icon,
				pagenow: action.pageNow,
				adminpage: action.adminPage,
				onSubmitLabel: getOnSubmitLabel( action ),
				props: action.props,
			};
			return {
				...state,
				queue: [ ...state.queue, newTrack ],
			};
		case TYPES.SHOW_PRODUCT_MVP_FEEDBACK_MODAL:
			return {
				...state,
				showProductMVPFeedbackModal: true,
			};
		case TYPES.HIDE_PRODUCT_MVP_FEEDBACK_MODAL:
			return {
				...state,
				showProductMVPFeedbackModal: false,
			};

		default:
			return state;
	}
};

export default reducer;
