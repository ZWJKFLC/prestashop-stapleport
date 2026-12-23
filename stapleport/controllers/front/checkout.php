<?php

use Stapleport\Presta\Collect;

defined('_PS_VERSION_') or exit;

class StapleportCheckoutModuleFrontController extends ModuleFrontController
{
    public $auth = true;
    public $guestAllowed = false;

    private function requireValid(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException();
        }
    }

    public function postProcess()
    {
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        $db = Db::getInstance();
        $lock = '';
        $code = 404;
        try {
            $post = $_SERVER['REQUEST_METHOD'] === 'POST';
            $this->requireValid($post || $_SERVER['REQUEST_METHOD'] === 'GET');
            $id = $post ? (int)$this->context->cart->id : (int)($_GET['sp_order'] ?? 0);
            $this->requireValid($id > 0 && $this->context->customer->isLogged());
            $status = isset($_GET['sp_status']);
            $this->requireValid(!$status || (!$post && ($_SERVER['HTTP_X_STAPLEPORT_STATUS'] ?? '') === '1'));
            $lock = 'stapleport_ps_'.$id;
            $this->requireValid((int)$db->getValue("SELECT GET_LOCK('$lock', 1)", false) === 1);
            $mode = Configuration::get('STAPLEPORT_MODE');
            $this->requireValid(in_array($mode, ['test','live'], true));
            $where = "id_cart=$id AND mode='$mode' AND id_shop=".(int)$this->context->shop->id
                .' AND id_customer='.(int)$this->context->customer->id;
            $row = $db->getRow('SELECT * FROM `'._DB_PREFIX_."stapleport` WHERE $where", false);
            $test = $mode === 'test';
            $collect = new Collect($test);
            if (!$post && $row && $row['state'] === 'paid' && !$test) {
                $order = new Order((int)$row['id_order']);
                $this->requireValid($order->module === 'stapleport' && (int)$order->id_cart === $id
                    && (int)$order->id_customer === (int)$this->context->customer->id);
            } else {
                $this->requireValid($id === (int)$this->context->cart->id
                    && in_array('stapleport', array_column(Module::getPaymentModules(), 'name'), true));
                $terms = $this->module->terms();
                if ($post) {
                    $this->requireValid(hash_equals(Tools::getToken('stapleport'.$terms['fingerprint']), $_POST['sp_token'] ?? ''));
                }
                if (!$row) {
                    $this->requireValid($post);
                    $code = 503;
                    $invoice = $collect->create($terms['address'], bin2hex(random_bytes(16)), $terms['amount']);
                    $this->requireValid($db->insert('stapleport', [
                        'id_cart'=>$id,'mode'=>$mode,'id_shop'=>(int)$this->context->shop->id,
                        'id_customer'=>(int)$this->context->customer->id,'fingerprint'=>$terms['fingerprint'],
                        'ref'=>$invoice['id'],'channel'=>$invoice['channel'],'state'=>empty($invoice['observed'])?'pending':'confirming','checked'=>time(),
                        'payload'=>pSQL(json_encode($invoice, JSON_THROW_ON_ERROR)),
                    ]));
                    $row = $db->getRow('SELECT * FROM `'._DB_PREFIX_."stapleport` WHERE $where", false);
                }
                $this->requireValid($row && hash_equals($row['fingerprint'], $terms['fingerprint']));
            }
            $i = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
            $this->requireValid($i['id'] === $row['ref'] && $i['chain'] === $collect->chain
                && $i['channel'] === $row['channel'] && $i['treasury'] === Configuration::get('STAPLEPORT_TREASURY')
                && (!isset($terms) || $i['amount'] === $terms['amount']));
            if (!$post) {
                $this->requireValid(hash_equals($row['ref'], $_GET['sp_ref'] ?? ''));
            }
            if ($post) {
                $url = $this->context->link->getModuleLink('stapleport', 'checkout', ['sp_order'=>$id,'sp_ref'=>$row['ref']], Tools::usingSecureMode());
                header('Location: '.$url, true, 303);
            } elseif (!$status) {
                header('Content-Type: text/html; charset=utf-8');
                readfile(dirname(__DIR__,2).'/checkout.html');
            } else {
                $code = 503;
                header('Content-Type: application/json');
                echo json_encode($this->checkoutStatus($id, $where, $row, $i, $terms ?? null, $collect), JSON_THROW_ON_ERROR);
            }
        } catch (Throwable) {
            http_response_code($code);
            echo 'Checkout unavailable. Do not resend funds. Contact the shop.';
        } finally {
            if ($lock !== '') {
                $db->getValue("SELECT RELEASE_LOCK('$lock')", false);
            }
        }
        exit;
    }

    private function checkoutStatus(int $id, string $where, array $row, array $i, ?array $terms, Collect $collect): array
    {
        $db = Db::getInstance();
        $test = $collect->test;
        if (in_array($row['state'], ['pending','confirming'], true)) {
            // Save the first sign of funds even when another check fails later.
            $observe = function () use ($db, $where, &$row): void {
                if ($row['state'] === 'pending') {
                    $this->requireValid($db->update('stapleport', ['state'=>'confirming','checked'=>time()],
                        $where." AND state='pending'") && $db->Affected_Rows() === 1);
                    $row['state'] = 'confirming';
                }
            };
            $state = $collect->check($i, $observe);
            if ($row['state'] === 'confirming') {
                if ($state === 'pending') {
                    $state = 'confirming';
                } elseif ($state === 'expired') {
                    $state = 'review';
                }
            }
            $this->requireValid(in_array($state, ['pending','confirming','expired','review',$test?'simulated':'paid'], true));
            $advance = !$test && $state === 'paid';
            if ($state !== $row['state']) {
                $this->requireValid($db->update('stapleport', ['state'=>$advance?'review':$state,'checked'=>time()],
                    $where." AND state='".$row['state']."'") && $db->Affected_Rows() === 1);
            }
            if ($advance || $state === 'pending') {
                // The cart or native order can change during the external verification.
                $this->context->cart->clearCache();
                Cart::resetStaticCache();
                SpecificPrice::flushCache();
                Configuration::loadConfiguration();
                $this->context->cart = new Cart($id);
                $this->requireValid($this->module->terms() === $terms && time() < $i['expires']
                    && in_array('stapleport', array_column(Module::getPaymentModules(), 'name'), true));
            }
            if ($advance) {
                $this->module->validateOrder($id, (int)Configuration::get('PS_OS_PAYMENT'), (float)$i['amount'],
                    $this->module->displayName, null, ['transaction_id'=>$i['id']], (int)$this->context->currency->id,
                    false, $this->context->customer->secure_key);
                $order = new Order((int)$this->module->currentOrder);
                $this->requireValid($order->module === 'stapleport' && (int)$order->id_cart === $id
                    && (int)$order->id_customer === (int)$this->context->customer->id
                    && (int)$order->id_shop === (int)$this->context->shop->id
                    && (int)$order->current_state === (int)Configuration::get('PS_OS_PAYMENT')
                    && number_format($order->total_paid, 2, '.', '') === $i['amount']);
                $this->requireValid($db->update('stapleport', ['state'=>'paid','id_order'=>(int)$order->id], $where." AND state='review'")
                    && $db->Affected_Rows() === 1);
            }
            $row['state'] = $state;
        }
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$row['state']==='pending'?$i['wallet']:null,'chainId'=>$i['chain'],
                'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
                'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
            'state'=>$row['state'] === 'simulated'?'test_paid':$row['state'], 'rate'=>'USD',
            'back'=>$this->context->link->getPageLink($row['state']==='paid'?'history':'order', Tools::usingSecureMode()),
        ];
    }
}
