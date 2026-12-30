/**
 * External dependencies
 */
import type { MediaUpload } from '@wordpress/media-utils';
import type { ComponentType } from 'react';

/**
 * Error type for media upload failures.
 *
 * At runtime, WordPress's `uploadMedia` passes `UploadError` instances
 * (extending `Error`) with `code`, `message`, and `file` properties.
 */
export type ErrorType = {
	code: string;
	message: string;
	file: File;
};

/**
 * Props for the MediaUpload component.
 *
 * The native `MediaUpload` declaration omits its props.
 */
export interface MediaUploadProps< T extends boolean = false > {
	addToGallery?: boolean;
	allowedTypes?: string[];
	gallery?: boolean;
	modalClass?: string;
	multiple?: T | string;
	value?: T extends true ? number[] : number;
	// eslint-disable-next-line @typescript-eslint/method-signature-style -- Preserve callback parameter bivariance.
	onSelect(
		value: T extends true
			? // eslint-disable-next-line @typescript-eslint/no-explicit-any
				Array< { id: number } & { [ k: string ]: any } >
			: // eslint-disable-next-line @typescript-eslint/no-explicit-any
				{ id: number } & { [ k: string ]: any }
	): void;
	// eslint-disable-next-line @typescript-eslint/method-signature-style -- Preserve callback parameter bivariance.
	render( props: { open(): void } ): JSX.Element;
	title?: string;
}

export type MediaUploadComponentType =
	typeof MediaUpload | ComponentType< MediaUploadProps< boolean > >;
