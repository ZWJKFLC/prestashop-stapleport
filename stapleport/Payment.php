<?php

declare(strict_types=1);

namespace Stapleport\Presta;

use Cart;
use Configuration;
use Db;
use Module;
use Order;
use RuntimeException;
use SpecificPrice;
use Stapleport;
use Throwable;

defined('_PS_VERSION_') or exit;

final class Payment
{
    public function __construct(private Stapleport $module, private object $context, private bool $scheduled = false)
    {
    }

    private static function ensure(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Recheck invoice and cart.');
        }
    }

    public static function filter(array $row): string
    {
        self::ensure(in_array($row['mode'], ['live','test'], true));
        return 'id_cart='.(int)$row['id_cart']." AND mode='".$row['mode']."' AND id_shop=".(int)$row['id_shop']
            .' AND id_customer='.(int)$row['id_customer'];
    }

    public static function invoice(array $row, Collect $collect): array
    {
        $invoice = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        self::ensure($invoice['id'] === $row['ref'] && $invoice['chain'] === $collect->chain
            && $invoice['channel'] === $row['channel'] && ($row['mode'] === 'test') === $collect->test
            && preg_match('/^[a-zA-Z0-9_-]{4,40}$/D', $row['ref']) === 1);
        return $invoice;
    }

    private static function change(string $where, array $values, string $table = 'stapleport'): void
    {
        $db = Db::getInstance();
        self::ensure($db->update($table, $values, $where) && $db->Affected_Rows() === 1);
    }

    private function refresh(int $id, array $terms): void
    {
        $ctx = $this->context;
        $ctx->cart->clearCache();
        Cart::resetStaticCache();
        SpecificPrice::flushCache();
        Configuration::loadConfiguration();
        $ctx->cart = new Cart($id);
        self::ensure($this->module->terms($this->scheduled) === $terms
            && in_array('stapleport', array_column(Module::getPaymentModules(), 'name'), true));
    }

    private function prepareCart(array $row): array
    {
        self::ensure(PHP_SAPI === 'cli' && (int)$this->context->shop->id === (int)$row['id_shop']);
        $ctx = $this->context;
        Cart::resetStaticCache();
        SpecificPrice::flushCache();
        Configuration::loadConfiguration();
        $ctx->customer = new \Customer((int)$row['id_customer']);
        $ctx->cart = new Cart((int)$row['id_cart']);
        self::ensure((int)$ctx->cart->id === (int)$row['id_cart'] && (int)$ctx->customer->id === (int)$row['id_customer']);
        $ctx->currency = new \Currency((int)$ctx->cart->id_currency, null, (int)$ctx->shop->id);
        $ctx->language = new \Language((int)$ctx->cart->id_lang);
        $address = new \Address((int)$ctx->cart->id_address_delivery);
        $ctx->country = new \Country((int)$address->id_country);
        self::ensure($ctx->country->active && $ctx->currency->active && $ctx->language->active);
        return $this->module->terms(true);
    }

    private static function noDispute(string $where): void
    {
        $count = Db::getInstance()->getValue('SELECT COUNT(*) FROM `'._DB_PREFIX_."stapleport_archive` WHERE $where AND state='review'", false);
        self::ensure((string)$count === '0');
    }

    public function issue(array $terms, array $keys, array|false $row, Collect $collect): void
    {
        $db = Db::getInstance();
        $where = self::filter($keys);
        self::noDispute($where);
        if ($row) {
            $old = self::invoice($row, $collect);
            self::ensure($old['treasury'] === $terms['address']);
            if (!in_array($row['state'], ['pending','expired'], true) || time() < $old['expires']+120) {
                return;
            }
            $where .= " AND ref='".$row['ref']."'";
            $this->clearExpired($row, $where, $old, $collect);
        }
        $invoice = $collect->create($terms['address'], bin2hex(random_bytes(16)), $terms['amount']);
        $this->refresh((int)$keys['id_cart'], $terms);
        $data = [
            'fingerprint'=>$terms['fingerprint'], 'ref'=>$invoice['id'], 'channel'=>$invoice['channel'],
            'state'=>empty($invoice['observed'])?'pending':'confirming', 'checked'=>time(),
            'payload'=>pSQL(json_encode($invoice, JSON_THROW_ON_ERROR)),
        ];
        if (!$row) {
            self::ensure($db->insert('stapleport', $keys + $data));
            return;
        }
        self::ensure($old['id'] !== $invoice['id'] && $old['wallet'] !== $invoice['wallet']);
        self::ensure($db->execute('START TRANSACTION'));
        try {
            $cols = 'id_cart,mode,id_shop,id_customer,fingerprint,ref,channel,payload,state,checked';
            $where .= " AND state='expired' AND id_order IS NULL";
            self::ensure($db->execute('INSERT INTO `'._DB_PREFIX_."stapleport_archive` ($cols,archived) SELECT $cols,"
                .time().' FROM `'._DB_PREFIX_."stapleport` WHERE $where") && $db->Affected_Rows() === 1);
            self::change($where, $data);
            self::ensure($db->execute('COMMIT'));
        } catch (Throwable $error) {
            $db->execute('ROLLBACK');
            throw $error;
        }
    }

    private function clearExpired(array $row, string $where, array $invoice, Collect $collect): void
    {
        self::ensure(empty($row['id_order']) && empty($invoice['observed']));
        $observe = static function () use ($where): void {
            self::change($where." AND state IN ('pending','expired')", ['state'=>'review','checked'=>time()]);
            throw new RuntimeException('Check earlier transfer.');
        };
        $state = $collect->check($invoice, $observe, true);
        if ($state !== 'expired') {
            $observe();
        }
        if ($row['state'] !== 'expired') {
            self::change($where." AND state='pending'", ['state'=>'expired','checked'=>time()]);
        }
    }

    public function settle(array $row, array $invoice, ?array $terms, Collect $collect, bool $archive = false): string
    {
        $id = (int)$row['id_cart'];
        $where = self::filter($row)." AND ref='".pSQL($row['ref'])."'";
        if (!in_array($row['state'], ['pending','confirming','expired'], true)) {
            return $row['state'];
        }
        $table = $archive ? 'stapleport_archive' : 'stapleport';
        $observe = static function () use ($where, &$row, $table): void {
            if ($row['state'] === 'pending' || $row['state'] === 'expired') {
                $next = $row['state'] === 'pending' ? 'confirming' : 'review';
                self::change($where." AND state='".$row['state']."'", ['state'=>$next,'checked'=>time()], $table);
                $row['state'] = $next;
            }
        };
        $state = $collect->check($invoice, $observe);
        if ($row['state'] === 'confirming') {
            $state = match ($state) {
                'pending'=>'confirming', 'expired'=>'review', default=>$state,
            };
        } elseif ($row['state'] === 'review' || $row['state'] === 'expired' || $archive) {
            $state = $state === 'expired' && $row['state'] === 'expired' ? 'expired' : 'review';
        }
        self::ensure(in_array($state, ['pending','confirming','expired','review',$collect->test?'simulated':'paid'], true));
        $advance = !$collect->test && $state === 'paid';
        if ($state !== $row['state']) {
            self::change($where." AND state='".$row['state']."'", ['state'=>$advance?'review':$state,'checked'=>time()], $table);
        }
        if ($advance && $this->scheduled) {
            $terms = $this->prepareCart($row);
        }
        if ($advance || ($state === 'pending' && !$this->scheduled)) {
            self::ensure($terms !== null && $invoice['treasury'] === $terms['address'] && $invoice['amount'] === $terms['amount']
                && hash_equals($row['fingerprint'], $terms['fingerprint']));
            $this->refresh($id, $terms);
            self::noDispute(self::filter($row));
            self::ensure(time() < $invoice['expires']);
        }
        if ($advance) {
            $ctx = $this->context;
            $this->module->validateOrder($id, (int)Configuration::get('PS_OS_PAYMENT'), (float)$invoice['amount'],
                $this->module->displayName, null, ['transaction_id'=>$invoice['id']], (int)$ctx->currency->id,
                false, $ctx->customer->secure_key);
            $order = new Order((int)$this->module->currentOrder);
            self::ensure($order->module === 'stapleport' && (int)$order->id_cart === $id
                && (int)$order->id_customer === (int)$ctx->customer->id
                && (int)$order->id_shop === (int)$ctx->shop->id
                && (int)$order->current_state === (int)Configuration::get('PS_OS_PAYMENT')
                && number_format((float)$order->total_paid, 2, '.', '') === $invoice['amount']);
            self::change($where." AND state='review'", ['state'=>'paid','id_order'=>(int)$order->id]);
        }
        return $state;
    }
}
