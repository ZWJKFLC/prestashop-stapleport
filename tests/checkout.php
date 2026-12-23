<?php
declare(strict_types=1);

use Stapleport\Presta\Collect;
use Stapleport\Presta\Payment;
use function Stapleport\Presta\{verify, prepareOrder, rejected, exercise, expectState};
use const Stapleport\Presta\{DUE, TREASURY};

require __DIR__.'/fixture.php';

define('_DB_PREFIX_', '');
function pSQL($value) { return $value; }
define('_PS_VERSION_', '9.2.2');
class ModuleFrontController { public $context, $module; }
class Module
{
    public static bool $eligible = true;
    public static function getPaymentModules(): array
    {
        return self::$eligible ? [['name'=>'other'], ['name'=>'stapleport']] : [['name'=>'other']];
    }
}
#[AllowDynamicProperties]
class PaymentModule extends Module
{
    public $context, $currentOrder, $active = true, $attempts = 0, $interrupt = false;
    public function __construct() {}
    public function validateOrder($cart, $status, $amount, $name, $message, $fields): void
    {
        ++$this->attempts;
        verify($cart === 1 && $status === 2 && $amount === 1.0 && $fields['transaction_id'] === 'test1', 'order details');
        $this->currentOrder = 123;
        if ($this->interrupt) {
            throw new RuntimeException('order interrupted');
        }
    }
}
class Tools { public static function usingSecureMode(): bool { return true; } }
class SpecificPrice { public static function flushCache(): void {} }
class Customer
{
    public $active = true, $is_guest = false, $deleted = false;
    public $id = 42, $secure_key = 'fixture';
    public function isLogged(): bool { return true; }
    public static function customerHasAddress(): bool { return true; }
}
class Currency { public $active = true, $id = 1, $iso_code = 'USD'; }
class Address { public $id_country = 1; }
class Country { public $active = true; }
class Language { public $active = true; }
class Configuration
{
    public static string $mode;
    public static function loadConfiguration(): void {}
    public static function get($key): mixed
    {
        return match ($key) {
            'STAPLEPORT_MODE'=>self::$mode, 'STAPLEPORT_TREASURY'=>TREASURY,
            'PS_SSL_ENABLED','PS_SSL_ENABLED_EVERYWHERE'=>true, 'PS_OS_PAYMENT'=>2,
        };
    }
}
class Order
{
    public $module = 'stapleport', $id_cart = 1, $id_customer = 42, $id_shop = 1, $current_state = 2, $total_paid = '1.000000';
    public function __construct(public int $id) {}
}
class Cart
{
    public const BOTH = 3;
    public static float $price;
    public static bool $ordered;
    public $id_lang = 1, $id_customer = 42, $id_shop = 1, $id_currency = 1, $id_address_delivery = 1,
        $id_address_invoice = 1, $id_carrier = 1, $secure_key = 'fixture';
    private float $snapshot;
    public function __construct(public int $id) { $this->snapshot = self::$price; }
    public function clearCache(): void {}
    public static function resetStaticCache(): void {}
    public function orderExists(): bool { return self::$ordered; }
    public function checkQuantities(): bool { return true; }
    public function getPackageList(): array { return [[1]]; }
    public function getOrderTotal(): float { return $this->snapshot; }
    public function getProducts(): array
    {
        return [['id_product'=>1, 'id_product_attribute'=>0, 'id_customization'=>0, 'cart_quantity'=>1, 'total_wt'=>$this->snapshot]];
    }
}
class Db
{
    public PDO $pdo;
    private int $count;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->sqliteCreateFunction('JSON_UNQUOTE', static fn($value)=>$value);
        $schema = 'id_cart INTEGER, mode TEXT, id_shop INTEGER, id_customer INTEGER, ref TEXT UNIQUE, fingerprint TEXT, channel TEXT, payload TEXT, state TEXT, checked INTEGER';
        $this->pdo->exec("CREATE TABLE stapleport($schema, id_order INTEGER, PRIMARY KEY(id_cart,mode))");
        $this->pdo->exec("CREATE TABLE stapleport_archive($schema, archived INTEGER)");
    }
    public bool $busy = false, $simulateFailure = false;
    public function executeS(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    public function getRow(string $sql): array|false
    {
        return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    }
    public function getValue(string $sql): mixed
    {
        if (str_contains($sql, 'GET_LOCK')) return $this->busy ? 0 : 1;
        if (str_contains($sql, 'RELEASE_LOCK')) return 1;
        return $this->pdo->query($sql)->fetchColumn();
    }
    public function execute(string $sql): bool
    {
        $this->count = $this->pdo->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
        return true;
    }
    public function insert(string $table, array $data): bool
    {
        $cols = implode(',',array_keys($data));
        $params = implode(',',array_fill(0, count($data), '?'));
        $this->pdo->prepare("INSERT INTO $table ($cols) VALUES ($params)")->execute(array_values($data));
        return true;
    }
    public static function getInstance(): self { return $GLOBALS['db']; }
    public function update(string $table, array $data, string $where): bool
    {
        verify(in_array($table, ['stapleport','stapleport_archive'], true), 'only module ledger updates');
        if ($this->simulateFailure && isset($data['payload'])) return false;
        $stmt = $this->pdo->prepare("UPDATE $table SET ".implode('=?,', array_keys($data))."=? WHERE $where");
        $stmt->execute(array_values($data));
        $this->count = $stmt->rowCount();
        return true;
    }
    public function Affected_Rows(): int { return $this->count; }
    public function row(): array { return $this->pdo->query('SELECT * FROM stapleport')->fetch(PDO::FETCH_ASSOC); }
}

require __DIR__.'/../stapleport/stapleport.php';
require __DIR__.'/../stapleport/controllers/front/checkout.php';
require __DIR__.'/../stapleport/scan.php';

$db = new Db();
$method = new ReflectionMethod(StapleportCheckoutModuleFrontController::class, 'checkoutStatus');
foreach ([true, false] as $test) {
    $cases = ['api','rpc','block','partial','expired','funded','excess','legacy','price','other','mode','disabled','created'];
    if (!$test) {
        $cases[] = 'interrupted';
    }
    foreach ($cases as $case) {
        prepareOrder($test, 1);
        Configuration::$mode = $test ? 'test' : 'live';
        Module::$eligible = true;
        Cart::$price = 1;
        Cart::$ordered = false;
        $controller = new StapleportCheckoutModuleFrontController();
        $module = $controller->module = new Stapleport();
        $module->context = $controller->context = (object)[
            'cart'=>new Cart(1), 'customer'=>new Customer(), 'shop'=>(object)['id'=>1],
            'currency'=>(object)['iso_code'=>'USD','id'=>1],
            'link'=>new class { public function getPageLink($name): string { return $name; } },
        ];
        $terms = $module->terms();
        $collect = new Collect($test);
        if ($case === 'created') {
            $order['live_received'] = '1';
        }
        $invoice = $collect->create(TREASURY, str_repeat('a', 32), $terms['amount']);
        verify(!empty($invoice['observed']) === ($case === 'created'), 'first observation at invoice creation');
        $initial = $case === 'legacy' || !empty($invoice['observed']) ? 'confirming' : 'pending';
        $db->pdo->exec('DELETE FROM stapleport');
        $keys = ['id_cart'=>1,'mode'=>Configuration::$mode,'id_shop'=>1,'id_customer'=>42];
        $db->insert('stapleport', $keys + ['state'=>$initial,'checked'=>0,'ref'=>$invoice['id'],'fingerprint'=>$terms['fingerprint'],
            'channel'=>$invoice['channel'],'payload'=>json_encode($invoice)]);
        $read = fn() => $method->invoke($controller, $db->row(), $invoice, $terms, $collect);
        $attempts = 0;
        if ($case === 'legacy' || $case === 'created') {
            $order['live_received'] = '0';
            expectState($read(), 'confirming');
        } elseif (in_array($case, ['price','other','mode','disabled','interrupted'], true)) {
            $hook = static fn() => match ($case) {
                'price'=>Cart::$price = 2, 'other'=>Cart::$ordered = true,
                'mode'=>Configuration::$mode = $test ? 'live' : 'test',
                'disabled'=>Module::$eligible = false, 'interrupted'=>$module->interrupt = true,
            };
            if ($case !== 'interrupted') {
                rejected($read);
            }
            if (!$test) {
                $height = '0x2';
                $rpc = DUE;
                $order['live_received'] = (string)DUE;
                rejected($read);
                expectState($read(), 'review');
                $attempts = (int)($case === 'interrupted');
            }
        } else {
            exercise($read, $case, $test);
            $attempts = (int)(!$test && !in_array($case, ['expired','excess'], true));
        }
        verify($module->attempts === $attempts, "native validation count: $case");
        verify($db->row()['id_order'] === ($attempts && $case !== 'interrupted' ? 123 : null), "native order: $case");
    }
}
echo "PrestaShop checkout tests passed (27 scenarios)\n";

function scan(Stapleport $module): array
{
    $scanner = new StapleportScanner($module, $module->context);
    ob_start();
    $code = $scanner->run(5);
    return [$code, json_decode(ob_get_clean(), true, 32, JSON_THROW_ON_ERROR)];
}

foreach (['test','live'] as $mode) {
    foreach (['closed','busy','retry','stale','archive','partial','offline','nonfinal','rollback','pending','cancelled'] as $case) {
        $db = new Db();
        $test = $mode === 'test';
        prepareOrder($test,1);
        Configuration::$mode = $mode;
        Module::$eligible = true;
        Cart::$price = 1;
        Cart::$ordered = false;
        $module = new Stapleport();
        $module->context = (object)['cart'=>new Cart(1), 'customer'=>new Customer(), 'shop'=>(object)['id'=>1],
            'currency'=>new Currency()];
        $terms = $module->terms();
        $keys = ['id_cart'=>1,'mode'=>$mode,'id_shop'=>1,'id_customer'=>42];
        $payment = new Payment($module, $module->context);
        $collect = new Collect($test);
        $expired = !in_array($case, ['closed','busy','retry','stale','cancelled'], true);
        if ($expired) {
            $GLOBALS['clockOffset'] = -250;
            $order['created_at']['ms'] -= 250000;
            $order['expires_at']['ms'] -= 250000;
        }
        $payment->issue($terms, $keys, false, $collect);
        $GLOBALS['clockOffset'] = 0;
        $height = '0x2';
        $db->update('stapleport', ['checked'=>0], 'id_cart=1');
        if (!$expired) {
            if ($case === 'busy') {
                $db->busy = true;
                [$rc,$out] = scan($module);
                verify($out['batch'] === ['busy'=>1] && count($out['overdue']) === 1, 'skip locked cart, report overdue');
                $db->busy = false;
            } elseif ($case === 'retry') {
                $failure = 'api';
                [$rc,$out] = scan($module);
                verify($rc === 1 && $out['batch'] === ['failed'=>1], 'failed request alert');
                verify($db->row()['state'] === 'pending', 'retryable unknown');
                $failure = '';
                $db->update('stapleport', ['checked'=>0], 'id_cart=1');
            } elseif ($case === 'stale') {
                Cart::$price = 3;
            } elseif ($case === 'cancelled') {
                Cart::$ordered = true;
            }
            $rpc = DUE;
            $order['live_received'] = (string)DUE;
            [$rc,$out] = scan($module);
            $review = !$test && in_array($case,['stale','cancelled'],true);
            verify($db->row()['state'] === ($test ? 'simulated' : ($review ? 'review' : 'paid')), 'no-browser scan '.$case);
            [$rc,$out] = scan($module);
            verify(empty($out['batch']) && $module->attempts === (int)(!$test && !$review), 'replay protection');
            continue;
        }
        $order['status'] = $case === 'pending' ? 'pending' : 'expired';
        $old = $db->row();
        $oldInvoice = Payment::invoice($old, $collect);
        $retry = fn()=>$payment->issue($terms, $keys, $db->row(), $collect);
        if ($case === 'partial') {
            $rpc = 1;
            rejected($retry);
            verify($db->row()['state'] === 'review', 'late transfer protected');
            $rpc = 0;
            $retry();
        } elseif ($case === 'offline' || $case === 'pending') {
            $failure = $case === 'offline' ? 'api' : '';
            rejected($retry);
        } elseif ($case === 'nonfinal') {
            $height = '0x1';
            rejected($retry);
        } else {
            $original = $order;
            unset($order['live_received']);
            $hook = static function () {
                $GLOBALS['onNewChannel'] = static function () {
                    prepareOrder($GLOBALS['test'],2);
                    $GLOBALS['snapshotWallet'] = '0x'.str_repeat('5',40);
                };
            };
            $db->simulateFailure = $case === 'rollback';
            if ($db->simulateFailure) {
                rejected($retry);
                verify(!$db->getRow('SELECT * FROM stapleport_archive'), 'archive rollback');
            } else {
                $retry();
                verify($db->row()['ref'] === 'test2' && $db->row()['state'] === 'pending', 'fresh attempt');
                $archived = $db->getRow('SELECT * FROM stapleport_archive');
                verify($archived['ref'] === 'test1' && $archived['payload'] === $old['payload'], 'preserve previous attempt');
                $order = $original;
                $snapshotWallet = $oldInvoice['wallet'];
                $rpc = 1;
                $db->update('stapleport_archive',['checked'=>0],'id_cart=1');
                [$rc,$out] = scan($module);
                verify($rc === 2 && count($out['review']) === 1, 'late receipt alert');
                rejected($retry);
                verify($module->attempts === 0, 'no automatic late fulfillment');
                continue;
            }
        }
        verify($db->row()['ref'] === $old['ref'] && $module->attempts === 0, 'preserve failed attempt');
    }
}
echo "Scanner and renewal tests passed (22 scenarios)\n";

$db = new Db();
$scanner = new StapleportScanner($module, $module->context);
$queue = new ReflectionMethod($scanner, 'queue');
rejected(fn()=>$scanner->run(2));
rejected(fn()=>$scanner->run(51));
foreach (range(1,60) as $id) {
    $db->insert('stapleport', ['id_cart'=>$id,'mode'=>'live','id_shop'=>1,'id_customer'=>42,'ref'=>'batch'.$id,
        'state'=>'pending','checked'=>$id,'payload'=>json_encode(['expires'=>time()+($id>30 ? 50 : 300)])]);
}
$batch = $queue->invoke($scanner, 6);
verify(array_column($batch,'id_cart') === [31,1,32,2,33,3], 'reserve ordinary capacity alongside urgent checks');
$db->update('stapleport',['checked'=>time()],'id_cart IN (1,31)');
verify(array_column($queue->invoke($scanner, 3),'id_cart') === [32,2,3], 'rotate failed and newly checked invoices');
echo "Bounded queue and deadline priority passed\n";
