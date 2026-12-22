<?php
declare(strict_types=1);

namespace Convertcart\Analytics\Helper;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\StoreManagerInterface;

class Data extends \Magento\Framework\App\Helper\AbstractHelper
{

    /**
     * Scope config interface instance.
     *
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * Module list interface instance.
     *
     * @var ModuleListInterface
     */
    protected $moduleList;

    /**
     * Store manager instance.
     *
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * Constructor for the Helper Data class.
     *
     * @param \Magento\Framework\App\Helper\Context              $context     Helper context
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig Scope config
     * @param ModuleListInterface                                $moduleList  Module list
     * @param StoreManagerInterface                              $storeManager Store manager
     * @param EncryptorInterface                                 $encryptor   Encryptor
     */
    public function __construct(
        \Magento\Framework\App\Helper\Context $context,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        ModuleListInterface $moduleList,
        StoreManagerInterface $storeManager,
        EncryptorInterface $encryptor
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->moduleList = $moduleList;
        $this->storeManager = $storeManager;
        $this->encryptor = $encryptor;
        parent::__construct($context);
    }

    /**
     * Get the mapped event type for a given event name.
     *
     * @param string $event Event name
     *
     * @return string
     */
    public function getEventType(string $event): string
    {
        $eventMap = [
            'homepageViewed'      =>  'homepageViewed',
            'contentPageViewed'   =>  'contentPageViewed',
            'categoryViewed'      =>  'categoryViewed',
            'productViewed'       =>  'productViewed',
            'productsSearched'    =>  'productsSearched',
            'registered'          =>  'registered',
            'loggedIn'            =>  'loggedIn',
            'loggedOut'           =>  'loggedOut',
            'cartViewed'          =>  'cartViewed',
            'checkoutViewed'      =>  'checkoutViewed',
            'cartUpdated'         =>  'cartUpdated',
            'productAdded'        =>  'productAdded',
            'productRemoved'      =>  'productRemoved',
            'orderCompleted'      =>  'orderCompleted',
            'couponApplied'       =>  'couponApplied',
            'couponDenied'        =>  'couponDenied',
            'couponRemoved'       =>  'couponRemoved',
        ];
        if (!empty($eventMap[$event])) {
            return $eventMap[$event];
        } else {
            return 'default';
        }
    }

    /**
     * Check if Convertcart Analytics is enabled.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return (bool)$this->getClientKey();
    }

    /**
     * Get the configured client key.
     *
     * @return string|null
     */
    public function getClientKey(): ?string
    {
        $clientKey = $this->scopeConfig->getValue(
            'convertcart/configuration/domainid',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
        if (empty($clientKey)) {
            return null;
        } else {
            return $clientKey;
        }
    }

    /**
     * Check if the stock quantity push is enabled for a website.
     *
     * @param string $websiteCode Website code
     *
     * @return bool
     */
    public function isPushEnabled(string $websiteCode): bool
    {
        return (bool)$this->scopeConfig->getValue(
            'convertcart/configuration/push_enabled',
            \Magento\Store\Model\ScopeInterface::SCOPE_WEBSITES,
            $websiteCode
        );
    }

    /**
     * Get stock push configuration for a website.
     *
     * @param string $websiteCode Website code
     *
     * @return array
     */
    public function getPushConfig(string $websiteCode): array
    {
        $basePath = 'convertcart/configuration/';
        $scope = \Magento\Store\Model\ScopeInterface::SCOPE_WEBSITES;
        $domainId = $this->scopeConfig->getValue($basePath . 'domainid', $scope, $websiteCode);
        if (empty($domainId)) {
            // domainid may be saved at store scope (the field is visible there);
            // website-scope reads cannot see store-level values, so fall back
            // through the website's default store.
            try {
                $defaultStore = $this->storeManager->getWebsite($websiteCode)->getDefaultStore();
                if ($defaultStore) {
                    $domainId = $this->scopeConfig->getValue(
                        $basePath . 'domainid',
                        \Magento\Store\Model\ScopeInterface::SCOPE_STORES,
                        $defaultStore->getCode()
                    );
                }
            } catch (\Throwable $e) {
                $domainId = null;
            }
        }
        // push_secret is stored encrypted (obscure field backend); scopeConfig
        // returns the raw ciphertext so it must be decrypted before use —
        // otherwise pushes send ciphertext as the secret and cannot auth.
        $secret = $this->scopeConfig->getValue($basePath . 'push_secret', $scope, $websiteCode);
        return [
            'domain_id' => $domainId,
            'data_source_id' => $this->scopeConfig->getValue($basePath . 'push_datasource_id', $scope, $websiteCode),
            'secret' => $secret ? $this->encryptor->decrypt($secret) : null,
            'endpoint' => $this->scopeConfig->getValue($basePath . 'push_endpoint', $scope, $websiteCode),
            'push_quantity' => (bool)$this->scopeConfig->getValue($basePath . 'push_quantity', $scope, $websiteCode),
        ];
    }

    /**
     * Get the module version from module list.
     *
     * @return string|null
     */
    public function getModuleVersion(): ?string
    {
        $ccModule = $this->moduleList->getOne('Convertcart_Analytics');
        return !empty($ccModule['setup_version']) ? $ccModule['setup_version'] : null;
    }

    /**
     * Sanitize a parameter by stripping tags.
     *
     * @param string|null $param Parameter to sanitize
     *
     * @return string|null
     */
    public function sanitizeParam(?string $param): ?string
    {
        if ($param === null) {
            return null;
        }
        $sanitized = strip_tags($param);
        return $sanitized;
    }
}
