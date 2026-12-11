<?php
declare(strict_types=1);

namespace Epay\Magento2EpicPaymentModule\Model\Payment;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class AuthorizationOperations
{
    private const IDEMPOTENCY_LIFETIME = 86400;

    public function __construct(
        private readonly EpayHandler $gateway,
        private readonly PaymentAttemptStore $attempts,
        private readonly LockManagerInterface $locks
    ) {
    }

    /** @return array{id: string, amount: int, remaining: int} */
    public function execute(
        string $transactionId,
        string $pointOfSaleId,
        string $currency,
        int $recordedCapture,
        string $type,
        ?int $captureAmount,
        string $intent
    ): array {
        if (!in_array($type, ['CAPTURE', 'VOID'], true) || (($type === 'CAPTURE') !== ($captureAmount !== null))) {
            throw new \InvalidArgumentException('Invalid ePay authorization operation.');
        }

        $lockName = 'epay_authorization_' . substr(hash('sha256', $transactionId), 0, 40);
        if (!$this->locks->lock($lockName, 3)) {
            throw new LocalizedException(__('Another ePay operation is already in progress.'));
        }

        try {
            $transaction = $this->getVerifiedTransaction($transactionId, $pointOfSaleId, $currency);
            $totals = $transaction->aggregates;
            $attempt = $this->attempts->get($transactionId);
            if ($attempt !== null && $attempt['operation_id'] !== null) {
                $operation = $this->getAttemptOperation($transaction, $attempt);
                if ($operation->state === 'FAILED') {
                    $this->attempts->delete($transactionId);
                    throw new LocalizedException(__('The previous ePay operation was declined.'));
                }
                if ($operation->state !== 'SUCCESS') {
                    $this->requireReconciliation();
                }

                if ($attempt['operation_type'] === 'CAPTURE' && $recordedCapture >=
                    (int)$attempt['captured_before'] + (int)$attempt['amount']
                ) {
                    $this->attempts->delete($transactionId);
                    $attempt = null;
                } else {
                    $this->assertSameAttempt($attempt, $type, $intent, $captureAmount);
                    return $this->reconciledResult($attempt, $transaction, $recordedCapture);
                }
            }

            if ($totals->captured !== $recordedCapture) {
                $this->requireReconciliation();
            }
            foreach ($transaction->operations as $operation) {
                if (($operation->state ?? null) === 'PROCESSING') {
                    $this->requireReconciliation();
                }
            }

            $amount = $captureAmount ?? $totals->remaining;
            if ($amount <= 0 || $amount > $totals->remaining) {
                throw new LocalizedException(__('The amount exceeds the remaining ePay authorization or there is nothing to release.'));
            }

            if ($attempt === null) {
                $attempt = [
                    'transaction_id' => $transactionId,
                    'operation_type' => $type,
                    'intent' => $intent,
                    'request_key' => bin2hex(random_bytes(24)),
                    'operation_id' => null,
                    'amount' => $amount,
                    'captured_before' => $totals->captured,
                    'voided_before' => $totals->voided,
                    'created_at' => time(),
                ];
                $this->attempts->insert($attempt);
            } else {
                $this->assertSameAttempt($attempt, $type, $intent, $amount);
                if ($totals->captured !== (int)$attempt['captured_before']
                    || $totals->voided !== (int)$attempt['voided_before']
                    || time() - (int)$attempt['created_at'] >= self::IDEMPOTENCY_LIFETIME
                ) {
                    $this->requireReconciliation();
                }
            }

            $response = $type === 'CAPTURE'
                ? $this->gateway->capture($transactionId, $amount, $attempt['request_key'])
                : $this->gateway->void($transactionId, $amount, $attempt['request_key']);
            $result = json_decode($response);
            $state = $result->state ?? null;
            if ($state === 'FAILED' || ($state === null && ($result->success ?? null) === false)) {
                $this->attempts->delete($transactionId);
                throw new LocalizedException(__('The ePay operation was declined.'));
            }

            $operationId = $result->operationId ?? null;
            if (!is_string($operationId) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $operationId)) {
                $this->requireReconciliation();
            }
            $this->attempts->setOperationId($transactionId, $operationId);
            $attempt['operation_id'] = $operationId;
            return $this->reconciledResult(
                $attempt,
                $this->getVerifiedTransaction($transactionId, $pointOfSaleId, $currency),
                $recordedCapture
            );
        } finally {
            $this->locks->unlock($lockName);
        }
    }

    private function getVerifiedTransaction(string $transactionId, string $pointOfSaleId, string $currency): object
    {
        $result = $this->gateway->getTransaction($transactionId);
        if (($result->transaction->id ?? null) !== $transactionId
            || ($result->transaction->state ?? null) !== 'SUCCESS'
            || ($result->transaction->pointOfSaleId ?? null) !== $pointOfSaleId
            || ($result->transaction->currency ?? null) !== $currency
            || !is_array($result->operations ?? null)
        ) {
            $this->requireReconciliation();
        }

        foreach (['authorized', 'captured', 'voided', 'remaining'] as $field) {
            if (!is_int($result->aggregates->{$field} ?? null) || $result->aggregates->{$field} < 0) {
                $this->requireReconciliation();
            }
        }
        $totals = $result->aggregates;
        if ($totals->authorized - $totals->captured - $totals->voided < $totals->remaining) {
            $this->requireReconciliation();
        }

        return $result;
    }

    private function getAttemptOperation(object $transaction, array $attempt): object
    {
        foreach ($transaction->operations as $operation) {
            if (($operation->id ?? null) === $attempt['operation_id']
                && ($operation->transactionId ?? null) === $attempt['transaction_id']
                && ($operation->type ?? null) === $attempt['operation_type']
                && ($operation->amount ?? null) === (int)$attempt['amount']
            ) {
                return $operation;
            }
        }

        $this->requireReconciliation();
    }

    private function reconciledResult(array $attempt, object $transaction, int $recordedCapture): array
    {
        $operation = $this->getAttemptOperation($transaction, $attempt);
        $amount = (int)$attempt['amount'];
        $capturedBefore = (int)$attempt['captured_before'];
        $voidedBefore = (int)$attempt['voided_before'];
        $isCapture = $attempt['operation_type'] === 'CAPTURE';
        $totals = $transaction->aggregates;
        if ($operation->state !== 'SUCCESS' || $recordedCapture !== $capturedBefore
            || $totals->captured !== $capturedBefore + ($isCapture ? $amount : 0)
            || $totals->voided !== $voidedBefore + ($isCapture ? 0 : $amount)
        ) {
            $this->requireReconciliation();
        }

        return ['id' => $operation->id, 'amount' => $amount, 'remaining' => $totals->remaining];
    }

    private function assertSameAttempt(array $attempt, string $type, string $intent, ?int $amount): void
    {
        if ($attempt['operation_type'] !== $type || $attempt['intent'] !== $intent
            || ($amount !== null && (int)$attempt['amount'] !== $amount)
        ) {
            $this->requireReconciliation();
        }
    }

    private function requireReconciliation(): never
    {
        throw new LocalizedException(__('The ePay payment must be reconciled before another operation can be submitted.'));
    }
}
