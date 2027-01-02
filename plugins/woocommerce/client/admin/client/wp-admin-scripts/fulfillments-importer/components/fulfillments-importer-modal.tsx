/**
 * External dependencies
 */
import React, { useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import { Modal } from '@wordpress/components';

/**
 * Internal dependencies
 */
import Stepper from './stepper';
import UploadStep from './steps/upload-step';
import MappingStep from './steps/mapping-step';
import ImportStep from './steps/import-step';
import SummaryStep from './steps/summary-step';
import type { StepComponentProps } from './steps/types';
import { useImporterState } from '../hooks/use-importer-state';
import type { ImporterStep } from '../hooks/use-importer-state';
import { reloadPage } from '../utils/reload-page';

interface Props {
	onClose: () => void;
}

const STEP_COMPONENTS: Record<
	ImporterStep,
	React.ComponentType< StepComponentProps >
> = {
	upload: UploadStep,
	mapping: MappingStep,
	import: ImportStep,
	summary: SummaryStep,
};

/**
 * The wizard window. It holds the wizard state, so every time it is opened
 * the wizard starts again from the upload step.
 */
const FulfillmentsImporterModal: React.FC< Props > = ( { onClose } ) => {
	const [ state, dispatch ] = useImporterState();

	// A running import cannot be closed. An import that stopped with an error
	// stays on the import step, so that case has to be closable.
	const canClose = state.step !== 'import' || state.error !== null;

	// The window asks to close only after its closing animation. An import
	// that started in that moment must keep the window open.
	const canCloseRef = useRef( canClose );
	useEffect( () => {
		canCloseRef.current = canClose;
	}, [ canClose ] );

	// The orders list behind the window still shows the old fulfillment
	// status of every imported order, so reload it once anything changed.
	const mayHaveImportedRef = useRef( state.mayHaveImported );
	useEffect( () => {
		mayHaveImportedRef.current = state.mayHaveImported;
	}, [ state.mayHaveImported ] );
	const close = () => {
		onClose();
		if ( mayHaveImportedRef.current ) {
			reloadPage();
		}
	};

	const handleRequestClose = () => {
		if ( canCloseRef.current ) {
			close();
		}
	};

	// Leaving the page stops a running import half way, so ask the browser
	// to confirm. Only while it runs: the reload on close must not ask.
	useEffect( () => {
		if ( canClose ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			// Older browsers show the prompt only when this is set.
			event.returnValue = true;
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ canClose ] );

	// A step change removes the button that was pressed, so move focus to the
	// heading of the new step.
	const bodyRef = useRef< HTMLDivElement >( null );
	const shownStepRef = useRef( state.step );
	useEffect( () => {
		if ( shownStepRef.current === state.step ) {
			return;
		}
		shownStepRef.current = state.step;
		bodyRef.current
			?.querySelector< HTMLElement >(
				'.woocommerce-fulfillment-importer-step h2'
			)
			?.focus();
	}, [ state.step ] );

	const StepComponent = STEP_COMPONENTS[ state.step ];

	return (
		<Modal
			className="woocommerce-fulfillment-importer-modal"
			overlayClassName="woocommerce-fulfillment-importer-overlay"
			title={ __( 'Import fulfillments', 'woocommerce' ) }
			onRequestClose={ handleRequestClose }
			// The window fills its overlay, so there is no outside to click.
			shouldCloseOnClickOutside={ false }
			shouldCloseOnEsc={ canClose }
			isDismissible={ canClose }
		>
			<div ref={ bodyRef }>
				<Stepper currentStep={ state.step } />
				<StepComponent
					state={ state }
					dispatch={ dispatch }
					onClose={ close }
				/>
			</div>
		</Modal>
	);
};

export default FulfillmentsImporterModal;
