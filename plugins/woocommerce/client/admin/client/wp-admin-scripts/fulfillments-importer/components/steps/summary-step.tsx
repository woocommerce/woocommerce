/**
 * External dependencies
 */
import React, { useCallback, useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import { Card, Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import ImporterSummaryPanel from '../importer-summary';
import { prepare } from '../../data/api';
import { errorMessage } from '../../data/errors';
import { buildFailedRowsCsv, downloadCsv } from '../../utils/csv';
import { recordImporterEvent } from '../../utils/tracks';
import type { StepComponentProps } from './types';

function failedRowsFilename( original: string | undefined ): string {
	const base = ( original || 'import' ).replace( /\.[^.]+$/, '' );
	return `${ base }-failed-rows.csv`;
}

const SummaryStep: React.FC< StepComponentProps > = ( {
	state,
	dispatch,
	onClose,
} ) => {
	const headingRef = useRef< HTMLHeadingElement >( null );

	// The restage request in flight, if any. It is aborted when the step
	// unmounts, so a late response cannot open the mapping step again.
	const prepareRef = useRef< AbortController | null >( null );
	// False once the step is gone, so a late export read does nothing.
	const isMountedRef = useRef( true );
	useEffect( () => {
		isMountedRef.current = true;
		return () => {
			isMountedRef.current = false;
			prepareRef.current?.abort();
		};
	}, [] );

	// Read when the response arrives, so a RESET while this step stays mounted is seen too.
	const generationRef = useRef( state.generation );
	useEffect( () => {
		generationRef.current = state.generation;
	}, [ state.generation ] );

	const summary = state.summary;
	const failed = summary?.failed ?? 0;
	const imported = ( summary?.created ?? 0 ) + ( summary?.updated ?? 0 );
	const failedRows = summary?.rows.filter(
		( row ) => row.status === 'failed'
	);
	// Row details arrive per chunk, so they can be absent while the counter is not.
	const canDownloadFailedRows = Boolean( state.file && failedRows?.length );

	// Most failures are problems with the file the warehouse sent, so the
	// export is the failed rows in their original columns plus a reason
	// column, ready to send straight back.
	const onDownloadFailedRows = useCallback( async () => {
		if ( ! state.file || ! failedRows?.length ) {
			return;
		}
		const generation = state.generation;
		const isStale = () =>
			! isMountedRef.current || generationRef.current !== generation;
		try {
			// Prefer the copy read at upload time; the File handle fails if
			// the on-disk file changed since it was chosen.
			const bytes = state.fileBytes ?? ( await state.file.arrayBuffer() );
			if ( isStale() ) {
				return;
			}
			downloadCsv(
				failedRowsFilename( state.file.name ),
				buildFailedRowsCsv( bytes, state.delimiter, failedRows )
			);
			recordImporterEvent( 'fulfillment_import_failed_rows_downloaded', {
				failed_rows: failedRows.length,
			} );
		} catch ( error ) {
			// The read can fail after the merchant started a new import. A
			// running restage reports its own result, and ERROR would clear
			// its busy state.
			if ( ! isStale() && ! prepareRef.current ) {
				dispatch( { type: 'ERROR', message: errorMessage( error ) } );
			}
		}
	}, [
		state.file,
		state.fileBytes,
		state.delimiter,
		state.generation,
		failedRows,
		dispatch,
	] );

	// The finished session keeps the mapping of its run, so a new mapping
	// needs a new session: stage the file again. The reducer keeps the
	// merchant's mapping when the headers are unchanged.
	const onBackToMapping = useCallback( async () => {
		if ( ! state.file ) {
			return;
		}
		prepareRef.current?.abort();
		const controller = new AbortController();
		prepareRef.current = controller;
		const generation = state.generation;
		const isStale = () =>
			controller.signal.aborted || generationRef.current !== generation;

		dispatch( { type: 'SET_BUSY', value: true } );
		try {
			// Send the bytes read at upload time; the File handle fails if the
			// on-disk file was edited or moved since it was chosen.
			const file =
				state.fileBytes === null
					? state.file
					: new File( [ state.fileBytes ], state.file.name, {
							type: state.file.type,
						} );
			const response = await prepare( {
				file,
				delimiter: state.delimiter,
				notifyCustomer: state.notifyCustomer,
				updateExisting: state.updateExisting,
				signal: controller.signal,
			} );
			if ( ! isStale() ) {
				dispatch( { type: 'PREPARE_OK', payload: response } );
			}
		} catch ( error ) {
			if ( ! isStale() ) {
				dispatch( { type: 'ERROR', message: errorMessage( error ) } );
			}
		} finally {
			if ( prepareRef.current === controller ) {
				prepareRef.current = null;
			}
		}
	}, [
		state.file,
		state.fileBytes,
		state.delimiter,
		state.notifyCustomer,
		state.updateExisting,
		state.generation,
		dispatch,
	] );

	const allOrderNotFound =
		failed > 0 &&
		Boolean( failedRows?.length ) &&
		Boolean(
			failedRows?.every( ( row ) => row.code === 'order_not_found' )
		);

	let heading: string = __( 'Import complete', 'woocommerce' );
	let footerButtons: React.ReactNode;
	if ( failed === 0 ) {
		footerButtons = (
			<>
				<Button
					variant="secondary"
					onClick={ () => dispatch( { type: 'RESET' } ) }
				>
					{ __( 'Import another file', 'woocommerce' ) }
				</Button>
				<Button variant="primary" onClick={ onClose }>
					{ __( 'Done', 'woocommerce' ) }
				</Button>
			</>
		);
	} else if ( imported > 0 ) {
		heading = __( 'Import finished with errors', 'woocommerce' );
		footerButtons = (
			<>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Done', 'woocommerce' ) }
				</Button>
				<Button
					variant="secondary"
					onClick={ () => dispatch( { type: 'RESET' } ) }
				>
					{ __( 'Import another file', 'woocommerce' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ onDownloadFailedRows }
					disabled={ ! canDownloadFailedRows }
				>
					{ __( 'Download failed rows', 'woocommerce' ) }
				</Button>
			</>
		);
	} else {
		heading = __( 'Nothing was imported', 'woocommerce' );
		// Nothing imported is usually a mapping mistake rather than bad
		// data, so going back to mapping is the most useful action.
		footerButtons = (
			<>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Done', 'woocommerce' ) }
				</Button>
				<Button
					variant="secondary"
					onClick={ onDownloadFailedRows }
					disabled={ ! canDownloadFailedRows }
				>
					{ __( 'Download failed rows', 'woocommerce' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ onBackToMapping }
					isBusy={ state.isBusy }
					disabled={ state.isBusy || ! state.file }
					// Keeps focus on the button while the file is staged again.
					accessibleWhenDisabled
				>
					{ __( 'Back to mapping', 'woocommerce' ) }
				</Button>
			</>
		);
	}

	return (
		<div className="woocommerce-fulfillment-importer-step woocommerce-fulfillment-importer-step--summary">
			<Card.Root className="woocommerce-fulfillment-importer-step__card">
				<Card.Content>
					<Stack
						direction="column"
						gap="lg"
						className="woocommerce-fulfillment-importer-step__card-body"
					>
						<Text
							variant="heading-md"
							render={ <h2 ref={ headingRef } tabIndex={ -1 } /> }
						>
							{ heading }
						</Text>

						{ state.error ? (
							<Notice
								status="error"
								isDismissible
								onRemove={ () => {
									// The notice and its close button go away, so keep focus in the step.
									headingRef.current?.focus();
									dispatch( { type: 'CLEAR_ERROR' } );
								} }
							>
								{ state.error }
							</Notice>
						) : null }

						{ failed > 0 && imported === 0 ? (
							<Notice status="error" isDismissible={ false }>
								{ allOrderNotFound
									? __(
											'No matching order was found for the failed rows. A column may be mapped to the wrong field.',
											'woocommerce'
										)
									: __(
											'Check the messages below, then fix the file or the mapping and try again.',
											'woocommerce'
										) }
							</Notice>
						) : null }

						{ summary ? (
							<ImporterSummaryPanel summary={ summary } />
						) : null }
					</Stack>
				</Card.Content>
			</Card.Root>
			<Stack
				render={ <footer /> }
				direction="row"
				justify="flex-end"
				gap="sm"
			>
				{ footerButtons }
			</Stack>
		</div>
	);
};

export default SummaryStep;
