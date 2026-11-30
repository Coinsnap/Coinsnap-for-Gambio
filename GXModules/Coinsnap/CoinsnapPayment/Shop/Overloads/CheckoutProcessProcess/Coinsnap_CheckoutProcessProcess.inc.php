<?php


if (file_exists(dirname(__DIR__) . '/../../loader.php')) {
    require_once dirname(__DIR__) . '/../../loader.php';
}
use GXModules\Library\{
    Core\Settings\Struct\Settings,
    Helper\CoinsnapHelper
};

use GXModules\Shop\Classes\Model\CoinsnapTransactionModel;
use Gambio\Core\Application;

if(!defined('COINSNAP_SERVER_URL')){ define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' ); }

//use Coinsnap\Model\{AddressCreate, LineItemCreate, LineItemType, Transaction, TransactionCreate};
//use Coinsnap\Model\TransactionPending;

class Coinsnap_CheckoutProcessProcess extends Coinsnap_CheckoutProcessProcess_parent{

    protected $configuration;
    protected $languageTextManager;
    protected $logger;
    
//  The proceed method is the main method of the class and performs the complete checkout process.
    public function proceed(){//:bool
        
        $this->configuration = MainFactory::create('CoinsnapStorage');
        
        // Other payment methods run Gambio's own checkout only.
        if (strpos($_SESSION['payment'] ?? '', 'coinsnap') === false) {
            return parent::proceed();
	}
		
        // Without this store's webhook the shop is never told about the payment: no order and no invoice are created.
        if (!$this->configuration->webhookConnected($this->getProvider(), (string) $this->getStoreId())) {
            $this->writeLog('Coinsnap: payment not started, the webhook is not connected. Save the module settings to connect it.');
            $this->set_redirect_url(xtc_href_link('checkout_payment.php', 'payment_error=payment_method_not_available', 'SSL'));
            return true;
        }

	$_SESSION['gambio_hub_selection'] = $_SESSION['payment'];
	if ($this->check_redirect()) {
            return true;
	}
                
        $this->_initOrderData();

	// check if tmp order id exists
	//if (!isset($_SESSION['tmp_oID']) || !is_int($_SESSION['tmp_oID'])) {
            $this->save_order();

            $this->save_module_data();
            $this->coo_order_total->apply_credit();
            $this->process_products();
            $this->save_tracking_data();

            // redirect to payment service
            if ($this->tmp_order) {
                $this->coo_payment->payment_action();
            }
	//}
        /*
        if ($this->tmp_order === false) {
            $settings = new Settings();
            $this->coo_payment->after_process();
            //$this->set_redirect_url(xtc_href_link("shop.php", 'do=CoinsnapPayment/PaymentPage', 'SSL'));
            return true;
        }*/
        
        if(isset($_SESSION['invoiceURL'])){
            $this->set_redirect_url($_SESSION['invoiceURL']);
        }
                
        return true;
    }
    
    public function checkAmount($amount, $currency){
        
        $client = new \Coinsnap\Client\Invoice($this->getApiUrl(), $this->getApiKey());
        $store = new \Coinsnap\Client\Store($this->getApiUrl(), $this->getApiKey());
        $checkInvoice = [];

        try {
            if ($this->getProvider() === 'btcpay') {
                try {
                    $storePaymentMethods = $store->getStorePaymentMethods($this->getStoreId());
                    
                    $this->save_log_record('info','Store Payment Methods',$storePaymentMethods);
                    
                    if ($storePaymentMethods['code'] === 200 && !isset($storePaymentMethods['result']['error'])){
                        if (!$storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']) {
                            $errorMessage = 'No payment method is configured on BTCPay server';
                            $checkInvoice = array('result' => false,'error' => $errorMessage);
                        }
                    }
                    else {
                        $errorMessage = 'Error store loading. Wrong or empty Store ID';
                        $checkInvoice = array('result' => false,'error' => $errorMessage);
                    }

                    if( isset($storePaymentMethods['result']['error']) ){
                        $errorMessage = 'Error data handling ('.$storePaymentMethods['result']['error'].')';
                        $checkInvoice = array('result' => false,'error' => $errorMessage);
                    }
                    elseif ($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']) {
                        $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency), 'bitcoin');
                    } elseif ($storePaymentMethods['result']['lightning']) {
                        $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency), 'lightning');
                    }
                } catch (\Throwable $e) {
                    $errorMessage = 'API connection is not established';
                    $checkInvoice = array('result' => false,'error' => $errorMessage);
                }
            } else {
                $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency));
            }
        } catch (\Throwable $e) {
            $errorMessage = 'API connection is not established';
            $checkInvoice = array('result' => false,'error' => $errorMessage);
        }
        return $checkInvoice;
    }
        
    public function getInvoiceUrl($order_id){        
		
        $order = (array)$this->coo_order;
        
        // No thousands separator: "1,234.56" became 1.00 and broke checkout for orders of 1000 or more.
        $amount = number_format((float) $order['info']['total'], 2, '.', '');
        $currency = $order['info']['currency'];
	$buyerName = $order['customer']['firstname'].' '.$order['customer']['lastname'];
	$buyerEmail = $order['customer']['email_address'];
        
        $client = new \Coinsnap\Client\Invoice($this->getApiUrl(), $this->getApiKey());
        $checkInvoice = $this->checkAmount($amount, strtoupper($currency));
        
        if ($checkInvoice['result'] === true) {
            // orderId / orderNumber stay the Gambio order number; the webhook finds the order by invoice ID, not by these.
            $metadata = $this->invoiceMetadata($order, (string) $order_id);
            $metadata['orderNumber'] = $order_id;
            $metadata['customerName'] = $buyerName;
            $metadata['orderId'] = $order_id;
            
            $redirectUrl = xtc_href_link("checkout_success.php");
            
            $redirectAutomatically = ($this->configuration->get('autoredirect') > 0) ? true : false;
            $walletMessage = '';
            
            // Handle currencies non-supported by BTCPay Server, we need to change them BTC and adjust the amount.
            if ($currency !== 'BTC' && $this->getProvider() === 'btcpay') {
                $store = new \Coinsnap\Client\Store($this->getApiUrl(), $this->getApiKey());
                $btcpayCurrencies = $store -> getStoreCurrenciesRates($this->getStoreId(),array($currency));
                $isCurrency = true;
                if(!isset($btcpayCurrencies['result']['error']) && count($btcpayCurrencies['result']['currencies'])>0){
                    if(!isset($btcpayCurrencies['result']['currencies']['BTC_'.$currency])){
                        $isCurrency = false;
                    }
                }
                else {
                    $isCurrency = false;
                }
                    
                // Handle currencies non-supported by BTCPay Server, we need to change them to BTC and adjust the amount.
                if( !$isCurrency ){
                    $currency = 'BTC';
                    $rate = 1/$checkInvoice['rate'];
                    $amountBTC = bcdiv(strval($amount), strval($rate), 8);
                    $amount = (float)$amountBTC;
                }
            }
        
            $camount = ($currency === 'BTC')? \Coinsnap\Util\PreciseNumber::parseFloat((float) $amount,8) : \Coinsnap\Util\PreciseNumber::parseFloat((float) $amount,2);

            try {
                $invoiceData = $client->createInvoice(
                    $this->getStoreId(),
                    $currency,
                    $camount,
                    $order_id,
                    $buyerEmail,
                    $buyerName,
                    $redirectUrl,
                    COINSNAP_REFERRAL_CODE,
                    $metadata,
                    $redirectAutomatically,
                    $walletMessage
                )->getData();
            } catch (\Throwable $e) {
                $answer = $e instanceof \Coinsnap\Exception\RequestException ? json_decode($e->getResponseBody(), true) : null;
                $reason = is_array($answer) && is_string($answer['message'] ?? null) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($answer['message']))) : '';
                $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 200) : substr($reason, 0, 200);
                $status = $e instanceof \Coinsnap\Exception\RequestException ? 'status ' . (int) $e->getCode() : 'no answer from the server';
                // The status and the API's own reason only: never a key, a secret or the request.
                $this->writeLog('Coinsnap: invoice creation failed for order ' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $order_id) . ' (' . $status . ($reason !== '' ? ': ' . $reason : '') . ')');
                $invoiceData = [];
            }

            $payurl = $invoiceData['checkoutLink'] ?? '';

            if (!empty($payurl) && !empty($invoiceData['id'])){
                $invoice_id = (string) $invoiceData['id'];
                // Only this invoice, for this amount and currency, can pay the order.
                (new \GXModules\Library\Webhook\InvoiceRecord())->remember($invoice_id, (int) $order_id, $camount->__toString(), $currency);
                $_SESSION['transactionID'] = $invoice_id;
                return $payurl;
            }
            else {
                $errorMessage = $this->languageTextManager->get_text('invoice request error', 'coinsnap');
                $this->save_log_record('error', 'Invoice request error', $errorMessage);
                $this->save_message_record('error', $errorMessage);
                exit;
            }
        }
        else {

            if ($checkInvoice['error'] === 'currencyError') {
                $errorMessage = strtoupper($currency).' - currency is not supported by Coinsnap';
            } elseif ($checkInvoice['error'] === 'amountError') {
                $errorMessage = 'Invoice amount cannot be less than '.$checkInvoice['min_value'].' '.strtoupper($currency);
            } else {
                $errorMessage = $checkInvoice['error'];
            }
            $this->save_log_record('error', 'Invoice request error', $errorMessage);
            $this->save_message_record('error', $errorMessage);
            exit;
        }
    }
    
    // Order, customer and line-item data for the invoice; never lets a missing field stop the checkout.
    protected function invoiceMetadata(array $order, string $orderId): array {
        try {
            $totals = (is_object($this->coo_order_total ?? null) && method_exists($this->coo_order_total, 'output_array'))
                ? (array) $this->coo_order_total->output_array() : [];
        } catch (\Throwable $e) {
            $totals = [];
        }
        $base = (defined('HTTPS_SERVER') && HTTPS_SERVER !== '') ? HTTPS_SERVER : (defined('HTTP_SERVER') ? HTTP_SERVER : '');
        $catalog = trim(defined('DIR_WS_CATALOG') ? (string) DIR_WS_CATALOG : '', '/');
        $orderUrl = $base !== ''
            ? rtrim((string) $base, '/') . '/' . ($catalog !== '' ? $catalog . '/' : '') . 'admin/orders.php?oID=' . rawurlencode($orderId) . '&action=edit'
            : '';
        try {
            return \GXModules\Library\Helper\InvoiceMetadata::build($order, $orderId, $totals, $orderUrl, defined('COINSNAP_GAMBIO_VERSION') ? COINSNAP_GAMBIO_VERSION : '');
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function save_message_record($mode,$message){
        $languageTextManager = MainFactory::create_object(LanguageTextManager::class, array(), true);
        $GLOBALS['messageStack']->add('checkout_payment', $message, $mode);
    }
    
    // Gambio's log when available; a logging problem never stops the checkout.
    protected function writeLog(string $line): void {
        try {
            \LogControl::get_instance()->notice($line, 'payment', 'coinsnap', 'warning');
        } catch (\Throwable $e) {
            error_log($line);
        }
    }

    //  string $mode: error | info | debug | warning
    public function save_log_record($mode,$title,$message){
        //$logger = \Gambio\Core\Application::getInstance()->getLogger();
        //$logger->$mode($title, $message);
    }

    //  The save_order method stores the order and sets the orderId
    public function save_order(){
	$settings = new Settings();
        $orderId = $this->createOrder();

	$this->_setOrderId($orderId);
        $_SESSION['invoiceURL'] = $this->getInvoiceUrl($orderId);
        $_SESSION['orderTotal'] = $this->coo_order_total->output_array();

        $transactionModel = new CoinsnapTransactionModel();
        $transactionModel->create($settings, $_SESSION['transactionID'], $orderId, (array)$this->coo_order);        
        
    }

    //  Order creation
    private function createOrder(): string{
        return $this->orderWriteService->createNewCustomerOrder(
            $this->_getCustomerId(),
            $this->_getCustomerStatusInformation(),
            $this->_getCustomerNumber(),
            $this->_getCustomerEmail(),
            $this->_getCustomerTelephone(),
            $this->_getCustomerVatId(),
            $this->_getCustomerDefaultAddress(),
            $this->_getBillingAddress(),
            $this->_getDeliveryAddress(),
            $this->_getOrderItemCollection(),
            $this->_getOrderTotalCollection(),
            $this->_getOrderShippingType(),
            $this->_getOrderPaymentType(),
            $this->_getCurrencyCode(),
            $this->_getLanguageCode(),
            $this->_getOrderTotalWeight(),
            $this->_getComment(),
            $this->_getOrderStatusId(),
            $this->_getOrderAddonValuesCollection());
    }
    
    public function getProvider() {
        return ($this->configuration->get('provider') === 'btcpay') ? 'btcpay' : 'coinsnap';
    }        
            
    public function getApiUrl() {
        return ($this->getProvider() === 'btcpay')? $this->configuration->get('btcpay_serverurl') : COINSNAP_SERVER_URL;
    }	

    public function getStoreId() {
        return ($this->getProvider() === 'btcpay')? $this->configuration->get('btcpay_storeid') : $this->configuration->get('storeid');
    }	
    
    public function getApiKey() {
        return ($this->getProvider() === 'btcpay')? $this->configuration->get('btcpay_apikey') : $this->configuration->get('apikey');
    }
}
