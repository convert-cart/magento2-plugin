<?php
declare(strict_types=1);

namespace Convertcart\Analytics\Cron;

use Convertcart\Analytics\Logger\Logger;
use Convertcart\Analytics\Model\StockPush;

class PushStockChanges
{
    /**
     * @var StockPush
     */
    protected $stockPush;
    /**
     * @var Logger
     */
    protected $logger;

    /**
     * PushStockChanges constructor.
     *
     * @param StockPush $stockPush Stock push service
     * @param Logger    $logger    Logger
     */
    public function __construct(
        StockPush $stockPush,
        Logger $logger
    ) {
        $this->stockPush = $stockPush;
        $this->logger = $logger;
    }

    /**
     * Flush pending stock changes to ConvertCart.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->stockPush->run();
        } catch (\Throwable $e) {
            $this->logger->error('Convertcart stock push cron failed: ' . $e->getMessage());
        }
    }
}
