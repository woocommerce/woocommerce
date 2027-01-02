export interface ImporterRowResult {
	row: number;
	status: 'created' | 'updated' | 'skipped' | 'failed';
	message: string;
	/**
	 * Raw order number value from the CSV, so failed rows can still name the
	 * order the file referred to. The server sends it for every row.
	 */
	order_number?: string;
	/** Stable machine-readable reason, present on failed and skipped rows. */
	code?: string;
	order_id?: number;
	/** HPOS-aware admin edit URL, present when the order was resolved. */
	order_edit_url?: string;
	fulfillment_id?: number;
	notified?: boolean;
}

export interface ImporterSummary {
	created: number;
	updated: number;
	skipped: number;
	failed: number;
	notified: number;
	/** Skipped rows per reason. Optional: the response guard checks only the five totals. */
	skipped_duplicate?: number;
	skipped_existing?: number;
	skipped_unchanged?: number;
	rows: ImporterRowResult[];
}

/**
 * Values arrive through wp_localize_script, which casts scalars to strings,
 * so numeric fields must be coerced before use.
 */
export interface ImporterSettings {
	importRoute?: string;
	chunkSize?: number | string;
	maxRows?: number | string;
	// Orders list the import screen returns to.
	ordersUrl?: string;
	// Where the merchant came from, for the Tracks event. Read by the server from
	// the `fulfillments_import_source` query argument.
	source?: string;
	// Import screen the orders list links to. Only sent on the orders list.
	importerUrl?: string;
}

export type CanonicalColumnKey =
	| 'order_number'
	| 'tracking_number'
	| 'shipment_provider'
	| 'tracking_url'
	| 'items'
	| '';

/**
 * What a CSV column can be mapped to in the UI. The empty string means the
 * column is still unassigned; 'skip' means the merchant chose "Do not import".
 * The distinction lets the mapping screen flag only genuinely unassigned
 * columns when a required field is missing. Neither value is sent on the wire.
 */
export type MappingChoice = CanonicalColumnKey | 'skip';

/**
 * CSV column index => mapping choice.
 */
export type ColumnMapping = Record< number, MappingChoice >;

export interface PrepareResponse {
	token: string;
	headers: string[];
	sample: string[];
	total: number;
	/**
	 * The server returns string-keyed indices ("0", "1", ...) per the REST contract.
	 */
	detected_mapping: Record< string, CanonicalColumnKey >;
	delimiter: string;
}

export interface RunChunkCounts {
	created: number;
	updated: number;
	skipped: number;
	failed: number;
	notified: number;
	/** Skipped rows per reason. Optional: the response guard checks only the five totals. */
	skipped_duplicate?: number;
	skipped_existing?: number;
	skipped_unchanged?: number;
}

export interface RunChunkResponse {
	processed: number;
	total: number;
	done: boolean;
	counts: RunChunkCounts;
	rows: ImporterRowResult[];
	summary?: ImporterSummary;
}
