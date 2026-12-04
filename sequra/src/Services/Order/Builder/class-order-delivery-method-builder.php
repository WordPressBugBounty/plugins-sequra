<?php
/**
 * Order Delivery Method Builder Interface
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Services
 */

namespace SeQura\WC\Services\Order\Builder;

use Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils;
use SeQura\Core\BusinessLogic\Domain\Order\Models\OrderRequest\DeliveryMethod;
use WC_Order;

/**
 * Order Delivery Method Builder Interface
 */
class Order_Delivery_Method_Builder implements Interface_Order_Delivery_Method_Builder {

	/**
	 * Get Delivery Method
	 */
	public function build( ?WC_Order $order ): DeliveryMethod {

		if ( ! $order ) {
			$session          = WC()->session;
			$shipping_methods = $session ? WC()->session->chosen_shipping_methods : array();
			
			if ( ! $shipping_methods || empty( WC()->shipping->get_packages() ) ) {
				return new DeliveryMethod( 'default', null, 'default' );
			}
			$package         = current( WC()->shipping->get_packages() );
			$shipping_method = current( $shipping_methods );
			
			if ( ! isset( $package['rates'][ $shipping_method ] ) ) {
				return new DeliveryMethod( 'default', null, 'default' );
			}
			
			$rate = $package['rates'][ $shipping_method ];
			return new DeliveryMethod(
				$rate->label,
				null,
				$rate->id,
				$this->is_home_delivery( $rate->get_method_id() )
			);
		}
		
		$shipping_method = current( $order->get_shipping_methods() );

		if ( ! $shipping_method ) {
			return new DeliveryMethod( 'default', null, 'default' );
		}

		return new DeliveryMethod(
			$shipping_method->get_name() ? $shipping_method->get_name() : 'default',
			null,
			$shipping_method->get_method_id() ? $shipping_method->get_method_id() : 'default',
			$this->is_home_delivery( $shipping_method->get_method_id() )
		);
	}

	/**
	 * Whether the shipping method delivers to the shopper's address rather than a pickup place.
	 */
	private function is_home_delivery( string $method_id ): bool {
		/**
		 * WooCommerce core filter listing the local pickup shipping method ids.
		 *
		 * @since 4.5.0
		 */
		$pickup_method_ids = (array) \apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );

		if ( \method_exists( LocalPickupUtils::class, 'get_local_pickup_method_ids' ) ) {
			$pickup_method_ids = \array_merge( $pickup_method_ids, LocalPickupUtils::get_local_pickup_method_ids() );
		}

		/**
		 * Filter whether a shipping method is reported to seQura as home delivery.
		 *
		 * @since 4.5.0
		 */
		return (bool) \apply_filters(
			'sequra_is_home_delivery',
			! \in_array( $method_id, $pickup_method_ids, true ),
			$method_id
		);
	}
}
