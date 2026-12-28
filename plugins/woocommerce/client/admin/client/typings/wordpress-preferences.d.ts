declare module '@wordpress/preferences' {
	export const store: import( '@wordpress/data' ).StoreDescriptor<
		import( '@wordpress/data' ).ReduxStoreConfig<
			unknown,
			{
				set: ( scope: string, name: string, value: unknown ) => unknown;
			},
			{
				get: ( state: unknown, scope: string, name: string ) => unknown;
			}
		>
	>;
}
