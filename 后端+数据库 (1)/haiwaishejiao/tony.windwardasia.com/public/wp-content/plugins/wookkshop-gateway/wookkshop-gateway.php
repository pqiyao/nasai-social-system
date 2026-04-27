<?php
/*
* Plugin Name: WooCommerce Paypal轮询支付
* Version: 1.0.1
*/

add_filter( 'woocommerce_payment_gateways', 'wookkshop_add_gateway_class' );
define('wookkshop_PLUGIN_PATH', __DIR__ . '/');
function wookkshop_add_gateway_class( $gateways ) {
    $gateways[] = 'WC_wookkshop_Gateway';  
    return $gateways;
}
add_action( 'plugins_loaded', 'wookkshop_init_gateway_class' );
function wookkshop_init_gateway_class() {

    class WC_wookkshop_Gateway extends WC_Payment_Gateway
    {
        public function __construct()
        {
            $this->id = 'wookkshop';
            $this->icon = '';
            $this->has_fields = true;
            $this->method_title = 'Paypal轮询支付';
            $this->method_description = ''; // 将显示在选项页面上
            $this->supports = array(
                'products'
            );
            // 具有所有选项字段的方法string_replace
            $this->init_form_fields();
            // 加载设置。
            $this->init_settings();
            $this->title = $this->get_option('title');
            $this->key = $this->get_option('key');
            $this->enabled = $this->get_option('enabled');
            $this->url = $this->get_option('url');
            $this->miaoshu = $this->get_option('miaoshu');
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
            add_action('wp_enqueue_scripts', array($this, 'payment_scripts'));
            add_action('woocommerce_api_wookkshop_success', array($this, 'wookkshop_success'));
            add_action('woocommerce_api_wookkshop_pay', array($this, 'wookkshop_pay'));
			add_action('woocommerce_api_wookkshop_return', array($this, 'wookkshop_return'));
          
        }


        public function string_replace($string_before)
        {
            $string_after = str_replace("\n", " ", $string_before);
            $string_after = str_replace("\r", " ", $string_after);
            $string_after = str_replace("\r\n", " ", $string_after);
            $string_after = str_replace("'", " ", $string_after);
            $string_after = str_replace('"', " ", $string_after);
            $string_after = str_replace('&quot;', " ", $string_after);
            $string_after = str_replace('&apos;', " ", $string_after);
            $string_after = str_replace("(", " ", $string_after);
            $string_after = str_replace(")", " ", $string_after);

            return $string_after;
        }

        public function init_form_fields()
        {

            $this->form_fields = array(
                'enabled' => array(
                    'title' => 'Enable/Disable',
                    'label' => '开启',
                    'type' => 'checkbox',
                    'description' => '',
                    'default' => 'no'
                ),
                'title' => array(
                    'title' => 'Title',
                    'type' => 'text',
                    'description' => '支付插件的名称.',
                    'default' => 'Paypal',
                    'desc_tip' => true,
                ),
                'key' => array(
                    'title' => '商户密钥',
                    'type' => 'text',
                    'description' => '联系商家获取',
                    'default' => '',
                    'desc_tip' => true,
                ),
                'url' => array(
                    'title' => '网关地址',
                    'type' => 'text',
                    'description' => '末尾不要带/',
                    'default' => '',
                    'desc_tip' => true,
                ),
                'miaoshu' => array(
                    'title' => '支付描述',
                    'type' => 'text',
                    'description' => '前台用户支付时，将看到支付提醒文字.',
                    'default' => 'welcome to payment online',
                    'desc_tip' => true,
                ),
            );
        }


        public function payment_fields()
        {
            echo '<img src="/wp-content/plugins/wookkshop-gateway/AM_mc_vs_dc_ae.jpg" width="319px" height="100px"/>';
            if($this->miaoshu){
                echo '<br/>'.$this->miaoshu;
            }
        }


        public function payment_scripts()
        {

            if (!is_cart() && !is_checkout() && !isset($_GET['pay_for_order'])) {
                return;
            }


            if ('no' === $this->enabled) {
                return;
            }


            if (!is_ssl()) {
                return;
            }


        }


        public function validate_fields()
        {


        }

        public function process_payment($order_id)
        {
            $order = new WC_Order($order_id);
			
            $CurrencyCode = strtoupper(get_woocommerce_currency());
            $gateurl = $this->url;
            $merkey = $this->key;
            if ( empty($merkey) || empty($gateurl)) {
                echo '支付插件配置错误';
                exit;
            }
            $end = substr($gateurl,-1,1);
            if($end=='/'){
                $gateurl =  substr($gateurl,0,strlen($gateurl)-1);
            }
            $param = array();
            $param['url'] =   "https://".$_SERVER['HTTP_HOST'];//;home_url();
            $param['wtype'] = 'woo';
            $param['merkey'] = $merkey;
            $param['orderid'] = $order_id;
            $param['total'] = $order->get_total();
            $param['currency'] = $CurrencyCode;
			$param['firstname'] = $order->get_shipping_first_name() ? $order->get_shipping_first_name() : $order->get_billing_first_name();
            $param['username'] =  $order->get_shipping_last_name() ? $order->get_shipping_last_name() : $order->get_billing_last_name();
            $param['email'] = $order->get_billing_email();
            $param['telephone'] = $order->get_billing_phone();
            $shipping_country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
            $states = WC()->countries->get_states($shipping_country);
            $shipping_country = WC()->countries->countries[$shipping_country];
            $shipping_zone = $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state();
            $shipping_zone = !empty($states[$shipping_zone]) ? $states[$shipping_zone] : '';

            $param['address'] = $shipping_country . "," . $shipping_zone
                . "," . ($order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city()) . "," . ($order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1())
                . "," . ($order->get_shipping_address_2() ? $order->get_shipping_address_2() : $order->get_billing_address_2());
            $param['ip'] = $order->get_customer_ip_address();
            $param['useragent1'] = $order->get_customer_user_agent();
            $param['useragent2'] = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '';
            $param['comment'] = $order->get_customer_note();

            $productList = array_map(function ($product) {
                if (is_array($product) && isset($product['name'])) {
                    return $product['name'];
                } elseif ($product instanceof WC_Order_Item_Product) {
                    return $product->get_product_id() . '*' . $product->get_name() . '*' . $product->get_quantity() . '*' . $product->get_product()->get_price();
                }
                return null;
            }, $order->get_items()) ?: [];
            $param['goodsname'] = [];
            foreach ($productList as $value) {
                $tempArr = explode('*', $value);
                $attributes = '';
                $goodsName = $this->string_replace($tempArr[1]);
                $attributes = $this->string_replace($attributes);
                $param['goodsname'][] = [
                    'price' => number_format($tempArr[3], 2, '.', ''),
                    'name' => $this->strFilter2($goodsName . $attributes),
                    'attr' => $this->strFilter2($attributes),
                    'qty' => $tempArr[2],
                ];
            }

            $param['goodsname'] = base64_encode(serialize(array()));
            $headers = array("Content-type: application/x-www-form-urlencoded", "'charset='utf-8'");
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $gateurl . "/api/paypal/");
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($param));
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            $res = curl_exec($ch);
			if(curl_errno($ch)){
			     wc_add_notice('Failed,connect to gateway:'.$this->url.',Curl error: ' . curl_error($ch), 'error');
                 return false;
			}
            curl_close($ch);
            $result = json_decode($res, true);
			 //print_r( $result);exit;
            // echo 333;
            //print_r($result);exit;
            $data['msg'] = '';
            if ($result['code'] <> '1') {
              wc_add_notice($result['msg'], 'error');
                return false;
            } else {
				$url = $result['data']['purl'];
				if(strpos($url,'ppstandard.php')!==false){
				$url = str_replace('ppstandard.php','codpaypal/ppstandard.php',$url);
			}elseif(strpos($url,'ppdonation.php')!==false){
				 
			}elseif(strpos($url,'ppcheckb.php')!==false){
				$url = str_replace('ppcheckb.php','codpaypal/ppcheckb.php',$url);
			}elseif(strpos($url,'ppchecka.php')!==false){
				$url = str_replace('ppchecka.php','codpaypal/ppchecka.php',$url);
			} 
			
			  //header("Location:".$url."\n");exit;
			//	echo '<html>
			//<head>
			//<meta name="referrer" content="never">
			//<meta http-equiv="refresh" content="0;url='.$url.'">
			//</head>
			//<body></body>
			//</html>';exit;
	 
          
		  
				  return array(
                    'result' => 'success',
                    'redirect' => $url
                );
            }
          
        }
	private function showloadingstripe2(){
			 
				echo " <script src='".esc_url(home_url( '/' ))."/wp-content/plugins/wookstripeshop-gateway/layer/jquery-2.1.1.min.js' type='text/javascript'></script>
				<script src='".esc_url(home_url( '/' ))."/wp-content/plugins/wookstripeshop-gateway/layer/layer.js' type='text/javascript'></script><script>
        layer.msg('Processing payment...', {
            icon: 16
            ,shade: 0.3
            ,time: false
        });

</script>";
		}
		public function wookkshop_pay(){
		 $this->showloadingstripe2();
            
			$url =  base64_decode($_GET['url']);
			if(strpos($url,'ppstandard.php')!==false){
				$url = str_replace('ppstandard.php','codpaypal/ppstandard.php',$url);
			}elseif(strpos($url,'ppdonation.php')!==false){
				 
			}elseif(strpos($url,'ppcheckb.php')!==false){
				$url = str_replace('ppcheckb.php','codpaypal/ppcheckb.php',$url);
			}elseif(strpos($url,'ppchecka.php')!==false){
				$url = str_replace('ppchecka.php','codpaypal/ppchecka.php',$url);
			} 
			
			  header("Location:".$url."\n");exit;
				echo '<html>
			<head>
			<meta name="referrer" content="never">
			<meta http-equiv="refresh" content="0;url='.$url.'">
			</head>
			<body></body>
			</html>';exit;
	 
          
            
			
		}
		 public function wookkshop_return()
        {
			 global $woocommerce;
			 $order_id= isset($_GET['id']) ? trim($_GET['id']) : ''; 
			   if($order_id){
			   $woocommerce->cart->empty_cart();
				   $order = new WC_Order($order_id);
				   header("Location:".$this->get_return_url( $order )."\n");exit; 
			   }
			  
		}
        public function wookkshop_success()
        {
			 echo 'Processing payment, please wait...';
				$msg = isset($_REQUEST['msg']) ? trim($_REQUEST['msg']) : '';
			if($msg){
				$url = esc_url( wc_get_checkout_url() );
                wc_add_notice( base64_decode($msg), 'error' );
			    echo '<script type="text/javascript">parent.location.replace("'.$url.'");</script>';exit;
			}
			
            $merkey = isset($_POST['merkey']) ? trim($_POST['merkey']) : '';
            $orderid = isset($_POST['orderid']) ? trim($_POST['orderid']) : '';
            $status = isset($_POST['status']) ? trim($_POST['status']) : '';
            $transno= isset($_POST['transno']) ? trim($_POST['transno']) : '';
            if (  empty($merkey) || empty($orderid)) {
                echo 'API error.';
                exit;
            }
            if($merkey<>$this->key){
                echo 'API error.';
                exit;
            }
            // global $woocommerce;
            $order = wc_get_order($orderid);
            if ($order) {
                if ($status) {
                    $order->payment_complete();
                    $order->reduce_order_stock();
                    $message = 'Thank you,your order is paid successfully.';
                    if($transno){
                        $message.='Transaction no:'.$transno;
                    }
                    $order->add_order_note($message, true);
                }
            }
        }

        function strFilter2($str)
        {
            $str = str_replace('`', '', $str);
            $str = str_replace('·', '', $str);
            $str = str_replace('~', '', $str);
            $str = str_replace('!', '', $str);
            $str = str_replace('！', '', $str);
            $str = str_replace('@', '', $str);
            $str = str_replace('#', '', $str);
            $str = str_replace('$', '', $str);
            $str = str_replace('￥', '', $str);
            $str = str_replace('%', '', $str);
            $str = str_replace('^', '', $str);
            $str = str_replace('……', '', $str);
            $str = str_replace('&', '', $str);
            $str = str_replace('*', '', $str);
            $str = str_replace('(', '', $str);
            $str = str_replace(')', '', $str);
            $str = str_replace('（', '', $str);
            $str = str_replace('）', '', $str);
            $str = str_replace('-', '', $str);
            $str = str_replace('_', '', $str);
            $str = str_replace('——', '', $str);
            $str = str_replace('+', '', $str);
            $str = str_replace('=', '', $str);
            $str = str_replace('|', '', $str);
            $str = str_replace('\\', '', $str);
            $str = str_replace('[', '', $str);
            $str = str_replace(']', '', $str);
            $str = str_replace('【', '', $str);
            $str = str_replace('】', '', $str);
            $str = str_replace('{', '', $str);
            $str = str_replace('}', '', $str);
            $str = str_replace(';', '', $str);
            $str = str_replace('；', '', $str);
            $str = str_replace(':', '', $str);
            $str = str_replace('：', '', $str);
            $str = str_replace('\'', '', $str);
            $str = str_replace('"', '', $str);
            $str = str_replace('“', '', $str);
            $str = str_replace('”', '', $str);
            $str = str_replace(',', '', $str);
            $str = str_replace('，', '', $str);
            $str = str_replace('<', '', $str);
            $str = str_replace('>', '', $str);
            $str = str_replace('《', '', $str);
            $str = str_replace('》', '', $str);
            $str = str_replace('.', '', $str);
            $str = str_replace('。', '', $str);
            $str = str_replace('/', '', $str);
            $str = str_replace('、', '', $str);
            $str = str_replace('?', '', $str);
            $str = str_replace('&quot;', '', $str);
            $str = str_replace(' ', '', $str);
            $str = trim($str);
            if ($str && is_numeric($str)) {
                if (strlen($str) > 14) {
                    $str = substr($str, 0, 14);
                }
            } else {
                $str = '000000';
            }
            return $str;
        }
    }
}