<?php
declare(strict_types=1);
namespace Convertcart\Analytics\Setup;

use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\InstallSchemaInterface;
use Psr\Log\LoggerInterface;

class InstallSchema implements InstallSchemaInterface
{
    /**
     * Logger instance
     *
     * @var LoggerInterface
     */
    protected $logger;
    /**
     * InstallSchema constructor.
     *
     * @param LoggerInterface $logger Logger
     */
    public function __construct(
        LoggerInterface $logger
    ) {
        $this->logger = $logger;
    }
    /**
     * Create table and triggers
     *
     * @param SchemaSetupInterface $setup Schema setup
     * @param ModuleContextInterface $context Module context
     *
     * @return void
     *
     * @throws LocalizedException
     */
    public function install(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        try {
            $conn = $setup->getConnection();
            $tableName = $setup->getTable('convertcart_sync_activity');
            if (!$conn->isTableExists($tableName)) {
                $this->logger->info("Convertcart_Analytics: Creating table: {$tableName}");
                $table = $conn->newTable($tableName)
                    ->addColumn(
                        'id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned' => true, 'nullable' => false, 'auto_increment' => true, 'primary' => true],
                        'ID'
                    )
                    ->addColumn(
                        'item_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['nullable' => false],
                        'Item ID'
                    )
                    ->addColumn(
                        'type',
                        Table::TYPE_TEXT,
                        55,
                        ['nullable' => false],
                        'Type'
                    )
                    ->addColumn(
                        'created_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT],
                        'Created At'
                    )
                    ->setComment('Convertcart Sync Activity Table')
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
                $this->logger->info("Convertcart_Analytics: Table created successfully.");
            } else {
                $this->logger->info("Convertcart_Analytics: Table already exists.");
            }

            $stockChangesTable = $setup->getTable('convertcart_stock_changes');
            if (!$conn->isTableExists($stockChangesTable)) {
                $this->logger->info("Convertcart_Analytics: Creating table: {$stockChangesTable}");
                $table = $conn->newTable($stockChangesTable)
                    ->addColumn(
                        'id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned' => true, 'nullable' => false, 'auto_increment' => true, 'primary' => true],
                        'ID'
                    )
                    ->addColumn(
                        'sku',
                        Table::TYPE_TEXT,
                        64,
                        ['nullable' => false],
                        'SKU'
                    )
                    ->addColumn(
                        'product_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned' => true, 'nullable' => true],
                        'Product ID'
                    )
                    ->addColumn(
                        'stock_id',
                        Table::TYPE_SMALLINT,
                        null,
                        ['unsigned' => true, 'nullable' => true],
                        'Stock ID'
                    )
                    ->addColumn(
                        'changed_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT],
                        'Changed At'
                    )
                    ->addIndex(
                        $setup->getIdxName('convertcart_stock_changes', ['changed_at']),
                        ['changed_at']
                    )
                    ->setComment('Convertcart Stock Changes Feed')
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
            }

            $stockChangesStateTable = $setup->getTable('convertcart_stock_changes_state');
            if (!$conn->isTableExists($stockChangesStateTable)) {
                $this->logger->info("Convertcart_Analytics: Creating table: {$stockChangesStateTable}");
                $table = $conn->newTable($stockChangesStateTable)
                    ->addColumn(
                        'website_code',
                        Table::TYPE_TEXT,
                        64,
                        ['nullable' => false, 'primary' => true],
                        'Website Code'
                    )
                    ->addColumn(
                        'last_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned' => true, 'nullable' => false, 'default' => 0],
                        'Last Processed Change ID'
                    )
                    ->addColumn(
                        'updated_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT],
                        'Updated At'
                    )
                    ->setComment('Convertcart Stock Changes Push State')
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
            }

            $triggers = [
                'update_cpe_after_insert_catalog_product_entity_decimal' => "
                    CREATE TRIGGER update_cpe_after_insert_catalog_product_entity_decimal
                    AFTER INSERT ON " . $setup->getTable('catalog_product_entity_decimal') . "
                    FOR EACH ROW
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.entity_id;",
                'update_cpe_after_update_catalog_product_entity_decimal' => "
                    CREATE TRIGGER update_cpe_after_update_catalog_product_entity_decimal
                    AFTER UPDATE ON " . $setup->getTable('catalog_product_entity_decimal') . "
                    FOR EACH ROW
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.entity_id;",
                'update_cpe_after_insert_catalog_inventory_stock_item' => "
                    CREATE TRIGGER update_cpe_after_insert_catalog_inventory_stock_item
                    AFTER INSERT ON " . $setup->getTable('cataloginventory_stock_item') . "
                    FOR EACH ROW
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.product_id;",
                'update_cpe_after_update_catalog_inventory_stock_item' => "
                    CREATE TRIGGER update_cpe_after_update_catalog_inventory_stock_item
                    AFTER UPDATE ON " . $setup->getTable('cataloginventory_stock_item') . "
                    FOR EACH ROW
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.product_id;",
                'update_cpe_after_insert_inventory_source_item' => "
                    CREATE TRIGGER update_cpe_after_insert_inventory_source_item
                    AFTER INSERT ON " . $setup->getTable('inventory_source_item') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $setup->getTable('catalog_product_entity') . " AS parent
                        INNER JOIN " . $setup->getTable('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $setup->getTable('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END",
                'update_cpe_after_update_inventory_source_item' => "
                    CREATE TRIGGER update_cpe_after_update_inventory_source_item
                    AFTER UPDATE ON " . $setup->getTable('inventory_source_item') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $setup->getTable('catalog_product_entity') . " AS parent
                        INNER JOIN " . $setup->getTable('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $setup->getTable('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END",
                'update_cpe_after_insert_inventory_reservation' => "
                    CREATE TRIGGER update_cpe_after_insert_inventory_reservation
                    AFTER INSERT ON " . $setup->getTable('inventory_reservation') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $setup->getTable('catalog_product_entity') . " AS parent
                        INNER JOIN " . $setup->getTable('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $setup->getTable('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $setup->getTable('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END"
            ];

            foreach ($triggers as $triggerName => $triggerSql) {
                $triggerExists = $conn->fetchOne(
                    "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS 
                     WHERE TRIGGER_NAME = :trigger_name AND TRIGGER_SCHEMA = DATABASE()",
                    ['trigger_name' => $triggerName]
                );
                if (!$triggerExists) {
                    try {
                        $conn->getConnection()->exec($triggerSql);
                    } catch (\Exception $e) {
                        throw $e;
                    }
                }
            }

            $sourceItemTable = $setup->getTable('inventory_source_item');
            $stockLinkTable = $setup->getTable('inventory_source_stock_link');
            $feedTriggers = [
                [
                    'name' => 'cc_stock_changes_after_insert_inventory_source_item',
                    'table' => 'inventory_source_item',
                    'deps' => ['inventory_source_stock_link'],
                    'timing' => 'INSERT',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        SELECT NEW.sku, sslink.stock_id, NOW()
                        FROM {$stockLinkTable} sslink
                        WHERE sslink.source_code = NEW.source_code"
                ],
                [
                    'name' => 'cc_stock_changes_after_update_inventory_source_item',
                    'table' => 'inventory_source_item',
                    'deps' => ['inventory_source_stock_link'],
                    'timing' => 'UPDATE',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        SELECT NEW.sku, sslink.stock_id, NOW()
                        FROM {$stockLinkTable} sslink
                        WHERE sslink.source_code = NEW.source_code"
                ],
                [
                    'name' => 'cc_stock_changes_after_delete_inventory_source_item',
                    'table' => 'inventory_source_item',
                    'deps' => ['inventory_source_stock_link'],
                    'timing' => 'DELETE',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        SELECT OLD.sku, sslink.stock_id, NOW()
                        FROM {$stockLinkTable} sslink
                        WHERE sslink.source_code = OLD.source_code"
                ],
                [
                    'name' => 'cc_stock_changes_after_insert_inventory_reservation',
                    'table' => 'inventory_reservation',
                    'deps' => [],
                    'timing' => 'INSERT',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        VALUES (NEW.sku, NEW.stock_id, NOW())"
                ],
                [
                    'name' => 'cc_stock_changes_after_insert_inventory_source_stock_link',
                    'table' => 'inventory_source_stock_link',
                    'deps' => ['inventory_source_item'],
                    'timing' => 'INSERT',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        SELECT isi.sku, NEW.stock_id, NOW()
                        FROM {$sourceItemTable} isi
                        WHERE isi.source_code = NEW.source_code"
                ],
                [
                    'name' => 'cc_stock_changes_after_delete_inventory_source_stock_link',
                    'table' => 'inventory_source_stock_link',
                    'deps' => ['inventory_source_item'],
                    'timing' => 'DELETE',
                    'body' => "INSERT INTO {$stockChangesTable} (sku, stock_id, changed_at)
                        SELECT isi.sku, OLD.stock_id, NOW()
                        FROM {$sourceItemTable} isi
                        WHERE isi.source_code = OLD.source_code"
                ]
            ];
            foreach ($feedTriggers as $feedTrigger) {
                $sourceTable = $setup->getTable($feedTrigger['table']);
                if (!$conn->isTableExists($sourceTable)) {
                    continue;
                }
                $missingDep = false;
                foreach ($feedTrigger['deps'] as $depTable) {
                    if (!$conn->isTableExists($setup->getTable($depTable))) {
                        $missingDep = true;
                        break;
                    }
                }
                if ($missingDep) {
                    continue;
                }
                $triggerExists = $conn->fetchOne(
                    "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
                     WHERE TRIGGER_NAME = :trigger_name AND TRIGGER_SCHEMA = DATABASE()",
                    ['trigger_name' => $feedTrigger['name']]
                );
                if ($triggerExists) {
                    continue;
                }
                $triggerSql = "CREATE TRIGGER {$feedTrigger['name']}
                    AFTER {$feedTrigger['timing']} ON {$sourceTable}
                    FOR EACH ROW
                        {$feedTrigger['body']};";
                $conn->getConnection()->exec($triggerSql);
            }
            $setup->endSetup();
        } catch (\Exception $e) {
            $this->logger->error('Convertcart_Analytics: Error during schema install - ' . $e->getMessage());
            throw $e;
        }
    }
}
