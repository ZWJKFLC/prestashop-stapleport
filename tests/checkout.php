<?php
declare(strict_types=1);

use Stapleport\Presta\Collect;
use function Stapleport\Presta\{verify, prepareOrder, rejected, exercise, expectState};
use const Stapleport\Presta\{DUE, TREASURY};

require __DIR__.'/fixture.php';

// Run the real terms and status paths with no PrestaShop, HTTP or production database.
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
    public $id = 42, $secure_key = 'fixture';
    public function isLogged(): bool { return true; }
    public static function customerHasAddress(): bool { return true; }
}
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
    public $module = 'stapleport', $id_cart = 1, $id_customer = 42, $id_shop = 1, $current_state = 2, $total_paid = 1.0;
    public function __construct(public int $id) {}
}
class Cart
{
    public const BOTH = 3;
    public static float $price;
    public static bool $ordered;
    public $id_customer = 42, $id_shop = 1, $id_currency = 1, $id_address_delivery = 1,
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
        $this->pdo->exec('CREATE TABLE stapleport(id_cart INTEGER, state TEXT, checked INTEGER, id_order INTEGER)');
    }
    public static function getInstance(): self { return $GLOBALS['db']; }
    public function update(string $table, array $data, string $where): bool
    {
        verify($table === 'stapleport', 'only module ledger updates');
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
        $db->pdo->exec("DELETE FROM stapleport; INSERT INTO stapleport VALUES (1,'$initial',0,NULL)");
        $read = fn() => $method->invoke($controller, 1, 'id_cart=1', $db->row(), $invoice, $terms, $collect);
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
