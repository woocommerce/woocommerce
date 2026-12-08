/**
 * External dependencies
 */
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	DropZone,
	FormFileUpload,
	Notice,
	TextControl,
} from '@wordpress/components';
import { Card, CollapsibleCard, Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { prepare } from '../../data/api';
import { errorMessage } from '../../data/errors';
import { downloadCsv } from '../../utils/csv';
import type { StepComponentProps } from './types';

// Same as FulfillmentsCsvImporter::MAX_IMPORT_ROWS, for when the page does not pass it.
const FALLBACK_MAX_ROWS = 5000;

const SAMPLE_CSV = [
	'order_number,tracking_number,shipment_provider,tracking_url,items',
	'1001,1Z999AA10123456784,UPS,https://www.ups.com/track?tracknum=1Z999AA10123456784,',
	'1002,9400100000000000000000,USPS,,',
].join( '\n' );

const ONE_DECIMAL = { maximumFractionDigits: 1 };

function formatBytes( bytes: number ): string {
	if ( bytes < 1024 ) {
		/* translators: %s: file size in bytes. */
		return sprintf( __( '%s B', 'woocommerce' ), bytes.toLocaleString() );
	}
	const kb = bytes / 1024;
	if ( kb < 1024 ) {
		return sprintf(
			/* translators: %s: file size in kilobytes. */
			__( '%s KB', 'woocommerce' ),
			kb.toLocaleString( undefined, ONE_DECIMAL )
		);
	}
	return sprintf(
		/* translators: %s: file size in megabytes. */
		__( '%s MB', 'woocommerce' ),
		( kb / 1024 ).toLocaleString( undefined, ONE_DECIMAL )
	);
}

/**
 * The server validates thoroughly; this only keeps obvious non-CSV drops
 * (images, PDFs) from being staged.
 */
function isCsvLikeFile( file: File ): boolean {
	return (
		/\.(csv|txt)$/i.test( file.name ) ||
		[ 'text/csv', 'text/plain', 'application/csv' ].includes( file.type )
	);
}

// The ways the prepare endpoint accepts to write a tab, besides the character.
const TAB_SPELLINGS = [ 'tab', '\\t', '\\\\t' ];

/**
 * Same rule as the prepare endpoint: empty for a comma, a tab spelling, or one
 * ASCII character other than a quote or a line break.
 */
function isValidDelimiter( value: string ): boolean {
	if ( value === '' || TAB_SPELLINGS.includes( value.toLowerCase() ) ) {
		return true;
	}
	return (
		value.length === 1 &&
		value.charCodeAt( 0 ) < 0x80 &&
		! [ '"', '\r', '\n' ].includes( value )
	);
}

function delimiterError(): string {
	return __(
		'Enter one character, such as a comma or a semicolon, or enter "tab".',
		'woocommerce'
	);
}

const UploadStep: React.FC< StepComponentProps > = ( { state, dispatch } ) => {
	const [ localError, setLocalError ] = useState< string | null >( null );
	// The delimiter Continue refused, so the field can say it is invalid
	// until the merchant changes it.
	const [ refusedDelimiter, setRefusedDelimiter ] = useState< string | null >(
		null
	);
	const headingRef = useRef< HTMLHeadingElement >( null );

	// The prepare request in flight, if any. It is aborted when the file
	// changes, when a new prepare starts and when the step unmounts, so a
	// late response cannot attach its token to a newer wizard session.
	const prepareRef = useRef< AbortController | null >( null );
	useEffect( () => {
		return () => {
			prepareRef.current?.abort();
		};
	}, [] );

	// Latest generation, read when a response arrives rather than when the
	// request was sent, so a RESET while this step stays mounted is seen too.
	const generationRef = useRef( state.generation );
	useEffect( () => {
		if ( generationRef.current === state.generation ) {
			return;
		}
		generationRef.current = state.generation;
		// A restarted wizard starts without the old session's errors.
		setLocalError( null );
		setRefusedDelimiter( null );
	}, [ state.generation ] );

	// wp_localize_script casts scalars to strings, so coerce before formatting.
	const maxRows =
		Number( window.wcFulfillmentsImporterSettings?.maxRows ) ||
		FALLBACK_MAX_ROWS;

	const setFile = useCallback(
		( next: File | null ) => {
			prepareRef.current?.abort();
			prepareRef.current = null;
			setLocalError( null );
			dispatch( { type: 'SET_FILE', file: next } );
		},
		[ dispatch ]
	);

	// Both the picker and the drop zone go through the same check.
	const acceptFile = useCallback(
		( next: File | null ) => {
			if ( ! next ) {
				return;
			}
			if ( ! isCsvLikeFile( next ) ) {
				setLocalError(
					__(
						'Invalid file type. The importer supports CSV and TXT file formats.',
						'woocommerce'
					)
				);
				return;
			}
			setFile( next );
		},
		[ setFile ]
	);

	const onContinue = useCallback( async () => {
		if ( ! state.file ) {
			setLocalError(
				__( 'Choose a CSV file to upload.', 'woocommerce' )
			);
			return;
		}
		if ( ! isValidDelimiter( state.delimiter ) ) {
			setLocalError( delimiterError() );
			setRefusedDelimiter( state.delimiter );
			return;
		}
		setLocalError( null );
		setRefusedDelimiter( null );

		prepareRef.current?.abort();
		const controller = new AbortController();
		prepareRef.current = controller;
		const generation = state.generation;
		// True once this attempt was aborted or the wizard restarted; nothing
		// from it may reach the reducer after that.
		const isStale = () =>
			controller.signal.aborted || generationRef.current !== generation;

		dispatch( { type: 'SET_BUSY', value: true } );
		// Keep a copy of the content: the File handle references the on-disk
		// file, so a later read fails if it was moved or edited, and Back to
		// mapping and the failed-rows export need the bytes that were
		// uploaded. Bytes, not text(), which would decode them as UTF-8.
		let bytes: ArrayBuffer | null = null;
		try {
			bytes = await state.file.arrayBuffer();
		} catch ( error ) {
			// Breadcrumb for a later export failure.
			window.console?.warn?.(
				'Fulfillments importer: could not cache the file content.',
				error
			);
		}
		if ( isStale() ) {
			return;
		}
		dispatch( { type: 'SET_FILE_BYTES', bytes } );
		try {
			const response = await prepare( {
				file: state.file,
				delimiter: state.delimiter,
				notifyCustomer: state.notifyCustomer,
				updateExisting: state.updateExisting,
				signal: controller.signal,
			} );
			if ( isStale() ) {
				return;
			}
			dispatch( { type: 'PREPARE_OK', payload: response } );
		} catch ( error ) {
			if ( isStale() ) {
				return;
			}
			dispatch( { type: 'ERROR', message: errorMessage( error ) } );
		} finally {
			if ( prepareRef.current === controller ) {
				prepareRef.current = null;
			}
		}
	}, [
		state.file,
		state.delimiter,
		state.notifyCustomer,
		state.updateExisting,
		state.generation,
		dispatch,
	] );

	const error = localError || state.error;
	const isDelimiterInvalid =
		refusedDelimiter !== null && refusedDelimiter === state.delimiter;

	return (
		<div className="woocommerce-fulfillment-importer-step woocommerce-fulfillment-importer-step--upload">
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
							{ __( 'Upload a CSV file', 'woocommerce' ) }
						</Text>
						<Text render={ <p /> }>
							{ __(
								'Upload the CSV file from your warehouse or shipping partner. You can check how its columns are matched in the next step.',
								'woocommerce'
							) }
						</Text>

						{ error ? (
							<Notice
								status="error"
								isDismissible
								onRemove={ () => {
									// The notice and its close button go away, so keep focus in the step.
									headingRef.current?.focus();
									setLocalError( null );
									dispatch( { type: 'CLEAR_ERROR' } );
								} }
							>
								{ error }
							</Notice>
						) : null }

						<div className="woocommerce-fulfillment-importer-dropzone">
							<DropZone
								label={ __(
									'Drop your CSV file here',
									'woocommerce'
								) }
								onFilesDrop={ ( files: File[] ) =>
									acceptFile( files[ 0 ] ?? null )
								}
							/>
							<Text className="woocommerce-fulfillment-importer-dropzone__hint">
								{ __( 'Drag a CSV file here', 'woocommerce' ) }
							</Text>
							<FormFileUpload
								accept=".csv,text/csv,text/plain"
								onChange={ ( event ) =>
									acceptFile(
										event.currentTarget.files?.[ 0 ] ?? null
									)
								}
								render={ ( { openFileDialog } ) => (
									<Button
										variant="secondary"
										onClick={ openFileDialog }
									>
										{ __(
											'Choose CSV file',
											'woocommerce'
										) }
									</Button>
								) }
							/>
						</div>

						<Text render={ <p /> } aria-live="polite">
							{ state.file
								? sprintf(
										/* translators: 1: file name, 2: file size */
										__( '%1$s (%2$s)', 'woocommerce' ),
										state.file.name,
										formatBytes( state.file.size )
									)
								: __( 'No file selected.', 'woocommerce' ) }
						</Text>

						<Text render={ <p /> } variant="body-sm">
							{ __(
								'Required columns: order number, tracking number, carrier. Optional: tracking URL, items.',
								'woocommerce'
							) }
						</Text>

						<Stack
							direction="row"
							gap="md"
							align="center"
							wrap="wrap"
						>
							<Button
								variant="link"
								onClick={ () =>
									downloadCsv(
										'fulfillments-sample.csv',
										SAMPLE_CSV
									)
								}
							>
								{ __(
									'Download a sample CSV file',
									'woocommerce'
								) }
							</Button>
							<Text variant="body-sm">
								{ sprintf(
									/* translators: %s: maximum number of rows per file. */
									_n(
										'Up to %s row per file',
										'Up to %s rows per file',
										maxRows,
										'woocommerce'
									),
									maxRows.toLocaleString()
								) }
							</Text>
						</Stack>

						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Update existing fulfillments when the tracking number matches.',
								'woocommerce'
							) }
							checked={ state.updateExisting }
							onChange={ ( value: boolean ) =>
								dispatch( {
									type: 'SET_UPDATE_EXISTING',
									value,
								} )
							}
						/>
					</Stack>
				</Card.Content>
			</Card.Root>

			<CollapsibleCard.Root className="woocommerce-fulfillment-importer-step__card">
				<CollapsibleCard.Header render={ <h2 /> }>
					<Text variant="heading-sm">
						{ __( 'Advanced options', 'woocommerce' ) }
					</Text>
				</CollapsibleCard.Header>
				<CollapsibleCard.Content>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'CSV delimiter', 'woocommerce' ) }
						help={
							isDelimiterInvalid
								? delimiterError()
								: __(
										'The character between the columns. Comma is the default. Enter "tab" for a tab-separated file.',
										'woocommerce'
									)
						}
						aria-invalid={ isDelimiterInvalid || undefined }
						// The pending request uses the value it was sent with.
						disabled={ state.isBusy }
						// The server sends a tab back as the character, which
						// would look like an empty field.
						value={
							state.delimiter === '\t' ? 'tab' : state.delimiter
						}
						placeholder=","
						onChange={ ( value: string ) =>
							dispatch( {
								type: 'SET_DELIMITER',
								delimiter: value,
							} )
						}
					/>
				</CollapsibleCard.Content>
			</CollapsibleCard.Root>

			<Stack
				render={ <footer /> }
				direction="row"
				justify="flex-end"
				gap="sm"
			>
				<Button
					variant="primary"
					onClick={ onContinue }
					isBusy={ state.isBusy }
					disabled={ ! state.file || state.isBusy }
					// Keeps focus on the button while the file is checked.
					accessibleWhenDisabled
				>
					{ __( 'Continue', 'woocommerce' ) }
				</Button>
			</Stack>
		</div>
	);
};

export default UploadStep;
