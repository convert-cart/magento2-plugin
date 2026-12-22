<?php
declare(strict_types=1);

namespace Convertcart\Analytics\Setup;

use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\DB\Ddl\Table;

class UpgradeSchema implements \Magento\Framework\Setup\UpgradeSchemaInterface
{
    /**
     * @var Triggers
     */
    protected $triggers;

    /**
     * UpgradeSchema constructor.
     *
     * @param Triggers $triggers Trigger definitions
     */
    public function __construct(
        Triggers $triggers
    ) {
        $this->triggers = $triggers;
    }

    /**
     * Upgrades the database schema for the Convertcart Analytics module.
     *
     * @param SchemaSetupInterface   $setup   Schema setup
     * @param ModuleContextInterface $context Module context
     *
     * @return void
     */
    public function upgrade(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        $conn = $setup->getConnection();
        if ($setup->getConnection()->isTableExists('convertcart_sync_activity') != true) {
            $tableName = $setup->getTable('convertcart_sync_activity');
            if ($conn->isTableExists($tableName) != true) {

                $table = $conn->newTable($tableName)
                    ->addColumn(
                        'id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned'=>true,'nullable'=>false,'auto_increment' => true,'primary'=>true]
                    )
                    ->addColumn(
                        'item_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['nullable'=>false]
                    )
                    ->addColumn(
                        'type',
                        Table::TYPE_TEXT,
                        55,
                        ['nullable'=>false]
                    )
                    ->addColumn(
                        'created_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT]
                    )
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
            }
        }

        if (version_compare($context->getVersion(), '1.0.21', '<')) {
            $stockChangesTable = $setup->getTable('convertcart_stock_changes');
            if (!$conn->isTableExists($stockChangesTable)) {
                $table = $conn->newTable($stockChangesTable)
                    ->addColumn(
                        'id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned'=>true,'nullable'=>false,'auto_increment' => true,'primary'=>true]
                    )
                    ->addColumn(
                        'sku',
                        Table::TYPE_TEXT,
                        64,
                        ['nullable'=>false]
                    )
                    ->addColumn(
                        'product_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned'=>true,'nullable'=>true]
                    )
                    ->addColumn(
                        'stock_id',
                        Table::TYPE_SMALLINT,
                        null,
                        ['unsigned'=>true,'nullable'=>true]
                    )
                    ->addColumn(
                        'changed_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT]
                    )
                    ->addIndex(
                        $setup->getIdxName('convertcart_stock_changes', ['changed_at']),
                        ['changed_at']
                    )
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
            }

            $stockChangesStateTable = $setup->getTable('convertcart_stock_changes_state');
            if (!$conn->isTableExists($stockChangesStateTable)) {
                $table = $conn->newTable($stockChangesStateTable)
                    ->addColumn(
                        'website_code',
                        Table::TYPE_TEXT,
                        64,
                        ['nullable'=>false,'primary'=>true]
                    )
                    ->addColumn(
                        'last_id',
                        Table::TYPE_INTEGER,
                        null,
                        ['unsigned'=>true,'nullable'=>false,'default'=>0]
                    )
                    ->addColumn(
                        'updated_at',
                        Table::TYPE_TIMESTAMP,
                        null,
                        ['nullable' => false, 'default' => Table::TIMESTAMP_INIT]
                    )
                    ->setOption('charset', 'utf8');
                $conn->createTable($table);
            }

        }

        // Ensure all module triggers — unconditional so a missed or dropped
        // trigger self-heals on any setup:upgrade, not only at the version
        // boundary that first shipped it (ccissue: m2-delete-tracking-blindspot).
        foreach ($this->triggers->getAll() as $triggerName => $trigger) {
            if (!$conn->isTableExists($trigger['table'])) {
                continue;
            }
            $triggerExists = $conn->fetchOne(
                "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
                 WHERE TRIGGER_NAME = :trigger_name AND TRIGGER_SCHEMA = DATABASE()",
                ['trigger_name' => $triggerName]
            );
            if (!$triggerExists) {
                $conn->getConnection()->exec($trigger['sql']);
            }
        }

        $stockChangesTable = $setup->getTable('convertcart_stock_changes');
        if ($conn->isTableExists($stockChangesTable)) {
            foreach ($this->triggers->getFeedTriggers() as $feedTrigger) {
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
        }

        $setup->endSetup();
    }
}
