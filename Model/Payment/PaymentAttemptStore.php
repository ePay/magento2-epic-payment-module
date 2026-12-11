<?php
declare(strict_types=1);

namespace Epay\Magento2EpicPaymentModule\Model\Payment;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\ResourceConnection\ConnectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;

class PaymentAttemptStore
{
    private const TABLE = 'epay_epic_payment_attempt';
    private ?AdapterInterface $connection = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ConnectionFactory $connectionFactory
    ) {
    }

    public function get(string $transactionId): ?array
    {
        $connection = $this->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->resource->getTableName(self::TABLE))
                ->where('transaction_id = ?', $transactionId)
        );

        return is_array($row) ? $row : null;
    }

    public function insert(array $attempt): void
    {
        $this->getConnection()->insert($this->resource->getTableName(self::TABLE), $attempt);
    }

    public function setOperationId(string $transactionId, string $operationId): void
    {
        $this->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['operation_id' => $operationId],
            ['transaction_id = ?' => $transactionId]
        );
    }

    public function delete(string $transactionId): void
    {
        $this->getConnection()->delete($this->resource->getTableName(self::TABLE), ['transaction_id = ?' => $transactionId]);
    }

    private function getConnection(): AdapterInterface
    {
        // Keep the gateway attempt across rollbacks of Magento's invoice or order transaction.
        return $this->connection ??= $this->connectionFactory->create(
            $this->deploymentConfig->get('db/connection/' . ResourceConnection::DEFAULT_CONNECTION)
        );
    }
}
