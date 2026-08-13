<?php
// don't load directly
if ( ! defined( 'ABSPATH' ) ) {
	die( '-1' );
}



/**
 * This class handles any mods to the inbuilt WooCommerce functionality
 * required to make our plugin function
 **/
class WPGCS_Woocommerce_Overrides {
	
	private static $active_instance = false;
	
	private $dependencies = array();
	
	/**
     * public static function initialize($dependencies = array())
     * 
     * This is our singleton replacement for __construct()
     * We made __construct private so it can't be called from outside
     * our class, then we make everyone instantiate by calling the
     * initialize method.
    **/
    public static function initialize($dependencies = array()) {
        
        if( null == self::$active_instance ) {
            $classname = get_called_class();
            self::$active_instance = new $classname($dependencies);
        } 
        return self::$active_instance;
        
    } 
    

    //NO DIRECT INSTANTIATING PLZ
    private function __construct($dependencies){
        
        $this->dependencies = $dependencies;
        
        //When order is paid, we need to update the gift card balance
        add_action('woocommerce_order_status_processing', array(&$this, 'update_card_balance'), 10, 1);

        //When an order gets refunded, claw back any gift-card balance it loaded (issue #49)
        add_action('woocommerce_order_refunded', array(&$this, 'revert_card_balance'), 10, 2);

    }
    
    

    public function update_card_balance($order_id){
        if( ! get_post_meta( $order_id, '_updated_gc_balance', true ) ) {
            //Start by finding all the products on this order and checking if one is a gift card
            $order = wc_get_order($order_id);
            $order_items = $order->get_items();
            foreach($order_items as $item){
                $product = $item->get_product();
                $slug = $product->get_slug();
                if($slug == "gift-card"){

                    //We found a gift card, lets get the card number from meta data and add this balance to our DB
                    $card_number = $item->get_meta('gift_card_code');

                    //Website gift card purchases have no card code at purchase time (they're
                    //assigned manually later). Skipping them here avoids creating/accumulating a
                    //blank-numbered card that shows up as "NaN" in the POS. (issue #48)
                    if(empty($card_number)){
                        continue;
                    }

                    //Now we need to get the amount of the gift card
                    $amount = $item->get_total();

                    //Finally we can add the amount to the gift card
                    $this->dependencies['gift_cards']->add_balance($card_number, $amount);
                    
                }
            }
            
            $order->update_meta_data( '_updated_gc_balance', true );
            $order->save();
        }
    }

    public function revert_card_balance($order_id, $refund_id){
        if( get_post_meta( $refund_id, '_reverted_gc_balance', true ) ) {
            return;
        }

        $order = wc_get_order($order_id);
        $refund = wc_get_order($refund_id);
        if( ! $order || ! $refund ){
            return;
        }

        //Walk the items actually covered by THIS refund, not the whole order - a partial
        //refund that doesn't touch the gift card line item should leave the card alone.
        $refund_items = $refund->get_items();
        foreach($refund_items as $refund_item){
            $original_item_id = $refund_item->get_meta('_refunded_item_id');
            $original_item = $original_item_id ? $order->get_item($original_item_id) : false;
            if( ! $original_item ){
                continue;
            }

            $product = $original_item->get_product();
            if( ! $product || $product->get_slug() != "gift-card" ){
                continue;
            }

            //Same card-code meta the purchase side reads, on the ORIGINAL order item -
            //that's the one guaranteed to carry it (issue #48's blank-code guard applies here too)
            $card_number = $original_item->get_meta('gift_card_code');
            if(empty($card_number)){
                continue;
            }

            //Refund line item totals are stored negative
            $refunded_amount = abs( floatval( $refund_item->get_total() ) );
            if($refunded_amount <= 0){
                continue;
            }

            $this->dependencies['gift_cards']->subtract_balance($card_number, $refunded_amount);
        }

        $refund->update_meta_data( '_reverted_gc_balance', true );
        $refund->save();
    }
}
