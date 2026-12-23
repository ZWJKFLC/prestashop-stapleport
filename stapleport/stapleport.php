<?php

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use Stapleport\Presta\Collect;

defined('_PS_VERSION_') or exit;
if (PHP_VERSION_ID >= 80100) {
    require_once __DIR__.'/Collect.php';
    require_once __DIR__.'/Payment.php';
}

class Stapleport extends PaymentModule
{
    public function __construct()
    {
        $this->name = 'stapleport';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.2';
        $this->author = 'ZWJKFLC';
        $this->controllers = ['checkout'];
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min'=>'8.2.9', 'max'=>'9.99.99'];
        parent::__construct();
        $this->displayName = 'Stapleport Collect';
        $this->description = 'Collect BSC USDT for USD carts or try free coins on Stapleport Testnet.';
    }

    public function install()
    {
        return PHP_VERSION_ID >= 80100 && PHP_INT_SIZE === 8 && extension_loaded('curl') && parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && Configuration::updateValue('STAPLEPORT_MODE', 'test')
            && Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `'._DB_PREFIX_.'stapleport` (
                id_cart INT UNSIGNED NOT NULL,
                mode VARCHAR(4) NOT NULL,
                id_shop INT UNSIGNED NOT NULL,
                id_customer INT UNSIGNED NOT NULL,
                fingerprint CHAR(64) NOT NULL,
                ref VARCHAR(40) NOT NULL UNIQUE,
                channel CHAR(32) NOT NULL UNIQUE,
                payload TEXT NOT NULL,
                state VARCHAR(12) NOT NULL,
                checked BIGINT NOT NULL,
                id_order INT UNSIGNED NULL,
                PRIMARY KEY (id_cart,mode)
            ) ENGINE=InnoDB')
            && $this->installHistory();
    }

    public function installHistory(): bool
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `'._DB_PREFIX_.'stapleport_archive` (
            id_cart INT UNSIGNED NOT NULL,
            mode VARCHAR(4) NOT NULL,
            id_shop INT UNSIGNED NOT NULL,
            id_customer INT UNSIGNED NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            ref VARCHAR(40) NOT NULL PRIMARY KEY,
            channel CHAR(32) NOT NULL UNIQUE,
            payload TEXT NOT NULL,
            state VARCHAR(12) NOT NULL,
            checked BIGINT NOT NULL,
            archived BIGINT NOT NULL,
            INDEX (id_cart, mode, state),
            INDEX (state, archived)
        ) ENGINE=InnoDB');
    }

    public function uninstall()
    {
        return parent::uninstall() && Configuration::deleteByName('STAPLEPORT_MODE')
            && Configuration::deleteByName('STAPLEPORT_TREASURY');
    }

    public function getContent()
    {
        $notice = '';
        if (isset($_POST['sp_save'])) {
            $mode = $_POST['sp_mode'] ?? '';
            $address = $_POST['sp_address'] ?? '';
            if (!is_string($address) || !Collect::valid_treasury($address) || !in_array($mode, ['test','live'], true)) {
                $notice = $this->displayError('Enter a public EVM treasury address and select a network.');
            } elseif (Configuration::updateValue('STAPLEPORT_TREASURY', strtolower($address))
                && Configuration::updateValue('STAPLEPORT_MODE', $mode)) {
                $notice = $this->displayConfirmation('Saved.');
            } else {
                $notice = $this->displayError('Could not save configuration.');
            }
        }
        $live = Configuration::get('STAPLEPORT_MODE') === 'live';
        return $notice.'<form method="post" class="panel"><h3>Stapleport Collect</h3>
            <p>Use a separate staging shop for testing. No orders or inventory changes in test mode.</p>
            <label>Public treasury address only <input name="sp_address" required pattern="0x[0-9a-fA-F]{40}" value="'
            .htmlspecialchars((string)Configuration::get('STAPLEPORT_TREASURY'), ENT_QUOTES, 'UTF-8').'"></label>
            <label>Network <select name="sp_mode"><option value="test">Stapleport Testnet · free USDSP</option>
            <option value="live"'.($live?' selected':'').'>BNB Smart Chain · real USDT</option></select></label>
            <button class="btn btn-primary" name="sp_save">Save</button></form>';
    }

    public function terms(bool $scheduled = false): array
    {
        $ctx = $this->context;
        $cart = $ctx->cart;
        $mode = Configuration::get('STAPLEPORT_MODE');
        $address = (string)Configuration::get('STAPLEPORT_TREASURY');
        $worker = $scheduled && PHP_SAPI === 'cli';
        $eligible = $worker
            ? $ctx->customer->id && $ctx->customer->active && !$ctx->customer->is_guest && !$ctx->customer->deleted
            : $ctx->customer->isLogged();
        if (!$this->active || !$eligible || !$cart->id
            || (int)$cart->id_customer !== (int)$ctx->customer->id || (int)$cart->id_shop !== (int)$ctx->shop->id
            || !$cart->id_address_delivery || !$cart->id_address_invoice || !$cart->id_carrier
            || !in_array($mode, ['test','live'], true) || !Collect::valid_treasury($address)
            || ($mode === 'live' && (!Configuration::get('PS_SSL_ENABLED') || !Configuration::get('PS_SSL_ENABLED_EVERYWHERE')))
            || (!$worker && !Tools::usingSecureMode() && !($mode === 'test' && preg_match('/^127\.0\.0\.1(:\d+)?$/D', $_SERVER['HTTP_HOST'] ?? '')))
            || (int)$cart->id_currency !== (int)$ctx->currency->id || $ctx->currency->iso_code !== 'USD'
            || $cart->orderExists() || !$cart->checkQuantities() || !$cart->secure_key
            || !hash_equals($ctx->customer->secure_key, $cart->secure_key)) {
            throw new RuntimeException();
        }
        $packages = $cart->getPackageList();
        if (count($packages) !== 1 || count(reset($packages)) !== 1
            || !Customer::customerHasAddress($ctx->customer->id, $cart->id_address_delivery)
            || !Customer::customerHasAddress($ctx->customer->id, $cart->id_address_invoice)) {
            throw new RuntimeException();
        }
        $lines = [];
        foreach ($cart->getProducts() as $line) {
            $lines[] = [$line['id_product'], $line['id_product_attribute'], $line['id_customization'], $line['cart_quantity'], $line['total_wt']];
        }
        $amount = number_format($cart->getOrderTotal(true, Cart::BOTH), 2, '.', '');
        if (!$lines || (float)$amount <= 0 || strlen($amount) > 18) {
            throw new RuntimeException();
        }
        $fingerprint = hash('sha256', json_encode([$cart->id, $cart->id_customer, $cart->id_shop, $cart->id_currency,
            $cart->id_address_delivery, $cart->id_address_invoice, $cart->id_carrier, $lines, $amount, $address, $mode], JSON_THROW_ON_ERROR));
        return compact('mode','address','amount','fingerprint');
    }

    public function hookPaymentOptions($params)
    {
        try {
            $terms = $this->terms();
        } catch (Throwable $error) {
            return [];
        }
        $test = $terms['mode'] === 'test';
        return [(new PaymentOption())
            ->setModuleName($this->name)
            ->setCallToActionText($test ? 'Stapleport Testnet · free USDSP · no purchase' : 'Stapleport Collect · USDT on BNB Smart Chain')
            ->setAction($this->context->link->getModuleLink($this->name, 'checkout', [], Tools::usingSecureMode()))
            ->setInputs([['type'=>'hidden','name'=>'sp_token','value'=>Tools::getToken('stapleport'.$terms['fingerprint'])]])];
    }

    public function hookPaymentReturn($params)
    {
        $order = $params['order'] ?? null;
        return $order instanceof Order && $order->module === $this->name && $order->valid
            ? '<p>Stapleport Collect payment confirmed.</p>' : '';
    }
}
