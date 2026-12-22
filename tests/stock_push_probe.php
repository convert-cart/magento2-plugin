<?php
/**
 * Scratch verification harness for Model\StockPush — namespace-shadowed fakes.
 * Not a shipped test; lives in gitignored tests/.
 * Run: php tests/stock_push_probe.php  (requires the real Model/StockPush.php beside it)
 */

declare(strict_types=1);

namespace Magento\Framework\DB\Adapter {
    interface AdapterInterface
    {
    }
}

namespace Magento\Framework\App {
    class ResourceConnection
    {
        /** @var \FakeAdapter */
        public $adapter;

        public function __construct(\FakeAdapter $adapter)
        {
            $this->adapter = $adapter;
        }

        public function getConnection()
        {
            return $this->adapter;
        }

        public function getTableName($name)
        {
            return $name;
        }
    }
}

namespace Magento\Store\Model {
    interface StoreManagerInterface
    {
        public function getWebsites();
    }

    class Website
    {
        /** @var string */
        private $code;

        public function __construct(string $code)
        {
            $this->code = $code;
        }

        public function getCode()
        {
            return $this->code;
        }
    }

    class StoreManager implements StoreManagerInterface
    {
        /** @var Website[] */
        public $websites = [];

        public function getWebsites()
        {
            return $this->websites;
        }
    }
}

namespace Magento\Framework\HTTP\Client {
    class Curl
    {
        /** @var array */
        public $calls = [];
        /** @var int */
        public $status = 200;
        /** @var array */
        public $headers = [];
        /** @var int */
        public $timeout = 0;
        /** @var array */
        public $options = [];

        public function setHeaders($headers)
        {
            $this->headers = $headers;
        }

        public function setTimeout($value)
        {
            $this->timeout = $value;
        }

        public function setOption($name, $value)
        {
            $this->options[$name] = $value;
        }

        public function post($uri, $params)
        {
            $this->calls[] = ['url' => $uri, 'body' => $params];
        }

        public function getStatus()
        {
            return $this->status;
        }
    }
}

namespace Convertcart\Analytics\Helper {
    class Data
    {
        /** @var array website_code => config */
        public $configs = [];

        public function isPushEnabled(string $websiteCode): bool
        {
            return !empty($this->configs[$websiteCode]['enabled']);
        }

        public function getPushConfig(string $websiteCode): array
        {
            $c = isset($this->configs[$websiteCode]) ? $this->configs[$websiteCode] : [];
            return [
                'domain_id' => isset($c['domain_id']) ? $c['domain_id'] : null,
                'data_source_id' => isset($c['data_source_id']) ? $c['data_source_id'] : null,
                'secret' => isset($c['secret']) ? $c['secret'] : null,
                'endpoint' => isset($c['endpoint']) ? $c['endpoint'] : null,
                'push_quantity' => !empty($c['push_quantity']),
            ];
        }
    }
}

namespace Convertcart\Analytics\Logger {
    class Logger
    {
        /** @var array */
        public $errors = [];
        /** @var array */
        public $debugs = [];

        public function error($message, array $context = [])
        {
            $this->errors[] = $message;
        }

        public function debug($message, array $context = [])
        {
            $this->debugs[] = $message;
        }

        public function info($message, array $context = [])
        {
        }
    }
}

namespace {
    class FakeAdapter implements \Magento\Framework\DB\Adapter\AdapterInterface
    {
        /** @var array */
        public $tables = [
            'convertcart_stock_changes',
            'convertcart_stock_changes_state',
            'inventory_source_item',
            'inventory_source_stock_link',
            'inventory_reservation',
            'inventory_stock_sales_channel',
            'catalog_product_entity',
        ];
        /** @var array id => row */
        public $feed = [];
        /** @var array website_code => last_id */
        public $state = [];
        /** @var array sku => ['entity_id'=>int,'type_id'=>string] */
        public $entities = [];
        /** @var array website_code => stock_id */
        public $salesChannel = [];
        /** @var array raw source items: sku, source_code, quantity, status */
        public $sourceItems = [];
        /** @var array raw stock links: source_code, stock_id */
        public $stockLinks = [];
        /** @var array raw reservations: sku, stock_id, quantity */
        public $reservations = [];
        /** @var array write queries log */
        public $writes = [];
        /** @var array */
        public $deletedIds = [];

        public function isTableExists($table)
        {
            return in_array($table, $this->tables, true);
        }

        public function fetchOne($sql, $bind = [])
        {
            if (strpos($sql, 'last_id FROM convertcart_stock_changes_state') !== false) {
                $code = $bind[0];
                return isset($this->state[$code]) ? $this->state[$code] : false;
            }
            if (strpos($sql, 'stock_id FROM inventory_stock_sales_channel') !== false) {
                $code = $bind[0];
                return isset($this->salesChannel[$code]) ? $this->salesChannel[$code] : false;
            }
            return false;
        }

        public function fetchAll($sql, $bind = [])
        {
            if (strpos($sql, 'FROM convertcart_stock_changes ') !== false) {
                $lastId = (int)$bind[0];
                $stockId = (int)$bind[1];
                $latest = [];
                foreach ($this->feed as $r) {
                    if ((int)$r['id'] <= $lastId || (int)$r['stock_id'] !== $stockId) {
                        continue;
                    }
                    $sku = $r['sku'];
                    if (!isset($latest[$sku]) || (int)$r['id'] > (int)$latest[$sku]['id']) {
                        $latest[$sku] = $r;
                    }
                }
                $rows = array_values($latest);
                usort($rows, function ($a, $b) {
                    return (int)$a['id'] <=> (int)$b['id'];
                });
                return array_slice($rows, 0, 500);
            }
            if (strpos($sql, 'FROM catalog_product_entity') !== false) {
                $skus = array_slice($bind, 0, count($bind));
                $out = [];
                foreach ($skus as $sku) {
                    if (isset($this->entities[$sku])
                        && !in_array($this->entities[$sku]['type_id'], ['configurable', 'bundle', 'grouped'], true)
                    ) {
                        $out[] = ['entity_id' => $this->entities[$sku]['entity_id'], 'sku' => $sku];
                    }
                }
                return $out;
            }
            if (strpos($sql, 'inventory_source_item') !== false && strpos($sql, 'GROUP BY') !== false) {
                return $this->computeSourceSums($bind);
            }
            if (strpos($sql, 'FROM inventory_reservation') !== false && strpos($sql, 'GROUP BY') !== false) {
                return $this->computeReservationSums($bind);
            }
            return [];
        }

        public function query($sql, $bind = [])
        {
            $this->writes[] = $sql;
            if (strpos($sql, 'INSERT INTO convertcart_stock_changes_state') !== false) {
                $this->state[$bind[0]] = (int)$bind[1];
            }
            if (strpos($sql, 'DELETE FROM convertcart_stock_changes') !== false) {
                $cutoff = strtotime('-7 days');
                foreach ($this->feed as $id => $row) {
                    if (strtotime($row['changed_at']) < $cutoff) {
                        unset($this->feed[$id]);
                        $this->deletedIds[] = $id;
                    }
                }
            }
            return 1;
        }

        private function computeSourceSums(array $bind)
        {
            $stockId = (int)$bind[0];
            $skus = array_slice($bind, 1);
            $links = [];
            foreach ($this->stockLinks as $l) {
                if ((int)$l['stock_id'] === $stockId) {
                    $links[$l['source_code']] = true;
                }
            }
            $sums = [];
            foreach ($this->sourceItems as $item) {
                if (!in_array($item['sku'], $skus, true) || !isset($links[$item['source_code']])) {
                    continue;
                }
                if (!isset($sums[$item['sku']])) {
                    $sums[$item['sku']] = 0.0;
                }
                if ((int)$item['status'] === 1) {
                    $sums[$item['sku']] += (float)$item['quantity'];
                }
            }
            $out = [];
            foreach ($sums as $sku => $qty) {
                $out[] = ['sku' => $sku, 'src_qty' => $qty];
            }
            return $out;
        }

        private function computeReservationSums(array $bind)
        {
            $stockId = (int)$bind[0];
            $skus = array_slice($bind, 1);
            $sums = [];
            foreach ($this->reservations as $r) {
                if ((int)$r['stock_id'] === $stockId && in_array($r['sku'], $skus, true)) {
                    $sums[$r['sku']] = isset($sums[$r['sku']]) ? $sums[$r['sku']] + (float)$r['quantity'] : (float)$r['quantity'];
                }
            }
            $out = [];
            foreach ($sums as $sku => $qty) {
                $out[] = ['sku' => $sku, 'rsv_qty' => $qty];
            }
            return $out;
        }
    }

    class FakeWebsiteList implements \IteratorAggregate
    {
        private $items;

        public function __construct(array $items)
        {
            $this->items = $items;
        }

        public function getIterator()
        {
            return new \ArrayIterator($this->items);
        }
    }

    // ---- include the real class under test ----
    require __DIR__ . '/../Model/StockPush.php';

    function feedRow($id, $sku, $stockId = 1, $changedAt = '2026-12-07 10:00:00')
    {
        return ['id' => $id, 'sku' => $sku, 'stock_id' => $stockId, 'changed_at' => $changedAt];
    }

    $failures = 0;
    function check($label, $cond)
    {
        global $failures;
        if ($cond) {
            echo "PASS  $label\n";
        } else {
            $failures++;
            echo "FAIL  $label\n";
        }
    }

    // ============ Scenario A: two websites, different stocks ============
    $adapter = new FakeAdapter();
    $adapter->salesChannel = ['base' => 1, 'beta2' => 2];
    $adapter->entities = [
        'skuA' => ['entity_id' => 101, 'type_id' => 'simple'],
        'skuB' => ['entity_id' => 102, 'type_id' => 'simple'],
        'skuC' => ['entity_id' => 103, 'type_id' => 'simple'],
        'skuD' => ['entity_id' => 104, 'type_id' => 'configurable'], // parent — filtered
        'skuF' => ['entity_id' => 106, 'type_id' => 'simple'],
        // skuE deliberately absent — deleted product
    ];
    $adapter->stockLinks = [
        ['source_code' => 'src1', 'stock_id' => 1],
        ['source_code' => 'src2', 'stock_id' => 2],
        ['source_code' => 'src3', 'stock_id' => 1],
        ['source_code' => 'src4', 'stock_id' => 2],
    ];
    $adapter->sourceItems = [
        // skuA: stock1 only, qty 10 status1
        ['sku' => 'skuA', 'source_code' => 'src1', 'quantity' => 10, 'status' => 1],
        // skuB: stock2 only, qty 20 status1 + one status0 item (still member, contributes 0)
        ['sku' => 'skuB', 'source_code' => 'src2', 'quantity' => 20, 'status' => 1],
        ['sku' => 'skuB', 'source_code' => 'src2b', 'quantity' => 5, 'status' => 0],
        // skuC: member of BOTH stocks — src3->stock1 qty4, src4->stock2 qty7
        ['sku' => 'skuC', 'source_code' => 'src3', 'quantity' => 4, 'status' => 1],
        ['sku' => 'skuC', 'source_code' => 'src4', 'quantity' => 7, 'status' => 1],
        // skuF: stock1 member but ALL status=0 → src_qty 0; reservation -3 → salable -3
        ['sku' => 'skuF', 'source_code' => 'src3', 'quantity' => 9, 'status' => 0],
    ];
    // add link for src2b? src2b not in links → its status0 item ignored anyway (not linked)
    $adapter->stockLinks[] = ['source_code' => 'src2b', 'stock_id' => 2];
    $adapter->reservations = [
        ['sku' => 'skuA', 'stock_id' => 1, 'quantity' => -2],
        ['sku' => 'skuC', 'stock_id' => 1, 'quantity' => -1],
        ['sku' => 'skuC', 'stock_id' => 2, 'quantity' => -3],
        ['sku' => 'skuF', 'stock_id' => 1, 'quantity' => -3],
        ['sku' => 'skuB', 'stock_id' => 1, 'quantity' => -9], // wrong stock — must NOT count for stock1
    ];
    // Feed rows are stamped per stock by the triggers — skuC lives in both
    // stocks so it produces one row per stock (rows 3 and 8).
    $adapter->feed = [
        1 => feedRow(1, 'skuA', 1),
        2 => feedRow(2, 'skuB', 2),
        3 => feedRow(3, 'skuC', 1),
        4 => feedRow(4, 'skuD', 1),   // configurable parent — filtered
        5 => feedRow(5, 'skuE', 1),   // no entity — deleted
        6 => feedRow(6, 'skuF', 1),
        7 => feedRow(7, 'skuA', 1),   // duplicate sku — dedupe check
        8 => feedRow(8, 'skuC', 2),   // same sku, stock2's own feed row
    ];

    $configs = [
        'base' => ['enabled' => 1, 'domain_id' => 'dom1', 'data_source_id' => 'ds1', 'secret' => 'sec1', 'endpoint' => 'https://d4.example.com', 'push_quantity' => 1],
        'beta2' => ['enabled' => 1, 'domain_id' => 'dom2', 'data_source_id' => 'ds2', 'secret' => 'sec2', 'endpoint' => 'https://beta.example.com/', 'push_quantity' => 0],
        'gamma' => ['enabled' => 0, 'domain_id' => 'dom3', 'data_source_id' => 'ds3', 'secret' => 'sec3', 'endpoint' => 'https://x.example.com'],
    ];
    $websites = [
        new \Magento\Store\Model\Website('base'),
        new \Magento\Store\Model\Website('beta2'),
        new \Magento\Store\Model\Website('gamma'),
    ];

    $rc = new \Magento\Framework\App\ResourceConnection($adapter);
    $sm = new \Magento\Store\Model\StoreManager();
    $sm->websites = $websites;
    $helper = new \Convertcart\Analytics\Helper\Data();
    $helper->configs = $configs;
    $curl = new \Magento\Framework\HTTP\Client\Curl();
    $curl->status = 200;
    $logger = new \Convertcart\Analytics\Logger\Logger();
    $push = new \Convertcart\Analytics\Model\StockPush($rc, $sm, $helper, $curl, $logger);
    $push->run();

    check('A: two POSTs (base + beta2, gamma disabled)', count($curl->calls) === 2);

    $baseCall = null;
    $betaCall = null;
    foreach ($curl->calls as $call) {
        $payload = json_decode($call['body'], true);
        if ($payload['domainId'] === 'dom1') {
            $baseCall = $payload;
            check('A: base url', strpos($call['url'], 'https://d4.example.com/webhook/data-warehouse/dom1/ds1/magento2/product/stockChanged') === 0);
        }
        if ($payload['domainId'] === 'dom2') {
            $betaCall = $payload;
            check('A: beta url (trailing slash trimmed)', strpos($call['url'], 'https://beta.example.com/webhook/data-warehouse/dom2/ds2/magento2/product/stockChanged') === 0);
        }
    }
    check('A: base payload found', $baseCall !== null);
    check('A: beta payload found', $betaCall !== null);

    if ($baseCall) {
        $bySku = [];
        foreach ($baseCall['changes'] as $c) {
            $bySku[$c['sku']] = $c;
        }
        check('A: base stockId=1', $baseCall['stockId'] === 1);
        check('A: base secret', $baseCall['secret'] === 'sec1');
        check('A: base has skuA', isset($bySku['skuA']));
        check('A: base skuA qty = 10-2 = 8', isset($bySku['skuA']) && abs($bySku['skuA']['salableQuantity'] - 8.0) < 0.001);
        check('A: base skuA id = entity 101', isset($bySku['skuA']) && $bySku['skuA']['id'] === 101);
        check('A: base has skuC = 4-1 = 3 (stock1 reservations only)', isset($bySku['skuC']) && abs($bySku['skuC']['salableQuantity'] - 3.0) < 0.001);
        check('A: base has skuF = 0-3 = -3 (status0 member, negative)', isset($bySku['skuF']) && abs($bySku['skuF']['salableQuantity'] - (-3.0)) < 0.001);
        check('A: base skuA quantity = 10 (physical, toggle on)', isset($bySku['skuA']) && isset($bySku['skuA']['quantity']) && abs($bySku['skuA']['quantity'] - 10.0) < 0.001);
        check('A: base skuF quantity = 0 (status0 contributes 0)', isset($bySku['skuF']) && isset($bySku['skuF']['quantity']) && abs($bySku['skuF']['quantity']) < 0.001);
        check('A: base excludes skuB (stock2 only)', !isset($bySku['skuB']));
        check('A: base excludes skuD (configurable)', !isset($bySku['skuD']));
        check('A: base excludes skuE (deleted)', !isset($bySku['skuE']));
        check('A: base change count = 3', count($baseCall['changes']) === 3);
        check('A: changedAt present', !empty($baseCall['changedAt']));
    }
    if ($betaCall) {
        $bySku = [];
        foreach ($betaCall['changes'] as $c) {
            $bySku[$c['sku']] = $c;
        }
        check('A: beta stockId=2', $betaCall['stockId'] === 2);
        check('A: beta skuB = 20 (status0 item contributes 0)', isset($bySku['skuB']) && abs($bySku['skuB']['salableQuantity'] - 20.0) < 0.001);
        check('A: beta skuC = 7-3 = 4 (stock2)', isset($bySku['skuC']) && abs($bySku['skuC']['salableQuantity'] - 4.0) < 0.001);
        check('A: beta excludes skuA (stock1 only)', !isset($bySku['skuA']));
        check('A: beta excludes skuF', !isset($bySku['skuF']));
        check('A: beta change count = 2', count($betaCall['changes']) === 2);
        check('A: beta does NOT see stock1 reservation (-9 on skuB ignored)', abs($bySku['skuB']['salableQuantity'] - 20.0) < 0.001);
        check('A: beta quantity key absent (toggle off)', !isset($bySku['skuB']['quantity']) && !isset($bySku['skuC']['quantity']));
    }
    check('A: cursors advanced base=7 beta2=8', $adapter->state['base'] === 7 && $adapter->state['beta2'] === 8);
    check('A: gamma has no state row', !isset($adapter->state['gamma']));
    check('A: no errors logged', count($logger->errors) === 0);

    // ============ Scenario B: second run sends nothing (cursor) ============
    $curl->calls = [];
    $push->run();
    check('B: idle run sends nothing', count($curl->calls) === 0);

    // ============ Scenario C: HTTP 500 -> cursor held, retry works ============
    // row 9 is skuA stamped stock1: base attempts POST and fails;
    // beta2 never sees it (feed is stock-scoped) -> cursor simply stays.
    $adapter->feed[9] = feedRow(9, 'skuA', 1, '2026-12-07 10:05:00');
    $curl->status = 500;
    $curl->calls = [];
    $push->run();
    check('C: failed run -> only base attempted POST', count($curl->calls) === 1);
    check('C: base cursor NOT advanced', $adapter->state['base'] === 7);
    check('C: beta2 cursor unchanged (stock1 row invisible)', $adapter->state['beta2'] === 8);
    check('C: error logged', count($logger->errors) > 0);

    $curl->status = 200;
    $curl->calls = [];
    $push->run();
    check('C: retry -> base cursor=9', $adapter->state['base'] === 9);
    check('C: retry sends 1 POST (base only)', count($curl->calls) === 1);
    $retryPayload = json_decode($curl->calls[0]['body'], true);
    check('C: retry changes count = 1', isset($retryPayload['changes']) && count($retryPayload['changes']) === 1);

    // ============ Scenario D: feed rows only for unresolvable skus -> cursor advances, no POST ============
    $adapter->feed[10] = feedRow(10, 'skuGhost', 1);
    $curl->calls = [];
    $push->run();
    check('D: ghost sku -> cursor advanced to 10', $adapter->state['base'] === 10);
    check('D: ghost sku -> no POST sent', count($curl->calls) === 0);

    // ============ Scenario E1: backlog dedupe — 501 raw rows, 1 SKU ============
    // Bulk imports write many rows per SKU; SQL dedupe collapses them so the
    // batch limit applies to distinct SKUs, not raw rows.
    $adapter->feed = [];
    $adapter->state = [];
    for ($i = 1; $i <= 501; $i++) {
        $adapter->feed[$i] = feedRow($i, 'skuA', 1, '2026-12-07 11:00:00');
    }
    $adapter->entities = ['skuA' => ['entity_id' => 101, 'type_id' => 'simple']];
    $curl->calls = [];
    $push->run();
    $basePosts = 0;
    foreach ($curl->calls as $call) {
        $p = json_decode($call['body'], true);
        if ($p['domainId'] === 'dom1') {
            $basePosts++;
        }
    }
    check('E1: 501 rows for 1 sku -> 1 POST (deduped)', $basePosts === 1);
    check('E1: cursor = 501 (all rows covered)', $adapter->state['base'] === 501);

    // ============ Scenario E2: 501 distinct SKUs -> still batches at 500 ============
    $adapter->feed = [];
    $adapter->state = [];
    $adapter->entities = [];
    for ($i = 1; $i <= 501; $i++) {
        $adapter->entities['skuT' . $i] = ['entity_id' => 5000 + $i, 'type_id' => 'simple'];
        $adapter->feed[$i] = feedRow($i, 'skuT' . $i, 1, '2026-12-07 11:00:00');
    }
    $curl->calls = [];
    $push->run();
    $basePosts = 0;
    foreach ($curl->calls as $call) {
        $p = json_decode($call['body'], true);
        if ($p['domainId'] === 'dom1') {
            $basePosts++;
        }
    }
    check('E2: 501 distinct skus -> 2 batches for base', $basePosts === 2);
    check('E2: cursor = 501', $adapter->state['base'] === 501);

    // ============ Scenario F: non-MSI store -> early return ============
    $adapter2 = new FakeAdapter();
    $adapter2->tables = ['convertcart_stock_changes', 'convertcart_stock_changes_state', 'catalog_product_entity']; // no MSI tables
    $adapter2->feed[1] = feedRow(1, 'skuA', 1);
    $adapter2->salesChannel = ['base' => 1];
    $rc2 = new \Magento\Framework\App\ResourceConnection($adapter2);
    $sm2 = new \Magento\Store\Model\StoreManager();
    $sm2->websites = [new \Magento\Store\Model\Website('base')];
    $helper2 = new \Convertcart\Analytics\Helper\Data();
    $helper2->configs = ['base' => ['enabled' => 1, 'domain_id' => 'd', 'data_source_id' => 'ds', 'secret' => 's', 'endpoint' => 'https://e.com']];
    $curl2 = new \Magento\Framework\HTTP\Client\Curl();
    $logger2 = new \Convertcart\Analytics\Logger\Logger();
    $push2 = new \Convertcart\Analytics\Model\StockPush($rc2, $sm2, $helper2, $curl2, $logger2);
    $push2->run();
    check('F: non-MSI -> no POST, debug logged', count($curl2->calls) === 0 && count($logger2->debugs) > 0);

    // ============ Scenario G: cleanup deletes old rows ============
    $adapter->feed[600] = feedRow(600, 'skuA', 1, '2020-01-01 00:00:00'); // ancient
    $adapter->feed[601] = feedRow(601, 'skuA', 1, '2026-12-07 12:00:00'); // fresh
    $curl->calls = [];
    $push->run();
    check('G: cleanup removed ancient row 600', !isset($adapter->feed[600]));
    check('G: cleanup kept fresh row 601', isset($adapter->feed[601]));

    // ============ Scenario H: sold-out SKU -> zero-emit (F1 fix) ============
    // skuG has a stock1-stamped feed row, an open reservation, and NO source
    // items left (all deleted/unassigned): the stock-scoped feed lets us push
    // 0 + rsv instead of silently skipping, so CC can't show stale stock.
    $adapter->entities['skuG'] = ['entity_id' => 107, 'type_id' => 'simple'];
    $adapter->entities['skuH'] = ['entity_id' => 108, 'type_id' => 'simple'];
    $adapter->reservations[] = ['sku' => 'skuG', 'stock_id' => 1, 'quantity' => -1];
    $adapter->feed[602] = feedRow(602, 'skuG', 1);
    $adapter->feed[603] = feedRow(603, 'skuH', 1);
    $curl->calls = [];
    $push->run();
    $hBase = null;
    foreach ($curl->calls as $call) {
        $p = json_decode($call['body'], true);
        if ($p['domainId'] === 'dom1') {
            $hBase = $p;
        }
    }
    check('H: base POST sent', $hBase !== null);
    if ($hBase) {
        $bySku = [];
        foreach ($hBase['changes'] as $c) {
            $bySku[$c['sku']] = $c;
        }
        check('H: sold-out skuG pushed = 0-1 = -1', isset($bySku['skuG']) && abs($bySku['skuG']['salableQuantity'] - (-1.0)) < 0.001);
        check('H: source-less skuH pushed = 0', isset($bySku['skuH']) && abs($bySku['skuH']['salableQuantity']) < 0.001);
        check('H: skuG physical qty = 0', isset($bySku['skuG']['quantity']) && abs($bySku['skuG']['quantity']) < 0.001);
        check('H: changes count = 2', count($hBase['changes']) === 2);
    }
    check('H: cursor = 603', $adapter->state['base'] === 603);

    echo "\n" . ($failures === 0 ? "ALL CHECKS PASSED" : "$failures CHECK(S) FAILED") . "\n";
    exit($failures === 0 ? 0 : 1);
}
