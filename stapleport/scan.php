<?php

declare(strict_types=1);

use Stapleport\Presta\Collect;
use Stapleport\Presta\Payment;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!defined('_PS_VERSION_')) {
    require dirname(__DIR__, 2).'/config/config.inc.php';
    $kernel = class_exists(FrontKernel::class) ? new FrontKernel('prod', false) : new AppKernel('prod', false);
    $kernel->boot();
    Context::getContext()->container = $kernel->getContainer();
}

final class StapleportScanner
{
    private Db $db;

    public function __construct(private Stapleport $module, private object $context)
    {
        $this->db = Db::getInstance();
    }

    private function select(string $sql): array
    {
        $rows = $this->db->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Cannot query ledger. Check the module upgrade.');
        }
        return $rows;
    }

    private function queue(int $limit): array
    {
        $now = time();
        $due = $now - 15;
        $expiry = "CASE WHEN JSON_VALID(payload) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.expires')) AS UNSIGNED) ELSE 0 END";
        $current = 'SELECT id_cart,mode,id_shop,id_customer,ref,0 AS history FROM `'._DB_PREFIX_."stapleport`
            WHERE state IN ('pending','confirming') AND checked <= $due";
        $urgent = $this->select($current." AND $expiry BETWEEN $now AND ".($now+180)
            ." ORDER BY checked,id_cart,mode LIMIT ".intdiv($limit, 2));
        $regular = $this->select($current." ORDER BY checked,id_cart,mode LIMIT $limit");
        $regular = array_values(array_filter($regular, static fn($item) => !in_array($item['ref'], array_column($urgent, 'ref'), true)));
        $cutoff = $now-172800;
        $next = $now-900;
        $old = $this->select('SELECT id_cart,mode,id_shop,id_customer,ref,checked,0 AS history FROM `'._DB_PREFIX_."stapleport`
            WHERE state='expired' AND checked <= $next AND $expiry >= $cutoff
            UNION ALL SELECT id_cart,mode,id_shop,id_customer,ref,checked,1 AS history FROM `"._DB_PREFIX_."stapleport_archive`
            WHERE state='expired' AND checked <= $next AND archived >= $cutoff ORDER BY checked,id_cart LIMIT 1");
        $queue = [];
        while ($urgent || $regular || $old) {
            foreach ([array_shift($urgent), array_shift($regular), array_shift($old)] as $item) {
                if ($item) {
                    $queue[$item['ref']] = $item;
                }
            }
        }
        return array_slice($queue, 0, $limit);
    }

    private function process(array $item): string
    {
        $history = (bool)$item['history'];
        $table = $history ? 'stapleport_archive' : 'stapleport';
        $where = Payment::filter($item)." AND ref='".pSQL($item['ref'])."'";
        $row = $this->db->getRow('SELECT * FROM `'._DB_PREFIX_."$table` WHERE $where", false);
        if (!$row || !in_array($row['state'], ['pending','confirming','expired'], true)
            || (int)$row['checked'] > time()-($row['state'] === 'expired' ? 900 : 15)) {
            return 'skipped';
        }
        if (!$this->db->update($table, ['checked'=>time()], $where) || $this->db->Affected_Rows() !== 1) {
            throw new RuntimeException('Ledger unavailable.');
        }
        $collect = new Collect($row['mode'] === 'test');
        $invoice = Payment::invoice($row, $collect);
        $payment = new Payment($this->module, $this->context, true);
        return $payment->settle($row, $invoice, null, $collect, $history);
    }

    public function run(int $limit): int
    {
        if ($limit < 3 || $limit > 50) {
            throw new RuntimeException('Choose a batch size from 3 to 50.');
        }
        $start = microtime(true);
        $counts = [];
        $code = 0;
        foreach ($this->queue($limit) as $item) {
            if (microtime(true)-$start >= 50 && array_sum($counts) >= 2) {
                break;
            }
            $id = (int)$item['id_cart'];
            $lock = 'stapleport_ps_'.$id;
            $result = 'busy';
            if ((int)$this->db->getValue("SELECT GET_LOCK('$lock', 0)", false) === 1) {
                try {
                    $result = $this->process($item);
                } catch (Throwable) {
                    $result = 'failed';
                    $code = 1;
                    fwrite(STDERR, "Check cart $id (".$item['mode']."). Retry or reconcile before fulfillment.\n");
                } finally {
                    $this->db->getValue("SELECT RELEASE_LOCK('$lock')", false);
                }
            }
            $counts[$result] = ($counts[$result] ?? 0)+1;
        }
        $review = $this->select("SELECT id_cart,mode FROM `"._DB_PREFIX_."stapleport` WHERE state='review'
            UNION SELECT id_cart,mode FROM `"._DB_PREFIX_."stapleport_archive` WHERE state='review' LIMIT 20");
        $stale = $this->select("SELECT id_cart,mode FROM `"._DB_PREFIX_."stapleport`
            WHERE (state IN ('pending','confirming') AND checked < ".(time()-300).")
            OR (state='confirming' AND checked < ".(time()-120).") ORDER BY checked LIMIT 20");
        echo json_encode(['batch'=>$counts,'review'=>$review,'overdue'=>$stale], JSON_THROW_ON_ERROR)."\n";
        return $code ?: (($review || $stale) ? 2 : 0);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $module = Module::getInstanceByName('stapleport');
        if (!$module instanceof Stapleport || !$module->id) {
            throw new RuntimeException();
        }
        $scanner = new StapleportScanner($module, Context::getContext());
        $db = Db::getInstance();
        $lock = 'stapleport_job_'.substr(hash('sha256', _DB_NAME_._DB_PREFIX_), 0, 32);
        if ((int)$db->getValue("SELECT GET_LOCK('$lock',0)", false) !== 1) {
            throw new RuntimeException();
        }
        try {
            $code = $scanner->run(isset($argv[1]) ? (int)$argv[1] : 15);
        } finally {
            $db->getValue("SELECT RELEASE_LOCK('$lock')", false);
        }
        exit($code);
    } catch (Throwable) {
        fwrite(STDERR, "Scan unavailable. Check installation, database, batch size and running jobs.\n");
        exit(1);
    }
}
