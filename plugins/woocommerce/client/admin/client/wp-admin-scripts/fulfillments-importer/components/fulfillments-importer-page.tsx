/**
 * External dependencies
 */
import React, { useEffect, useRef } from 'react';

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
import { leaveImporter } from '../utils/leave-importer';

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
 * The wizard. It holds the wizard state, so every time the screen is opened
 * the wizard starts again from the upload step.
 */
const FulfillmentsImporterPage: React.FC = () => {
	const [ state, dispatch ] = useImporterState();

	// An import that stopped with an error stays on the import step, so it is
	// not running any more.
	const isRunning = state.step === 'import' && state.error === null;

	// Leaving the screen stops a running import half way, so ask the browser
	// to confirm.
	useEffect( () => {
		if ( ! isRunning ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			// Older browsers show the prompt only when this is set.
			event.returnValue = true;
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ isRunning ] );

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
		<div className="woocommerce-fulfillment-importer" ref={ bodyRef }>
			<Stepper currentStep={ state.step } />
			<StepComponent
				state={ state }
				dispatch={ dispatch }
				onClose={ leaveImporter }
			/>
		</div>
	);
};

export default FulfillmentsImporterPage;
