<?php
declare(strict_types=1);
namespace Convertcart\Analytics\Plugin;

use Magento\Catalog\Api\Data\ProductSearchResultsInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds Magento's own salable quantity and "can be sold" flag to the REST product list.
 *
 * A product without these fields means "not known", never "sold out".
 */
class SalableQuantityPlugin
{
    /**
     * Sold through their child products.
     */
    private const NO_OWN_STOCK = ['configurable', 'bundle', 'grouped'];

    /**
     * @var Manager
     */
    private $moduleManager;
    /**
     * Only for the Inventory classes: not every store has them, so they cannot be constructor arguments.
     *
     * @var ObjectManagerInterface
     */
    private $objectManager;
    /**
     * @var StoreManagerInterface
     */
    private $storeManager;
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Manager                $moduleManager Module manager
     * @param ObjectManagerInterface $objectManager Object manager
     * @param StoreManagerInterface  $storeManager  Store manager
     * @param LoggerInterface        $logger        Logger
     */
    public function __construct(
        Manager $moduleManager,
        ObjectManagerInterface $objectManager,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger
    ) {
        $this->moduleManager = $moduleManager;
        $this->objectManager = $objectManager;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
    }

    /**
     * Add salable_quantity and is_salable to each product.
     *
     * @param  ProductRepositoryInterface    $subject        Product repository
     * @param  ProductSearchResultsInterface $searchResults  Search results
     * @param  SearchCriteriaInterface       $searchCriteria Search criteria
     * @return ProductSearchResultsInterface
     */
    public function afterGetList(
        ProductRepositoryInterface $subject,
        ProductSearchResultsInterface $searchResults,
        SearchCriteriaInterface $searchCriteria
    ): ProductSearchResultsInterface {
        // Without Magento Inventory a sale lowers qty and is_in_stock at once, so those are already right.
        if (!$this->moduleManager->isEnabled('Magento_InventorySales')) {
            return $searchResults;
        }
        $error = null;
        try {
            $stockId = $this->getStockId($searchCriteria);
            $salableQty = $this->objectManager->get(GetProductSalableQtyInterface::class);
            $isSalable = $this->objectManager->get(IsProductSalableInterface::class);
            foreach ($searchResults->getItems() as $product) {
                if (in_array($product->getTypeId(), self::NO_OWN_STOCK, true)) {
                    continue;
                }
                try {
                    $sku = (string)$product->getSku();
                    // Quantity first: it throws when the stock cannot be read, isSalable answers false.
                    $qty = $salableQty->execute($sku, $stockId);
                    $canBeSold = $isSalable->execute($sku, $stockId);
                    $attributes = $product->getExtensionAttributes();
                    $attributes->setSalableQuantity($qty);
                    $attributes->setIsSalable($canBeSold);
                    $product->setExtensionAttributes($attributes);
                } catch (\Throwable $e) {
                    $error = $e; // one bad product must not hide the others
                }
            }
        } catch (\Throwable $e) {
            $error = $e;
        }
        if ($error !== null) {
            $this->logger->error('Convertcart_Analytics: salable quantity: ' . $error->getMessage());
        }
        return $searchResults;
    }

    /**
     * Stock of the website whose store the caller filters on, or of the current store.
     *
     * @param  SearchCriteriaInterface $searchCriteria Search criteria
     * @return int
     */
    private function getStockId(SearchCriteriaInterface $searchCriteria): int
    {
        $storeId = null;
        foreach ($searchCriteria->getFilterGroups() as $group) {
            foreach ($group->getFilters() as $filter) {
                if ($filter->getField() === 'store_id') {
                    $storeId = (int)$filter->getValue();
                }
            }
        }
        $websiteId = $this->storeManager->getStore($storeId)->getWebsiteId();
        $websiteCode = $this->storeManager->getWebsite($websiteId)->getCode();
        return (int)$this->objectManager->get(StockResolverInterface::class)
            ->execute('website', $websiteCode)
            ->getStockId();
    }
}
