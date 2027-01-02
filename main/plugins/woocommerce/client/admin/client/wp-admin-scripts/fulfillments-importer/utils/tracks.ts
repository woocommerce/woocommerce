/**
 * External dependencies
 */
import { recordEvent } from '@woocommerce/tracks';

/**
 * Record a Tracks event of the import wizard.
 *
 * Tracks runs the callbacks of the woocommerce_tracks_client_event_properties
 * filter. One that throws must not break the wizard, so the event is dropped.
 */
export function recordImporterEvent(
	...args: Parameters< typeof recordEvent >
): void {
	try {
		recordEvent( ...args );
	} catch {
		// Tracking is optional. The wizard carries on without the event.
	}
}
