<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Mocks;

/**
 * Stand-in for the WooPayments onboarding service, which WooCommerce looks up by its class name.
 */
class FakeWooPaymentsOnboardingService {
	const TEST_MODE_OPTION = 'wcpay_onboarding_test_mode';
}
