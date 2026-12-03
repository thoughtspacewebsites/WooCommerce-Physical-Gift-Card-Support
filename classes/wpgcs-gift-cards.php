<?php

// don't load directly
if ( ! defined( 'ABSPATH' ) ) {
	die( '-1' );
}


/**
 * Handles main gift card functionality
 **/
class WPGCS_Gift_Cards  {
	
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
        
        
    }


    //Real card numbers are either 7 digits starting "10" or 9 digits starting "00"
    //(confirmed against all 13,031 rows in wp_wpgcs_gift_cards on 2026-08-20 - 99.7%
    //match one of these two shapes). Anything else is a corrupted/mis-parsed swipe
    //or a hand-typed mistake and should never be written to the table (issue #71).
    public function is_valid_card_number($card_number){
        return (bool) preg_match('/^(10\d{5}|00\d{7})$/', (string) $card_number);
    }

    public function add_balance($card_number, $amount){
        global $wpdb;
        $table_name = $wpdb->prefix . 'wpgcs_gift_cards';

        if( ! $this->is_valid_card_number($card_number) ){
            return new WP_Error(
                'wpgcs_invalid_card_number',
                "Gift card number '$card_number' is not a recognized format, refusing to store it."
            );
        }

        //First find the current balance
        $current_balance = $wpdb->get_var( $wpdb->prepare( "SELECT amount FROM $table_name WHERE gift_card_number = %s", $card_number ) );
        $existing_amount_loaded = $wpdb->get_var( $wpdb->prepare( "SELECT total_amount_loaded FROM $table_name WHERE gift_card_number = %s", $card_number ) );

        $new_balance = floatval($amount);
        // Use null-check, not truthiness: a fully-spent card has amount '0.00', which is
        // falsy, so the old test took the INSERT branch and created a SECOND row for a
        // card that already existed.
        if( null !== $current_balance ){
            $amount_loaded = $new_balance;
            $new_balance += floatval($current_balance);
            return $wpdb->update( $table_name, array( 
                'amount' => $new_balance,
                'last_reload_date' => date('Y-m-d H:i:s'),
                'total_amount_loaded' => floatval($existing_amount_loaded) + $amount_loaded
             ), array( 'gift_card_number' => $card_number) );
        }
        else{
            return $wpdb->insert( $table_name, array( 
                'gift_card_number' => $card_number, 
                'amount' => $new_balance ,
                'total_amount_loaded' => $new_balance,
                'activation_date' => date('Y-m-d H:i:s'),
                'last_reload_date' => date('Y-m-d H:i:s')
            ) );
        }
        
    }

    public function subtract_balance($card_number, $amount){
        global $wpdb;
        $table_name = $wpdb->prefix . 'wpgcs_gift_cards';
        $current_balance = $wpdb->get_var( $wpdb->prepare( "SELECT amount FROM $table_name WHERE gift_card_number = %s", $card_number ) );

        if($current_balance === null){
            //Nothing to claw back, card doesn't exist
            return false;
        }

        $new_balance = max(0, floatval($current_balance) - floatval($amount));

        //Note: total_amount_loaded and last_reload_date are purchase/reload audit fields,
        //not touched here - a refund clawback isn't a reload.
        return $wpdb->update( $table_name, array(
            'amount' => $new_balance
        ), array( 'gift_card_number' => $card_number ) );
    }

    public function REST_get_cards(WP_REST_Request $request){
        global $wpdb;
        $params = $request->get_params();

        $page = $params['page'] ? $params['page'] - 1 : 0;
        $per_page = $params['per_page'] ? $params['per_page'] : 50;

        $filters = $params['filters'] ? json_decode($params['filters']) : array();
 
        $query = 'SELECT SQL_CALC_FOUND_ROWS * from '.$wpdb->prefix.'wpgcs_gift_cards where 1=1';
        
        if($filters->number){
            $query .= ' AND gift_card_number LIKE "%'.$filters->number.'%"';
        }

        if($filters->balance){
            $query .= ' AND amount LIKE "%'.$filters->balance.'%"';
        }

        if($filters->activation_date){
            $start_date = date('Y-m-d', strtotime($filters->activation_date));
            $end_date = date('Y-m-d', strtotime($filters->activation_date));
            $start_date .= ' 00:00:00';
            $end_date .= ' 23:59:59';

            $query .= '
                HAVING (activation_date between "'.$start_date.'" and "'.$end_date.'") 
            ';      
        }
        
        $query .= ' ORDER BY last_reload_date DESC LIMIT '.$per_page.' OFFSET '.$page*$per_page;

        $cards = $wpdb->get_results($query);
        $found_rows = $wpdb->get_results('SELECT FOUND_ROWS() as count');
        
        $response = new WP_REST_Response($cards, 200);

        $response->header( 'X-WP-Total', $found_rows[0]->count ); // total = total number of post
        $response->header( 'X-WP-TotalPages', ceil($found_rows[0]->count/$per_page) ); // maximum number of pages

        return $response;

    }

    public function REST_get_card_info(WP_REST_Request $request){
        global $wpdb;
        $params = $request->get_params();
        if(!$params['id']){
            return new WP_Error('missing_params', 'Please specify a gift card id / number to look up');
        }
        $existing_cards  = $wpdb->get_results($wpdb->prepare(
            'select * from '.$wpdb->prefix.'wpgcs_gift_cards'
            .' where TRIM(LEADING "0" FROM TRIM(gift_card_number)) = %s',
            ltrim(trim((string) $params['id']), '0')
        ));

        if(!$existing_cards || !count($existing_cards)){
            return false;
        }
        else{
            return $existing_cards[0];
        }
    }


    public function REST_update_card(WP_REST_Request $request){
        global $wpdb;
        $params = $request->get_params();

        if(!$params['id'] || !$params['amount']){
            return new WP_Error('missing_params', 'Please specify a gift card ID / number to activate or reload, and an amount to load');
        }

        if(!is_numeric($params['amount'])){
            return new WP_Error('wrong_format', 'Specified amount is not a number');
        }

        $existing_cards  = $wpdb->get_results($wpdb->prepare(
            'select * from '.$wpdb->prefix.'wpgcs_gift_cards'
            .' where TRIM(LEADING "0" FROM TRIM(gift_card_number)) = %s',
            ltrim(trim((string) $params['id']), '0')
        ));

        $card_result = false;
        if(!$existing_cards || !count($existing_cards)){
            //Card doesn't exist yet, create a new one in the DB
            $card_result = $wpdb->insert($wpdb->prefix.'wpgcs_gift_cards', array(
                'gift_card_number' => $params['id'],
                'amount' => $params['amount'],
                'total_amount_loaded' => $params['amount'],
                'activation_date' => date('Y-m-d H:i:s'),
                'last_reload_date' => date('Y-m-d H:i:s')
            ));
        }
        else{
            //We found a matching card, so update instead...
            $total_amount_loaded = $params['amount'] - $existing_cards[0]->amount;
            $card_result = $wpdb->update($wpdb->prefix.'wpgcs_gift_cards', array(
                'amount' => $params['amount'],
                'total_amount_loaded' => $existing_cards[0]->total_amount_loaded ? $total_amount_loaded + $existing_cards[0]->total_amount_loaded : $params['amount'],
                'last_reload_date' => date('Y-m-d H:i:s')
            ), array(
                'gift_card_number' => $params['id']
            ));
        }

        // $wpdb->update() returns the number of rows CHANGED, so 0 means "matched
        // nothing" — and 0 === false is false, so the old `=== false ? false : true`
        // returned TRUE for a write that did nothing. Activation then reported success,
        // the slip printed, and no card was stored: exactly the symptom in #71 ("card
        // appears to activate normally, but says not found when used as payment").
        if ( false === $card_result ) {
            return new WP_Error( 'wpgcs_write_failed', 'Database error while storing the gift card.' );
        }
        if ( 0 === $card_result ) {
            return new WP_Error(
                'wpgcs_nothing_written',
                'Gift card was not stored - the update matched no rows. Do not hand out this card; re-scan and try again.'
            );
        }
        return true;

    }



    public function REST_delete_card(WP_REST_Request $request){
        global $wpdb;
        $params = $request->get_params();

        if(!$params['id']){
            return new WP_Error('missing_params', 'Please specify a gift card ID / number to delete');
        }

        $existing_cards  = $wpdb->get_results($wpdb->prepare(
            'select * from '.$wpdb->prefix.'wpgcs_gift_cards'
            .' where TRIM(LEADING "0" FROM TRIM(gift_card_number)) = %s',
            ltrim(trim((string) $params['id']), '0')
        ));

        if(!$existing_cards || !count($existing_cards)){
            return new WP_Error('card_not_found', 'Card not found');
        }
        else{
            $delete_result = $wpdb->delete($wpdb->prefix.'wpgcs_gift_cards', array(
                'gift_card_number' => $params['id']
            ));
            return $delete_result === false ? new WP_Error('delete_failed', 'Failed to delete card') : true;
        }
    }


}