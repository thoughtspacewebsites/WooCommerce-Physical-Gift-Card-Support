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
        $order = wc_get_order($order_id);
        if( ! $order ){
            return;
        }

        //Read the guard through the order object rather than the postmeta table. The matching
        //write below goes through CRUD ($order->update_meta_data), so under HPOS it lands in
        //whichever store is authoritative. Once the compatibility sync is switched off,
        //wp_postmeta is no longer backfilled and a raw get_post_meta() would always come back
        //empty - which would re-credit the same gift card on every transition to 'processing'.
        if( ! $order->get_meta('_updated_gc_balance') ) {
            //Start by finding all the products on this order and checking if one is a gift card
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
                    $result = $this->dependencies['gift_cards']->add_balance($card_number, $amount);

                    //add_balance() rejects unrecognized card number formats (issue #71) -
                    //make sure that rejection is actually visible instead of the order
                    //silently getting marked "handled" with no balance ever added.
                    if( is_wp_error($result) ){
                        $order->add_order_note( sprintf(
                            'Gift card balance NOT added - %s (order item #%d, card number: %s)',
                            $result->get_error_message(),
                            $item->get_id(),
                            $card_number
                        ) );
                    }

                }
            }
            
            $order->update_meta_data( '_updated_gc_balance', true );
            $order->save();
        }
    }

    public function revert_card_balance($order_id, $refund_id){
        //Fetch fresh, not a possibly-stale object from earlier in this request - we need
        //get_total_refunded() to reflect the refund that just fired.
        $order = wc_get_order($order_id);
        if( ! $order ){
            return;
        }

        if( $order->get_meta('_gc_reversed') ){
            return;
        }

        $gift_card_items = array();
        foreach($order->get_items() as $item){
            $product = $item->get_product();
            if( ! $product || $product->get_slug() != "gift-card" ){
                continue;
            }

            //Same card-code meta the purchase side reads (issue #48's blank-code guard applies here too)
            $card_number = $item->get_meta('gift_card_code');
            if(empty($card_number)){
                continue;
            }

            $gift_card_items[] = array( 'item' => $item, 'card_number' => $card_number );
        }

        if( empty($gift_card_items) ){
            return;
        }

        //The POS refund endpoint (REST_pos_refund) creates a lump-sum refund with no
        //line_items - there is no per-product attribution to read, so we can't tell which
        //line a given refund dollar amount was "for." Only claw back once the ORDER is fully
        //refunded, when it's unambiguous that every line (including the gift card) was covered.
        //Round to cents first - float drift from tax/rounding could make a genuine full
        //refund read as "partial" and silently skip the clawback.
        $total_refunded = round( (float) $order->get_total_refunded(), 2 );
        $order_total = round( (float) $order->get_total(), 2 );

        //A $0 order (fully comped) has nothing to claw back - 0 >= 0 would otherwise read as
        //"fully refunded" and trigger a pointless clawback attempt.
        if( $order_total <= 0 ){
            return;
        }

        if( $total_refunded < ($order_total - 0.005) ){
            //Can't safely claw back without risking zeroing a card the customer still
            //legitimately holds - flag it for a human instead of guessing or staying silent.
            //Only write this once per order - repeated partial refunds building toward a full
            //refund shouldn't spam a fresh note on every single one.
            if( ! $order->get_meta('_gc_partial_refund_flagged') ){
                foreach($gift_card_items as $gc){
                    $order->add_order_note( sprintf(
                        'Refund #%d processed; order not yet fully refunded. Gift card %s balance was NOT auto-adjusted - manual review needed if this refund was meant to cover the gift card. (issue #49)',
                        $refund_id,
                        $gc['card_number']
                    ) );
                }
                $order->update_meta_data( '_gc_partial_refund_flagged', true );
                $order->save();
            }
            return;
        }

        foreach($gift_card_items as $gc){
            $this->dependencies['gift_cards']->subtract_balance( $gc['card_number'], $gc['item']->get_total() );
        }

        $order->update_meta_data( '_gc_reversed', true );
        $order->save();
    }
}
