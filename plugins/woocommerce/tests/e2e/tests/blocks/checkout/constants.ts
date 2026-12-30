export const SIMPLE_VIRTUAL_PRODUCT_NAME = 'Album';
export const SIMPLE_PHYSICAL_PRODUCT_NAME = 'Beanie';
export const FREE_SHIPPING_NAME = 'Free shipping';
export const FREE_SHIPPING_PRICE = 'Free';
export const FLAT_RATE_SHIPPING_NAME = 'Flat rate shipping';
export const FLAT_RATE_SHIPPING_PRICE = '$10.00';
export const DISCOUNTED_PRODUCT_NAME = 'Cap';
export const REGULAR_PRICED_PRODUCT_NAME = 'Polo';
export const INVALID_COUPON = 'invalidcoupon';
export const TEST_ADDRESS = {
	firstname: 'John',
	lastname: 'Doe',
	addressfirstline: '123 Easy Street',
	addresssecondline: 'Testville',
	country: 'United States (US)',
	city: 'New York',
	state: 'New York',
	postcode: '90210',
	email: 'john.doe@test.com',
	phone: '01234567890',
};

// Values for `overrideOptions()`. Both options are set every time, because
// `local-pickup.merchant` changes the stored values.
export const LOCAL_PICKUP_DISABLED = {
	woocommerce_pickup_location_settings: { enabled: 'no' },
	pickup_location_pickup_locations: [],
};
export const LOCAL_PICKUP_ENABLED = {
	woocommerce_pickup_location_settings: {
		enabled: 'yes',
		title: 'Pickup',
		tax_status: 'taxable',
		cost: '',
	},
	pickup_location_pickup_locations: [
		{
			name: 'Testing',
			address: {
				address_1: 'Test Address',
				city: 'Test City',
				state: 'CA',
				postcode: '90210',
				country: 'US',
			},
			details: 'Pickup method.',
			enabled: true,
		},
	],
};
