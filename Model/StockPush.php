<?php
declare(strict_types=1);

namespace Convertcart\Analytics\Model;

use Convertcart\Analytics\Helper\Data as DataHelper;
use Convertcart\Analytics\Logger\Logger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Pushes pending stock changes to ConvertCart.
 *
 * Database triggers on inventory tables write rows into
 * convertcart_stock_changes; this service flushes them per website,
 * computing live salable quantities and POSTing batches to the
 * ConvertCart webhook endpoint. Per-website progress is tracked in
 * convertcart_stock_changes_state so failures retry idempotently.
 */
class StockPush
{
    private const MAX_BATCH_ROWS = 500;
    private const MAX_BATCHES_PER_RUN = 4;
    private const FEED_RETENTION_DAYS = 7;
    private const REQUEST_TIMEOUT_SECONDS = 10;

    private const TABLE_CHANGES = 'convertcart_stock_changes';
    private const TABLE_STATE = 'convertcart_stock_changes_state';
    private const TABLE_SOURCE_ITEM = 'inventory_source_item';
    private const TABLE_STOCK_LINK = 'inventory_source_stock_link';
    private const TABLE_RESERVATION = 'inventory_reservation';
    private const TABLE_SALES_CHANNEL = 'inventory_stock_sales_channel';
    private const TABLE_PRODUCT = 'catalog_product_entity';

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;
    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;
    /**
     * @var DataHelper
     */
    protected $dataHelper;
    /**
     * @var Curl
     */
    protected $curl;
    /**
     * @var Logger
     */
    protected $logger;

    /**
     * StockPush constructor.
     *
     * @param ResourceConnection    $resourceConnection Resource connection
     * @param StoreManagerInterface $storeManager       Store manager
     * @param DataHelper            $dataHelper         Analytics helper
     * @param Curl                  $curl               HTTP client
     * @param Logger                $logger             Logger
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        StoreManagerInterface $storeManager,
        DataHelper $dataHelper,
        Curl $curl,
        Logger $logger
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->storeManager = $storeManager;
        $this->dataHelper = $dataHelper;
        $this->curl = $curl;
        $this->logger = $logger;
    }

    /**
     * Flush pending stock changes for every website.
     *
     * @return void
     */
    public function run(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $changesTable = $this->resourceConnection->getTableName(self::TABLE_CHANGES);
        $stateTable = $this->resourceConnection->getTableName(self::TABLE_STATE);
        if (!$connection->isTableExists($changesTable) || !$connection->isTableExists($stateTable)) {
            return;
        }
        if (!$this->msiTablesExist($connection)) {
            $this->logger->warning('Convertcart stock push skipped: MSI tables missing');
            return;
        }
        foreach ($this->storeManager->getWebsites() as $website) {
            try {
                $this->pushWebsite($website->getCode(), $connection);
            } catch (\Throwable $e) {
                $this->logger->error(
                    'Convertcart stock push failed for website ' . $website->getCode() . ': ' . $e->getMessage()
                );
            }
        }
        $this->cleanup($connection, $changesTable);
    }

    /**
     * Check that the MSI tables the push depends on exist.
     *
     * @param AdapterInterface $connection DB connection
     *
     * @return bool
     */
    private function msiTablesExist(AdapterInterface $connection): bool
    {
        $msiTables = [
            self::TABLE_SOURCE_ITEM,
            self::TABLE_STOCK_LINK,
            self::TABLE_RESERVATION,
            self::TABLE_SALES_CHANNEL,
        ];
        foreach ($msiTables as $table) {
            if (!$connection->isTableExists($this->resourceConnection->getTableName($table))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Flush pending changes for a single website, up to the batch cap.
     *
     * @param string            $websiteCode Website code
     * @param AdapterInterface  $connection  DB connection
     *
     * @return void
     */
    private function pushWebsite(string $websiteCode, AdapterInterface $connection): void
    {
        if (!$this->dataHelper->isPushEnabled($websiteCode)) {
            return;
        }
        $config = $this->dataHelper->getPushConfig($websiteCode);
        $missing = [];
        foreach (['domain_id', 'data_source_id', 'secret', 'endpoint'] as $key) {
            if (empty($config[$key])) {
                $missing[] = $key;
            }
        }
        if ($missing) {
            $this->logger->warning(
                'Convertcart stock push enabled but incomplete for website ' . $websiteCode
                . ': missing ' . implode(', ', $missing)
            );
            return;
        }
        $stockId = $this->resolveStockId($connection, $websiteCode);
        if ($stockId === null) {
            $this->logger->warning(
                'Convertcart stock push enabled for website ' . $websiteCode
                . ' but no stock is mapped to it'
            );
            return;
        }
        $changesTable = $this->resourceConnection->getTableName(self::TABLE_CHANGES);
        $stateTable = $this->resourceConnection->getTableName(self::TABLE_STATE);
        $lastId = $this->getCursor($connection, $stateTable, $websiteCode);
        for ($batch = 0; $batch < self::MAX_BATCHES_PER_RUN; $batch++) {
            // One row per SKU (latest event): pushes carry current state,
            // not deltas, so older rows for the same SKU are superseded.
            // Advancing the cursor to the batch's max id only skips rows
            // for SKUs that have a *later* event in a following batch.
            $rows = $connection->fetchAll(
                'SELECT sku, MAX(id) AS id, MAX(changed_at) AS changed_at FROM ' . $changesTable
                . ' WHERE id > ? AND stock_id = ? GROUP BY sku ORDER BY id LIMIT '
                . self::MAX_BATCH_ROWS,
                [$lastId, $stockId]
            );
            if (empty($rows)) {
                return;
            }
            $maxId = $this->pushBatch($connection, $websiteCode, $config, $stockId, $rows);
            if ($maxId === null) {
                return;
            }
            $this->saveCursor($connection, $stateTable, $websiteCode, $maxId);
            $lastId = $maxId;
            if (count($rows) < self::MAX_BATCH_ROWS) {
                return;
            }
        }
    }

    /**
     * Resolve the stock assigned to a website through its sales channel.
     *
     * @param AdapterInterface $connection  DB connection
     * @param string           $websiteCode Website code
     *
     * @return int|null
     */
    private function resolveStockId(AdapterInterface $connection, string $websiteCode): ?int
    {
        $table = $this->resourceConnection->getTableName(self::TABLE_SALES_CHANNEL);
        $stockId = $connection->fetchOne(
            "SELECT stock_id FROM {$table} WHERE type = 'website' AND code = ?",
            [$websiteCode]
        );
        return $stockId === false ? null : (int)$stockId;
    }

    /**
     * Read the per-website feed cursor.
     *
     * @param AdapterInterface $connection  DB connection
     * @param string           $stateTable  State table name
     * @param string           $websiteCode Website code
     *
     * @return int
     */
    private function getCursor(AdapterInterface $connection, string $stateTable, string $websiteCode): int
    {
        $lastId = $connection->fetchOne(
            "SELECT last_id FROM {$stateTable} WHERE website_code = ?",
            [$websiteCode]
        );
        return $lastId === false ? 0 : (int)$lastId;
    }

    /**
     * Persist the per-website feed cursor.
     *
     * @param AdapterInterface $connection  DB connection
     * @param string           $stateTable  State table name
     * @param string           $websiteCode Website code
     * @param int              $lastId      Last processed change id
     *
     * @return void
     */
    private function saveCursor(
        AdapterInterface $connection,
        string $stateTable,
        string $websiteCode,
        int $lastId
    ): void {
        $connection->query(
            "INSERT INTO {$stateTable} (website_code, last_id, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE last_id = VALUES(last_id), updated_at = NOW()",
            [$websiteCode, $lastId]
        );
    }

    /**
     * Compute salable quantities for a batch and POST them to ConvertCart.
     *
     * @param AdapterInterface $connection  DB connection
     * @param string           $websiteCode Website code
     * @param array            $config      Push config
     * @param int              $stockId     Stock id
     * @param array            $rows        Feed rows (id, sku, changed_at)
     *
     * @return int|null Max processed change id on success, null on failure
     */
    private function pushBatch(
        AdapterInterface $connection,
        string $websiteCode,
        array $config,
        int $stockId,
        array $rows
    ): ?int {
        $maxId = 0;
        $changedAt = null;
        $skus = [];
        foreach ($rows as $row) {
            $maxId = max($maxId, (int)$row['id']);
            $skus[$row['sku']] = true;
            if ($changedAt === null || strcmp((string)$row['changed_at'], $changedAt) > 0) {
                $changedAt = (string)$row['changed_at'];
            }
        }
        $entities = $this->resolveEntities($connection, array_keys($skus));
        $changes = $this->computeChanges(
            $connection,
            $stockId,
            $entities,
            !empty($config['push_quantity'])
        );
        if (empty($changes)) {
            return $maxId;
        }

        $payload = [
            'domainId' => $config['domain_id'],
            'dataSourceId' => $config['data_source_id'],
            'secret' => $config['secret'],
            'stockId' => $stockId,
            'changes' => $changes,
            'changedAt' => $changedAt,
        ];
        $body = json_encode($payload);
        if ($body === false) {
            $this->logger->error('Convertcart stock push failed: could not encode payload');
            return null;
        }
        $url = rtrim($config['endpoint'], '/')
            . '/webhook/data-warehouse/'
            . rawurlencode($config['domain_id']) . '/'
            . rawurlencode($config['data_source_id'])
            . '/magento2/product/stockChanged';

        $this->curl->setHeaders(['Content-Type' => 'application/json']);
        $this->curl->setTimeout(self::REQUEST_TIMEOUT_SECONDS);
        $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
        $this->curl->post($url, $body);

        $status = $this->curl->getStatus();
        if ($status < 200 || $status >= 300) {
            $this->logger->error(
                'Convertcart stock push failed for website ' . $websiteCode
                . ': HTTP ' . $status . ' changes=' . count($changes)
            );
            return null;
        }
        return $maxId;
    }

    /**
     * Map feed SKUs to sellable product entity ids, skipping parent types.
     *
     * @param AdapterInterface $connection DB connection
     * @param array            $skus       SKUs from the feed batch
     *
     * @return array sku => entity_id
     */
    private function resolveEntities(AdapterInterface $connection, array $skus): array
    {
        if (empty($skus)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($skus), '?'));
        $table = $this->resourceConnection->getTableName(self::TABLE_PRODUCT);
        $rows = $connection->fetchAll(
            "SELECT entity_id, sku FROM {$table}
             WHERE sku IN ({$in}) AND type_id NOT IN ('configurable', 'bundle', 'grouped')",
            $skus
        );
        $entities = [];
        foreach ($rows as $row) {
            $entities[$row['sku']] = (int)$row['entity_id'];
        }
        return $entities;
    }

    /**
     * Compute live salable quantity per SKU for the given stock.
     *
     * Source items linked to the stock contribute quantity only when
     * status = 1; reservations are append-only so their signed sum
     * self-compensates. This is exactly the number Magento's own
     * get-product-salable-quantity endpoint returns — manage_stock,
     * is_in_stock and the out-of-stock threshold (min_qty) gate
     * purchasability elsewhere and are intentionally not folded in.
     * The feed is stock-scoped, so every entity that reaches this method
     * belongs to this stock: SKUs with no source item left (deleted or
     * unassigned) are emitted with the reservation-adjusted remainder
     * rather than skipped, so a sold-out product cannot stay stale
     * upstream.
     *
     * @param AdapterInterface $connection      DB connection
     * @param int              $stockId         Stock id
     * @param array            $entities        sku => entity_id map
     * @param bool             $includeQuantity Also emit physical source quantity
     *
     * @return array changes list for the push payload
     */
    private function computeChanges(
        AdapterInterface $connection,
        int $stockId,
        array $entities,
        bool $includeQuantity = false
    ): array {
        if (empty($entities)) {
            return [];
        }
        $skus = array_keys($entities);
        $in = implode(',', array_fill(0, count($skus), '?'));

        $sourceTable = $this->resourceConnection->getTableName(self::TABLE_SOURCE_ITEM);
        $linkTable = $this->resourceConnection->getTableName(self::TABLE_STOCK_LINK);
        $srcRows = $connection->fetchAll(
            "SELECT isi.sku, COALESCE(SUM(IF(isi.status = 1, isi.quantity, 0)), 0) AS src_qty
             FROM {$sourceTable} isi
             JOIN {$linkTable} sslink
               ON sslink.source_code = isi.source_code AND sslink.stock_id = ?
             WHERE isi.sku IN ({$in})
             GROUP BY isi.sku",
            array_merge([$stockId], $skus)
        );

        $reservationTable = $this->resourceConnection->getTableName(self::TABLE_RESERVATION);
        $rsvRows = $connection->fetchAll(
            "SELECT sku, COALESCE(SUM(quantity), 0) AS rsv_qty
             FROM {$reservationTable}
             WHERE stock_id = ? AND sku IN ({$in})
             GROUP BY sku",
            array_merge([$stockId], $skus)
        );

        $srcMap = [];
        foreach ($srcRows as $row) {
            $srcMap[$row['sku']] = (float)$row['src_qty'];
        }
        $rsvMap = [];
        foreach ($rsvRows as $row) {
            $rsvMap[$row['sku']] = (float)$row['rsv_qty'];
        }
        $changes = [];
        foreach ($entities as $sku => $entityId) {
            $change = [
                'id' => $entityId,
                'sku' => $sku,
                'salableQuantity' => ($srcMap[$sku] ?? 0.0) + ($rsvMap[$sku] ?? 0.0),
            ];
            if ($includeQuantity) {
                $change['quantity'] = $srcMap[$sku] ?? 0.0;
            }
            $changes[] = $change;
        }
        return $changes;
    }

    /**
     * Delete feed rows older than the retention window.
     *
     * @param AdapterInterface $connection   DB connection
     * @param string           $changesTable Feed table name
     *
     * @return void
     */
    private function cleanup(AdapterInterface $connection, string $changesTable): void
    {
        try {
            $connection->query(
                "DELETE FROM {$changesTable} WHERE changed_at < NOW() - INTERVAL "
                . self::FEED_RETENTION_DAYS . ' DAY'
            );
        } catch (\Throwable $e) {
            $this->logger->error('Convertcart stock_changes cleanup failed: ' . $e->getMessage());
        }
    }
}
