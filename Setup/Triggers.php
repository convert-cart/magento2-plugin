<?php
declare(strict_types=1);
namespace Convertcart\Analytics\Setup;

use Magento\Framework\App\ResourceConnection;

/**
 * Single source of truth for the module's DB triggers.
 *
 * Consumed by InstallSchema (fresh install), UpgradeSchema (ensure /
 * self-heal), Uninstall (drop list) and PluginInfo (required-triggers
 * check) so the trigger set can never drift between those files again —
 * that drift is what left stores with missing triggers and no repair
 * path (ccissue: m2-delete-tracking-blindspot, ENGG-4283).
 */
class Triggers
{
    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * Triggers constructor.
     *
     * @param ResourceConnection $resourceConnection Resource connection
     */
    public function __construct(
        ResourceConnection $resourceConnection
    ) {
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Get all module trigger definitions.
     *
     * @return array<string, array{table: string, sql: string}>
     *   Trigger name => definition. `table` is the table the trigger is
     *   created ON (also the existence-guard target); `sql` is the
     *   CREATE TRIGGER statement with resolved table names.
     */
    public function getAll(): array
    {
        $table = function ($name) {
            return $this->resourceConnection->getTableName($name);
        };

        return [
            'update_cpe_after_insert_catalog_product_entity_decimal' => [
                'table' => $table('catalog_product_entity_decimal'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_insert_catalog_product_entity_decimal
                    AFTER INSERT ON " . $table('catalog_product_entity_decimal') . "
                    FOR EACH ROW
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.entity_id;",
            ],
            'update_cpe_after_update_catalog_product_entity_decimal' => [
                'table' => $table('catalog_product_entity_decimal'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_update_catalog_product_entity_decimal
                    AFTER UPDATE ON " . $table('catalog_product_entity_decimal') . "
                    FOR EACH ROW
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.entity_id;",
            ],
            'update_cpe_after_insert_catalog_inventory_stock_item' => [
                'table' => $table('cataloginventory_stock_item'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_insert_catalog_inventory_stock_item
                    AFTER INSERT ON " . $table('cataloginventory_stock_item') . "
                    FOR EACH ROW
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.product_id;",
            ],
            'update_cpe_after_update_catalog_inventory_stock_item' => [
                'table' => $table('cataloginventory_stock_item'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_update_catalog_inventory_stock_item
                    AFTER UPDATE ON " . $table('cataloginventory_stock_item') . "
                    FOR EACH ROW
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE entity_id = NEW.product_id;",
            ],
            'update_cpe_after_insert_inventory_source_item' => [
                'table' => $table('inventory_source_item'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_insert_inventory_source_item
                    AFTER INSERT ON " . $table('inventory_source_item') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $table('catalog_product_entity') . " AS parent
                        INNER JOIN " . $table('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $table('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END",
            ],
            'update_cpe_after_update_inventory_source_item' => [
                'table' => $table('inventory_source_item'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_update_inventory_source_item
                    AFTER UPDATE ON " . $table('inventory_source_item') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $table('catalog_product_entity') . " AS parent
                        INNER JOIN " . $table('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $table('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END",
            ],
            'update_cpe_after_insert_inventory_reservation' => [
                'table' => $table('inventory_reservation'),
                'sql' => "
                    CREATE TRIGGER update_cpe_after_insert_inventory_reservation
                    AFTER INSERT ON " . $table('inventory_reservation') . "
                    FOR EACH ROW
                    BEGIN
                        UPDATE " . $table('catalog_product_entity') . " AS parent
                        INNER JOIN " . $table('catalog_product_relation') . " AS rel ON rel.parent_id = parent.entity_id
                        INNER JOIN " . $table('catalog_product_entity') . " AS child ON child.entity_id = rel.child_id
                        SET parent.updated_at = NOW()
                        WHERE child.sku = NEW.sku;
                        UPDATE " . $table('catalog_product_entity') . "
                        SET updated_at = NOW()
                        WHERE sku = NEW.sku;
                    END",
            ],
        ];
    }

    /**
     * Stock-changes feed trigger definitions.
     *
     * @return array<int, array{name: string, table: string, deps: string[], timing: string, body: string}>
     *   `table`/`deps` are logical table names (existence guards); `body`
     *   is the trigger body with resolved table names.
     */
    public function getFeedTriggers(): array
    {
        $table = function ($name) {
            return $this->resourceConnection->getTableName($name);
        };
        $stockChangesTable = $table('convertcart_stock_changes');
        $sourceItemTable = $table('inventory_source_item');
        $stockLinkTable = $table('inventory_source_stock_link');

        return [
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
    }

    /**
     * Get all module trigger names.
     *
     * @return string[]
     */
    public function getNames(): array
    {
        return array_merge(
            array_keys($this->getAll()),
            array_column($this->getFeedTriggers(), 'name')
        );
    }

    /**
     * Get the trigger names required on this store right now.
     *
     * A trigger is only required when every table it reads or writes
     * exists — on a non-MSI store the inventory_* triggers legitimately
     * cannot exist, and before the feed tables are created the
     * cc_stock_changes_* triggers cannot either. Reporting those as
     * missing is a false alarm.
     *
     * @param string[] $existingTables Physical table names present in the DB
     *
     * @return string[]
     */
    public function getRequiredNames(array $existingTables): array
    {
        $names = [];
        foreach ($this->getAll() as $name => $def) {
            if (in_array($def['table'], $existingTables)) {
                $names[] = $name;
            }
        }
        foreach ($this->getFeedTriggers() as $def) {
            $required = array_merge([$def['table'], 'convertcart_stock_changes'], $def['deps']);
            $applicable = true;
            foreach ($required as $table) {
                if (!in_array($this->resourceConnection->getTableName($table), $existingTables)) {
                    $applicable = false;
                    break;
                }
            }
            if ($applicable) {
                $names[] = $def['name'];
            }
        }
        return $names;
    }
}
