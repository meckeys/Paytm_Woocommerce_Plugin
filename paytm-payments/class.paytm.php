<?php
if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}
/**
 * Gateway class
 */
class WC_Paytm extends WC_Payment_Gateway
{

    protected $msg = array();
    /**
     * Contruction function
     */
    public function __construct() 
    {
        // Go wild in here
        $this->id= PaytmConstants::ID;
        $this->method_title= PaytmConstants::METHOD_TITLE;
        $this->method_description= PaytmConstants::METHOD_DESCRIPTION;
        $getPaytmSetting = get_option('woocommerce_paytm_settings');
        $invertLogo = isset($getPaytmSetting['invertLogo'])?$getPaytmSetting['invertLogo']:"0";
        if ($invertLogo == 1) {
            $this->icon= esc_url("https://staticpg.paytmpayments.com/pg_plugins_logo/paytm_logo_invert.svg");
        }
        else {
            $this->icon= esc_url("https://staticpg.paytmpayments.com/pg_plugins_logo/paytm_logo_paymodes.svg");
        }
        $this->has_fields= false;
        $this->supports = array( 'products', 'refunds' );

        $this->init_form_fields();
        $this->init_settings();

        if ( is_array( $this->settings ) && ! array_key_exists( 'enabled', $this->settings ) ) {
            $this->settings['enabled'] = 'yes';
            $this->enabled             = 'yes';
        }

        $this->title= PaytmConstants::TITLE;
        $this->description= $this->getSetting('description');

        $this->msg = array('message' => '', 'class' => '');
        
        $this->initHooks();
    }

    /**
     * InitHooks function
    */
    private function initHooks()
    {
        add_action('init', array(&$this, 'check_paytm_response'));
        //update for woocommerce >2.0
        add_action('woocommerce_api_' . strtolower(get_class($this)), array($this, 'check_paytm_response'));
        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=') ) {
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array( &$this, 'process_admin_options' ) );
        } else {
                add_action('woocommerce_update_options_payment_gateways', array( &$this, 'process_admin_options' ) );
        }
        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
        
        
    }


    private function getSetting($key)
    {
        return $this->settings[$key];
    }

    private function getCallbackUrl()
    {
        if (!empty(PaytmConstants::CUSTOM_CALLBACK_URL)) {
            return PaytmConstants::CUSTOM_CALLBACK_URL;
        } else {
            $checkout_page_id = get_option('woocommerce_checkout_page_id');
            $checkout_page_id = (int) $checkout_page_id > 0 ? $checkout_page_id : 7;
            return get_site_url() . '/?page_id='.$checkout_page_id.'&wc-api=WC_Paytm';
        }
    }

    public function init_form_fields() 
    {

        /* Code to Handle Website Name Data Start */
        $isWebsiteAdded= get_option('isWebsiteAdded');
        $getPaytmSetting = get_option('woocommerce_paytm_settings');
        $website = isset($getPaytmSetting['website'])?$getPaytmSetting['website']:"";
        $websiteOption=array('WEBSTAGING'=>'WEBSTAGING','DEFAULT'=>'DEFAULT');

        if ($isWebsiteAdded=="") {
            // Old plugin Data, Need to handle previous Website Name
            add_option("isWebsiteAdded", "yes");
            if (!in_array($website, $websiteOption) and $website!="") {
                $websiteOption[$website]=$website; 
            }
            $websiteOption['OTHERS'] = 'OTHERS' ;
            add_option('websiteOption', json_encode($websiteOption));
        }
        $websiteOptionFromDB = json_decode(get_option('websiteOption'), true);
        /* else
        {
        // New Plugin added Nothing to handle
        } */
        /* Code to Handle Website Name Data Start */

        $checkout_page_id = get_option('woocommerce_checkout_page_id');
        $checkout_page_id = (int) $checkout_page_id > 0 ? $checkout_page_id : 7;
        $webhookUrl = esc_url(get_site_url() . '/?wc-api=WC_Paytm&webhook=yes');
        $paytmDashboardLink = esc_url("https://dashboard.paytmpayments.com/next/apikeys");
        $paytmPaymentStatusLink = esc_url("https://developer.paytm.com/docs/payment-status/");
        $paytmContactLink = esc_url("https://business.paytm.com/contact-us#developer");
        $this->form_fields = array(
            /*'title' => array(
                'title'         => __('Title', $this->id),
                'type'          => 'text',
                'description'   => __('This controls the title which the user sees during checkout.', $this->id),
                'default'       => __(PaytmConstants::TITLE, $this->id),
            ),*/
            'description' => array(
                'title'         => __('Description', $this->id),
                'type'          => 'textarea',
                'description'   => __('This controls the description which the user sees during checkout.', $this->id),
                'default'       => __(PaytmConstants::DESCRIPTION, $this->id)
            ),
            'environment' => array(
                'title'         => __('Environment', 'paytm-payments'),
                'type'          => 'select',
                'custom_attributes' => array( 'required' => 'required' ),
                'options'       => array("0" => "Test/Staging", "1" => "Production"),
                'description'   => __('Select "Test/Staging" to setup test transactions & "Production" once you are ready to go live', $this->id),
                'default'       => '0'
            ),
            'merchant_id'=> array(
                'title'         => __('Test/Production MID', 'paytm-payments'),
                'type'          => 'text',
                'custom_attributes' => array( 'required' => 'required' ),
                'description'   => __('Based on the selected Environment Mode, copy the relevant Merchant ID for test or production environment available on <a href="'.$paytmDashboardLink.'" target="_blank">Paytm dashboard</a>.', $this->id),
            ),
            'merchant_key' => array(
                'title'         => __('Test/Production Secret Key', 'paytm-payments'),
                'type'          => 'text',
                'custom_attributes' => array( 'required' => 'required' ),
                'description'   => __('Based on the selected Environment Mode, copy the Merchant Key for test or production environment available on <a href="'.$paytmDashboardLink.'" target="_blank">Paytm dashboard</a>.', $this->id),
            ),
            /*'website' => array(
                 'title'         => __('Website Name', 'paytm-payments'),
                 'type'          => 'text',
                 'custom_attributes' => array( 'required' => 'required' ),
                 'description'   => __('Enter "WEBSTAGING" for test/integration environment & "DEFAULT" for production environment.', $this->id),
             ),*/
            'website' => array(
                'title'         => __('Website (Provided by Paytm)', 'paytm-payments'),
                'type'          => 'select',
                'custom_attributes' => array( 'required' => 'required' ),
                'options'       => $websiteOptionFromDB,
                'description'   => __('Enter "WEBSTAGING" for test/staging environment & "DEFAULT" for production environment.', $this->id),
                'default'       => 'WEBSTAGING'
            ),
            'otherWebsiteName' => array(
                'title'         => __('Other Website Name', 'paytm-payments'),
                'type'          => 'text',
                //'custom_attributes' => array('placeholder' => __( 'Webiste Name', 'woocommerce' ),),
                'description'   => __("<span class='otherWebsiteName-error-message' style='color:red'></span>", $this->id),
            ),
             'iswebhook' => array(
                'title' => __('Enable Webhook', $this->id),
                'type' => 'checkbox',
                'description' =>  "<span class='webhookTrigger'></span><span style='color:#00b9f5' class='webhook-url'>$webhookUrl</span><br/><br/>To know more about Webhooks please click  <a href='".$paytmPaymentStatusLink."' target='_blank'>here </a><br/><br/><span class='webhook-message'></span>" ,
                'label' => __('Please check this box to enable Paytm Webhook with the URL listed below.', $this->id),
                'default' => 'no'
            ),
            'emiSubvention' => array(
                'title'         => __('Enable EMI Subvention', 'paytm-payments'),
                'type'          => 'select',
                'custom_attributes' => array( 'required' => 'required' ),
                'options'       => array("0" => "No", "1" => "Yes"),
                'default'       => '0',
                'description' => 'Get your EMI Subvention plans configured at <a href="'.$paytmContactLink.'" target="_blank">Paytm</a> & then Select "Yes" to offer EMI Subvention to your customers.'
            ),
            'bankOffer' => array(
                'title'         => __('Enable Bank Offers', 'paytm-payments'),
                'type'          => 'select',
                'custom_attributes' => array( 'required' => 'required' ),
                'options'       => array("0" => "No", "1" => "Yes"),
                'default'       => '0',
                'description'=> 'Get your Bank Offer plans configured at <a href="'.$paytmContactLink.'" target="_blank">Paytm</a> & then Select "Yes" to provide Bank Offer to your customers.'
            ),
            'dcEmi' => array(
                'title'         => __('Enable DC EMI', 'paytm-payments'),
                'type'          => 'select',
                'custom_attributes' => array( 'required' => 'required' ),
                'options'       => array("0" => "No", "1" => "Yes"),
                'description'   => __('*For DC EMI Mobile Number Field is Mandatory.', $this->id),
                'default'       => '0',
                'description' => 'Get DC EMI enabled for your MID and then select "Yes" to offer DC EMI to your customer. Customer mobile number is mandatory for DC EMI.'
            ),
            'invertLogo' => array(
                'title'         => __('Enable Invert Logo', 'paytm-payments'),
                'type'          => 'select',
                'options'       => array("0" => "No", "1" => "Yes"),
                'default'       => '0',
                'description' => 'Paytm PG logo colour can be changed on your WooCommerce Checkout Page.'
            ),
            'enabled'           => array(
                'title'             => __('Enable/Disable', $this->id),
                'type'          => 'checkbox',
                'label'         => __('Enable Paytm Payments.', $this->id),
                'default'       => 'yes'
            ),
            
        );
    }


    /**
     * Admin Panel Options
     * - Options for bits like 'title'
     **/
    public function admin_options()
    {
        //Echoing HTML safely start
        $default_attribs = array(
            'id' => array(),
            'class' => array(),
            'title' => array(),
            'style' => array(),
            'data' => array(),
            'data-mce-id' => array(),
            'data-mce-style' => array(),
            'data-mce-bogus' => array(),
        );
        $allowed_tags = array(
            'div'           => $default_attribs,
            'span'          => $default_attribs,
            'p'             => $default_attribs,
            'a'             => array_merge(
                $default_attribs, array(
                'href' => array(),
                'target' => array('_blank', '_top'),)
            ),
            'u'             =>  $default_attribs,
            'i'             =>  $default_attribs,
            'q'             =>  $default_attribs,
            'b'             =>  $default_attribs,
            'ul'            => $default_attribs,
            'ol'            => $default_attribs,
            'li'            => $default_attribs,
            'br'            => $default_attribs,
            'hr'            => $default_attribs,
            'strong'        => $default_attribs,
            'blockquote'    => $default_attribs,
            'del'           => $default_attribs,
            'strike'        => $default_attribs,
            'em'            => $default_attribs,
            'code'          => $default_attribs,
            'h1'            => $default_attribs,
            'h2'            => $default_attribs,
            'h3'            => $default_attribs,
            'h4'            => $default_attribs,
            'h5'            => $default_attribs,
            'h6'            => $default_attribs,
            'table'         => $default_attribs      
        );
        //Echoing HTML safely end

        echo wp_kses('<h3>'.__('Paytm Payment Gateway', $this->id).'</h3>', $allowed_tags);
        echo wp_kses('<p>'.__('Online payment solutions for all your transactions by Paytm', $this->id).'</p>', $allowed_tags);

        // Check cUrl is enabled or not
        $curl_version = PaytmHelper::getcURLversion();

        if (empty($curl_version)) {
            echo wp_kses('<div class="paytm_response error-box">'. PaytmConstants::ERROR_CURL_DISABLED .'</div>', $allowed_tags);
        }

        // Transaction URL is not working properly or not able to communicate with paytm
        if (!empty(PaytmHelper::getPaytmURL(PaytmConstants::ORDER_STATUS_URL, $this->getSetting('environment')))) {
            //wp_remote_get($url, array('sslverify' => FALSE));

            $response = (array)wp_remote_get(PaytmHelper::getPaytmURL(PaytmConstants::ORDER_STATUS_URL, $this->getSetting('environment')));
            if (!empty($response['errors'])) {
                echo wp_kses('<div class="paytm_response error-box">'. PaytmConstants::ERROR_CURL_WARNING .'</div>', $allowed_tags);
            }
        }

        echo wp_kses('<table class="form-table">', $allowed_tags);
            $this->generate_settings_html();
        echo wp_kses('</table>', $allowed_tags);
    
        $last_updated = date("d F Y", strtotime(PaytmConstants::LAST_UPDATED)) .' - '.PaytmConstants::PLUGIN_VERSION;

        $footer_text = '<div style="text-align: center;"><hr/>';
        $footer_text .= '<strong>'.__('PHP Version', 'paytm-payments').'</strong> '. PHP_VERSION . ' | ';
        $footer_text .= '<strong>'.__('cURL Version', 'paytm-payments').'</strong> '. $curl_version . ' | ';
        $footer_text .= '<strong>'.__('Wordpress Version', 'paytm-payments').'</strong> '. get_bloginfo('version') . ' | ';
        $footer_text .= '<strong>'.__('WooCommerce Version', 'paytm-payments').'</strong> '. WOOCOMMERCE_VERSION . ' | ';
        $footer_text .= '<strong>'.__('Last Updated', 'paytm-payments').'</strong> '. $last_updated. ' | ';
        $footer_text .= '<a href="'.esc_url(PaytmConstants::PLUGIN_DOC_URL).'" target="_blank">Developer Docs</a>';

        $footer_text .= '</div>';

        echo wp_kses($footer_text, $allowed_tags);
        
    }

    /**
     *  There are no payment fields for paytm, but we want to show the description if set.
    **/
    public function payment_fields()
    {
        if($this->description) echo esc_html(wptexturize(esc_html($this->description)));
    }


    /**
     * Receipt Page
    **/
    public function receipt_page($order) 
    {
        
        echo $this->generate_paytm_form($order);
    }
    public function getOrderInfo($order)
    {
        if (version_compare(WOOCOMMERCE_VERSION, '2.7.2', '>=')) {
            $data = array(
                'name'=> $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'email'=> $order->get_billing_email(),
                'contact'=> $order->get_billing_phone(),
                'amount'=> $order->get_total(),
            );
        } else {
            $data = array(
                'name'=> $order->billing_first_name . ' ' . $order->billing_last_name,
                'email'=> $order->billing_email,
                'contact'=> $order->billing_phone,
                'amount'=> $order->order_total,
            );
        }

        return $data;
    }
    /* 
     * Get the transaction token
    */
    public function blinkCheckoutSend($paramData = array())
    {
        $data=array();
        if (!empty($paramData['amount']) && (int)$paramData['amount'] > 0) {
            if ($this->getSetting('otherWebsiteName') == "") {
                $website = $this->getSetting('website');
            } else {
                $website = $this->getSetting('otherWebsiteName');
            }
            /* body parameters */
            $paytmParams["body"] = array(
                "requestType" => "Payment",
                "mid" => $this->getSetting('merchant_id'),
                "websiteName" => $website,
                "orderId" => $paramData['order_id'],
                "callbackUrl" => $this->getCallbackUrl(),
                "txnAmount" => array(
                    "value" => $paramData['amount'],
                    "currency" => "INR",
                ),
                "userInfo" => array(
                    "custId" => $paramData['cust_id'],
                ),
            );
            // for bank offers
            if ($this->getSetting('bankOffer') ==1) {
                $paytmParams["body"]["simplifiedPaymentOffers"]["applyAvailablePromo"]= true;
            }
            // for emi subvention
            if ($this->getSetting('emiSubvention') ==1) {
                $paytmParams["body"]["simplifiedSubvention"]["customerId"]= $paramData['cust_id'];
                $paytmParams["body"]["simplifiedSubvention"]["subventionAmount"]= $paramData['amount'];
                $paytmParams["body"]["simplifiedSubvention"]["selectPlanOnCashierPage"]= true;
                //$paytmParams["body"]["simplifiedSubvention"]["offerDetails"]["offerId"]= 1;
            }
            // for DC EMI
            if ($this->getSetting('dcEmi') ==1) {
                $paytmParams["body"]["userInfo"]["mobile"]= $paramData['cust_mob_no'];
                
            }
            if ( isset( $this->settings['iswebhook'] ) && 'yes' === $this->settings['iswebhook'] ) {
                $paytmParams["body"]["peonUrl"] = esc_url_raw( get_site_url() . '/?wc-api=WC_Paytm&webhook=yes' );
            }
            $checksum = PaytmChecksum::generateSignature(json_encode($paytmParams["body"], JSON_UNESCAPED_SLASHES), $this->getSetting('merchant_key')); 

            $paytmParams["head"] = array(
                "signature" => $checksum
            );

            /* prepare JSON string for request */
            $post_data = json_encode($paytmParams, JSON_UNESCAPED_SLASHES);
            $url = PaytmHelper::getPaytmURL(PaytmConstants::INITIATE_TRANSACTION_URL, $this->getSetting('environment')) . '?mid='.$paytmParams["body"]["mid"].'&orderId='.$paytmParams["body"]["orderId"];

            $res= PaytmHelper::executecUrl($url, $paytmParams);

            if (!empty($res['body']['resultInfo']['resultStatus']) && $res['body']['resultInfo']['resultStatus'] == 'S') {
                $data['txnToken']= $res['body']['txnToken'];
            } else {
                $data['txnToken']="";
            }
            /* $txntoken = json_encode($res); */
        }
        return $data;
    }
    /**
     * Generate paytm button link
    **/
    public function generate_paytm_form($order_id) 
    {
        global $woocommerce;
        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=') ) {
            $order = new WC_Order($order_id);
        } else {
            $order = new woocommerce_order($order_id);
        }

        $order_id = PaytmHelper::getPaytmOrderId($order_id);
        PaytmReconciliation::rememberAttempt($order, $order_id);

        $getOrderInfo = $this->getOrderInfo($order);

        if (!empty($getOrderInfo['email'])) {
            $cust_id = $email = $getOrderInfo['email'];
        } else {
            $cust_id = "CUST_".$order_id;
        }
        //get mobile no if there for DC_EMI
        if (isset($getOrderInfo['contact']) && !empty($getOrderInfo['contact'])) {
            $cust_mob_no = $getOrderInfo['contact'];
        } else {
            $cust_mob_no = "";
        }
        $settings = get_option("woocommerce_paytm_settings");
        $checkout_url= str_replace('MID', $settings['merchant_id'], PaytmHelper::getPaytmURL(PaytmConstants::CHECKOUT_JS_URL, $settings['environment']));
        //echo '';

        $wait_msg='<script type="application/javascript" crossorigin="anonymous" src="'.$checkout_url.'" onload="invokeBlinkCheckoutPopup();"></script><div id="paytm-pg-spinner" class="paytm-woopg-loader"><div class="bounce1"></div><div class="bounce2"></div><div class="bounce3"></div><div class="bounce4"></div><div class="bounce5"></div><p class="loading-paytm">Loading Paytm</p></div><div class="paytm-overlay paytm-woopg-loader"></div><div class="paytm-action-btn"><a href="" class="refresh-payment re-invoke">Pay Now</a><a href="'.wc_get_checkout_url().'" class="refresh-payment">Cancel</a></div>';
        $paramData = array('amount' => $getOrderInfo['amount'], 'order_id' => $order_id, 'cust_id' => $cust_id,'cust_mob_no' => $cust_mob_no);
        $data= $this->blinkCheckoutSend($paramData);
        return '<div class="pg-paytm-checkout"><script type="text/javascript">
			function invokeBlinkCheckoutPopup(){
				console.log("method called");
				var config = {
					"root": "",
					"flow": "DEFAULT",
					"data": {
					  "orderId": "'.$order_id.'", 
					  "token": "'.$data['txnToken'].'", 
					  "tokenType": "TXN_TOKEN",
					  "amount": "'.$getOrderInfo['amount'].'"
					},
					"integration": {
						"platform": "Woocommerce",
						"version": "'.WOOCOMMERCE_VERSION.'|'.PaytmConstants::PLUGIN_VERSION.'"
					},
					"handler": {
					  "notifyMerchant": function(eventName,data){
						console.log("notifyMerchant handler function called");
						if(eventName=="APP_CLOSED")
						{
							jQuery(".loading-paytm").hide();
							jQuery(".paytm-woopg-loader").hide();
							jQuery(".paytm-overlay").hide();
							jQuery(".refresh-payment").show();
                            if(jQuery(".pg-paytm-checkout").length>1){
                            jQuery(".pg-paytm-checkout:nth-of-type(2)").remove();
                            }
                            jQuery(".paytm-action-btn").show();
						}
					  } 
					}
				  };
				  if(window.Paytm && window.Paytm.CheckoutJS){
					  window.Paytm.CheckoutJS.onLoad(function excecuteAfterCompleteLoad() {
						  window.Paytm.CheckoutJS.init(config).then(function onSuccess() {
							   window.Paytm.CheckoutJS.invoke(); 
						  }).catch(function onError(error){
							  console.log("error => ",error);
						  });
					  });
				  } 
			}
			jQuery(document).ready(function(){ jQuery(".re-invoke").on("click",function(){ window.Paytm.CheckoutJS.invoke();  return false; }); });
			</script>'.$wait_msg.'</div>
			'; 

    }


    /**
     * Process the payment and return the result
    **/
    public function process_payment($order_id)
    {
        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=') ) {
            $order = new WC_Order($order_id);
        } else {
            $order = new woocommerce_order($order_id);
        }

        if (version_compare(WOOCOMMERCE_VERSION, '3.0.0', '>=')) {
            $order_key = $order->get_order_key();
        } else {
            $order_key = $order->order_key;
        }

        if (version_compare(WOOCOMMERCE_VERSION, '2.1', '>=')) {
            return array(
                'result' => 'success',
                'redirect' => add_query_arg('key', $order_key, $order->get_checkout_payment_url(true))
            );
        } else if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            return array(
                'result' => 'success',
                'redirect' => add_query_arg(
                    'order', $order->get_id(), add_query_arg('key', $order_key, $order->get_checkout_payment_url(true))
                )
            );
        } else {
            return array(
                'result' => 'success',
                'redirect' => add_query_arg(
                    'order', $order->get_id(), add_query_arg('key', $order_key, get_permalink(get_option('woocommerce_pay_page_id')))
                )
            );
        }
    }

    /**
     * Process a full or partial refund from the WooCommerce order screen.
     *
     * Paytm accepts the refund request asynchronously. A successful response
     * here means Paytm accepted the request for processing; the refund status
     * and reference are retained on the order for audit/reconciliation.
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || PaytmConstants::ID !== $order->get_payment_method()) {
            return new WP_Error('paytm_refund_order', __('Refund failed: invalid Paytm order.', 'woocommerce'));
        }

        $amount = (float) $amount;
        $remaining = (float) $order->get_total() - (float) $order->get_total_refunded();
        if ($amount <= 0 || $amount > ($remaining + 0.0001)) {
            return new WP_Error('paytm_refund_amount', __('Refund failed: the refund amount is invalid or exceeds the remaining refundable amount.', 'woocommerce'));
        }

        $settings     = get_option('woocommerce_paytm_settings', array());
        $merchant_id  = isset($settings['merchant_id']) ? trim((string) $settings['merchant_id']) : '';
        $merchant_key = isset($settings['merchant_key']) ? trim((string) $settings['merchant_key']) : '';
        if ('' === $merchant_id || '' === $merchant_key) {
            return new WP_Error('paytm_refund_config', __('Refund failed: Paytm is not configured.', 'woocommerce'));
        }

        $saved_data = function_exists('getPaytmOrderData') ? getPaytmOrderData($order_id) : array();
        $saved_response = array();
        if (is_array($saved_data) && !empty($saved_data['paytm_response'])) {
            $decoded_response = json_decode(stripslashes($saved_data['paytm_response']), true);
            if (is_array($decoded_response)) {
                $saved_response = $decoded_response;
            }
        }

        $attempts       = PaytmReconciliation::attempts($order, 5);
        $paytm_order_id = !empty($saved_response['ORDERID'])
            ? sanitize_text_field($saved_response['ORDERID'])
            : (!empty($attempts[0]) ? sanitize_text_field($attempts[0]) : '');
        $transaction_id = trim((string) $order->get_transaction_id());
        if ('' === $transaction_id && !empty($saved_response['TXNID'])) {
            $transaction_id = sanitize_text_field($saved_response['TXNID']);
        }
        if ('' === $transaction_id) {
            return new WP_Error('paytm_refund_transaction', __('Refund failed: no Paytm transaction ID is attached to this order.', 'woocommerce'));
        }
        if ('' === $paytm_order_id) {
            return new WP_Error('paytm_refund_order_id', __('Refund failed: no Paytm order ID was found for this order.', 'woocommerce'));
        }

        $paytm_mid = !empty($saved_response['MID'])
            ? sanitize_text_field($saved_response['MID'])
            : $merchant_id;

        // Paytm rejects a repeated refId, so keep it unique for every WooCommerce refund request.
        $ref_id = 'WCREFUND_' . absint($order_id) . '_' . time() . '_' . wp_rand(1000, 9999);
        $body = array(
            'mid'          => $paytm_mid,
            'orderId'      => $paytm_order_id,
            'refId'        => $ref_id,
            'txnId'        => $transaction_id,
            'txnType'      => 'REFUND',
            'refundAmount' => number_format($amount, 2, '.', ''),
        );
        $request = array(
            'body' => $body,
            'head' => array(
                'signature' => PaytmChecksum::generateSignature(
                    wp_json_encode($body, JSON_UNESCAPED_SLASHES),
                    $merchant_key
                ),
            ),
        );

        $response = wp_remote_post(
            PaytmHelper::getPaytmURL('refund/api/v1/async/refund', isset($settings['environment']) ? $settings['environment'] : 0),
            array(
                'headers'   => array('Content-Type' => 'application/json'),
                'body'      => wp_json_encode($request, JSON_UNESCAPED_SLASHES),
                'timeout'   => PaytmConstants::TIMEOUT,
                'sslverify' => true,
            )
        );
        if (is_wp_error($response)) {
            return new WP_Error('paytm_refund_request', $response->get_error_message());
        }

        $response_body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($response_body)) {
            return new WP_Error('paytm_refund_response', __('Refund failed: Paytm returned an invalid response.', 'woocommerce'));
        }

        $result_info = isset($response_body['body']['resultInfo']) && is_array($response_body['body']['resultInfo'])
            ? $response_body['body']['resultInfo']
            : array();
        $status    = isset($result_info['resultStatus']) ? (string) $result_info['resultStatus'] : '';
        $code      = isset($result_info['resultCode']) ? (string) $result_info['resultCode'] : '';
        $message   = isset($result_info['resultMsg']) ? (string) $result_info['resultMsg'] : '';
        $refund_id = isset($response_body['body']['refundId']) ? sanitize_text_field($response_body['body']['refundId']) : '';

        $order->update_meta_data('_paytm_last_refund_ref_id', $ref_id);
        $order->update_meta_data('_paytm_last_refund_response', wp_json_encode($response_body));
        $order->save();

        $accepted = ('10' === $code && 'TXN_SUCCESS' === $status)
            || ('601' === $code && 'PENDING' === $status);
        if (!$accepted) {
            $error = $message ? $message : __('Paytm rejected the refund request.', 'woocommerce');
            return new WP_Error('paytm_refund_rejected', $error);
        }

        $note = sprintf('Paytm refund request accepted (%s) for %s. Ref ID: %s', $status, number_format($amount, 2, '.', ''), $ref_id);
        if ($refund_id) {
            $note .= '. Paytm Refund ID: ' . $refund_id;
        }
        $order->add_order_note($note);
        return true;
    }

    /**
     * Check for valid paytm server callback // response processing //
     * Hardened for CVE-2026-81740 (unauthenticated order status manipulation).
    **/
    public function check_paytm_response()
    {
        global $woocommerce;

        if (empty($_POST['STATUS'])) {
            return;
        }

        $is_webhook   = isset($_GET['webhook']) && 'yes' === sanitize_text_field(wp_unslash($_GET['webhook']));
        $merchant_key = trim((string) $this->getSetting('merchant_key'));
        $merchant_id  = trim((string) $this->getSetting('merchant_id'));

        // Reject unconfigured gateway (empty key allows forged checksums).
        if ($merchant_key === '' || $merchant_id === '') {
            status_header(403);
            exit('Paytm is not configured.');
        }

        $payload = wp_unslash($_POST);
        $post_checksum = !empty($payload['CHECKSUMHASH']) ? sanitize_text_field($payload['CHECKSUMHASH']) : '';
        unset($payload['CHECKSUMHASH']);

        if ($post_checksum === '') {
            status_header(400);
            exit('Missing checksum.');
        }

        $order = null;
        $isValidChecksum = false;
        try {
            $isValidChecksum = PaytmChecksum::verifySignature($payload, $merchant_key, $post_checksum);
        } catch (Exception $e) {
            $isValidChecksum = false;
        }

        if ($isValidChecksum !== true) {
            status_header(403);
            exit('Checksum mismatch.');
        }

        $paytm_order_id = !empty($payload['ORDERID']) ? sanitize_text_field($payload['ORDERID']) : '';
        $order_id       = $paytm_order_id ? absint(PaytmHelper::getOrderId($paytm_order_id)) : 0;
        $order          = $order_id ? wc_get_order($order_id) : false;

        if (!$order) {
            status_header(404);
            exit('Invalid order.');
        }

        // Only allow Paytm gateway orders.
        if ($order->get_payment_method() !== PaytmConstants::ID && $order->get_payment_method() !== 'paytm') {
            status_header(400);
            exit('Invalid payment method.');
        }

        if (!empty($payload['MID']) && $payload['MID'] !== $merchant_id) {
            status_header(400);
            exit('Invalid Paytm merchant.');
        }

        PaytmReconciliation::rememberAttempt($order, $paytm_order_id);
        $result = PaytmReconciliation::reconcile($order_id, $paytm_order_id, $is_webhook ? 0 : 10);

        if (is_wp_error($result) && PaytmReconciliation::isPermanent($result)) {
            wc_get_logger()->warning(
                sprintf('Paytm order %d: %s', $order_id, $result->get_error_message()),
                array('source' => 'paytm-reconciliation')
            );
        }

        if ($is_webhook) {
            $should_retry = is_wp_error($result) && !PaytmReconciliation::isPermanent($result);
            status_header($should_retry ? 503 : 200);
            exit($should_retry ? 'Payment verification requires retry' : 'Webhook Received');
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            status_header(404);
            exit('Invalid order.');
        }

        if ($order->is_paid() || $order->get_date_paid()) {
            if ($woocommerce && isset($woocommerce->cart) && $woocommerce->cart) {
                $woocommerce->cart->empty_cart();
            }
            wp_safe_redirect($order->get_checkout_order_received_url());
        } elseif (is_wp_error($result) && PaytmReconciliation::isPermanent($result)) {
            wc_add_notice(__('We could not verify this payment. Please contact us with your order number before paying again.'), 'error');
            wp_safe_redirect($order->get_view_order_url());
        } elseif ($order->has_status(array('cancelled', 'refunded'))) {
            wc_add_notice(__('This order is no longer awaiting payment. Please contact us if you believe a payment was taken.'), 'notice');
            wp_safe_redirect($order->get_view_order_url());
        } elseif (!is_wp_error($result) && isset($result['STATUS']) && 'TXN_FAILURE' === $result['STATUS']) {
            wc_add_notice(__('Your payment was not successful. Please retry payment.'), 'error');
            wp_safe_redirect($order->get_checkout_payment_url());
        } else {
            wc_add_notice(__('We could not confirm your payment yet. If money was deducted, please do not pay again and contact us with your order number so we can verify it.'), 'notice');
            wp_safe_redirect($order->get_checkout_order_received_url());
        }
        exit;
    }

    /**
     * Show template while response
     */
    private function setStatusMessage($order, $msg = '', $status = 'failed')
    {
        $this->msg['class']   = 'error';
        $this->msg['message'] = $msg;

        if (!$order instanceof WC_Order) {
            return;
        }

        // Never downgrade a paid order from callback/webhook (CVE-2026-81740).
        if ($order->has_status(array('processing', 'completed'))) {
            $order->add_order_note('Ignored Paytm status update (order already paid): ' . wp_strip_all_tags($msg));
            return;
        }

        $order->update_status($status, wp_strip_all_tags($msg));
    }

    /* private function setMessages(){
		global $woocommerce;
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $msg['message'], $msg['class'] );
		} else {
			if( 'success' == $msg['class'] ) {
				$woocommerce->add_message( $msg['message']);
			}else{
				$woocommerce->add_error( $msg['message'] );

			}
			$woocommerce->set_messages();
		}	
	} */

    private function setMessages($message='',$class='')
    {
            global $woocommerce;
        if (function_exists('wc_add_notice') ) {
            wc_add_notice($message, $class);
        } else {
            if ('success' == $class ) {
                $woocommerce->add_message($message);
            } else {
                $woocommerce->add_error($message);
            }
            $woocommerce->set_messages();
        }
    }

    private function redirectUrl($order)
    {
        global $woocommerce;
        // Redirection after paytm payments response.
        if (!empty($order)) {
            if ('success' == $this->msg['class']) {
                $redirect_url = $order->get_checkout_order_received_url();
            } else {
                //$redirect_url = wc_get_checkout_url();
                $redirect_url = $order->get_view_order_url();
            }
        } else {
            $redirect_url = $woocommerce->cart->get_checkout_url();
        }
        return $redirect_url;
    }


    /*
     * End paytm Essential Functions
    **/
}
function paytm_enqueue_script() 
{   
        wp_enqueue_style('paytmadminWoopayment', plugin_dir_url(__FILE__) . 'assets/'.PaytmConstants::PLUGIN_VERSION_FOLDER.'/css/admin/paytm-payments.css', array(), time(), '');    
        wp_enqueue_script('paytm-script', plugin_dir_url(__FILE__) . 'assets/'.PaytmConstants::PLUGIN_VERSION_FOLDER.'/js/admin/paytm-payments.js', array('jquery'), time(), true);
}

if (current_user_can( 'manage_options' ) && isset( $_GET['page'] ) && $_GET['page'] === 'wc-settings' ) {
    add_action('admin_enqueue_scripts', 'paytm_enqueue_script');
}
