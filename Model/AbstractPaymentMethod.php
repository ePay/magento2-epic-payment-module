<?php
declare(strict_types=1);

namespace Epay\Magento2EpicPaymentModule\Model;

use Epay\Magento2EpicPaymentModule\Model\Payment\EpayHandler;
use Epay\Magento2EpicPaymentModule\Model\Payment\AuthorizationOperations;
use Epay\Magento2EpicPaymentModule\Model\Payment\MinorUnits;
use Epay\Magento2EpicPaymentModule\Model\Payment\PaymentRegistrationChecker;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\Method\Logger as MethodLogger;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

abstract class AbstractPaymentMethod extends AbstractMethod
{
    protected const SHARED_CONFIG_CODE = 'epayepicpayment';

    protected $_infoBlockType = \Epay\Magento2EpicPaymentModule\Block\Info\Epay::class;
    protected $_isOffline = false;
    protected $_isGateway = true;
    protected $_canCapture = true;
    protected $_canCapturePartial = true;
    protected $_canRefund = true;
    protected $_canRefundInvoicePartial = true;
    protected $_canVoid = true;
    protected $_canUseCheckout = true;
    protected $_isInitializeNeeded = true;

    private EpayHandler $epayHandler;
    private LoggerInterface $psrLogger;
    private RequestInterface $request;
    private ManagerInterface $messageManager;
    private AuthorizationOperations $authorizationOperations;
    protected ScopeConfigInterface $scopeConfig;

    public function __construct(
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        PaymentHelper $paymentData,
        ScopeConfigInterface $scopeConfig,
        MethodLogger $methodLogger,
        EpayHandler $epayHandler,
        LoggerInterface $psrLogger,
        RequestInterface $request,
        ManagerInterface $messageManager,
        AuthorizationOperations $authorizationOperations,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $extensionFactory, $customAttributeFactory, $paymentData, $scopeConfig, $methodLogger, $resource, $resourceCollection, $data);

        $this->scopeConfig = $scopeConfig;
        $this->epayHandler = $epayHandler;
        $this->authorizationOperations = $authorizationOperations;
        $this->psrLogger = $psrLogger;
        $this->request = $request;
        $this->messageManager = $messageManager;
    }

    public function initialize($paymentAction, $stateObject)
    {
        $stateObject->setState(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);

        return $this;
    }

    public function authorize(\Magento\Payment\Model\InfoInterface $payment, $amount): self
    {
        $this->psrLogger->info('Start authorize');

        return $this;
    }

    public function capture(\Magento\Payment\Model\InfoInterface $payment, $amount): self
    {
        $order = $payment->getOrder();
        $invoice = $payment->getData('epay_capture_invoice');
        $payment->unsetData('epay_capture_invoice');
        $invoiceAmount = $invoice instanceof Invoice ? $invoice->getGrandTotal() : $this->sameCurrencyAmount($order, $amount);
        $quantities = [];
        if ($invoice instanceof Invoice) {
            foreach ($invoice->getAllItems() as $item) {
                $quantities[(int)$item->getOrderItemId()] = (string)$item->getQty();
            }
            ksort($quantities);
        }

        $intent = hash('sha256', json_encode([
            (int)$order->getEntityId(), (int)($invoice ? $invoice->getId() : 0), $quantities,
        ], JSON_THROW_ON_ERROR));
        $this->processAuthorization($payment, 'CAPTURE', $invoiceAmount, $intent);

        return $this;
    }

    public function canCapture()
    {
        $payment = $this->getData('info_instance');
        $order = $payment ? $payment->getOrder() : null;
        if ($order && $this->isFullyCaptured($payment)) {
            return false;
        }

        return parent::canCapture();
    }

    public function canVoid()
    {
        $payment = $this->getData('info_instance');
        if (!$payment) {
            return parent::canVoid();
        }

        if ($payment->getOrder() && $this->isFullyCaptured($payment)) {
            return false;
        }

        return parent::canVoid();
    }

    public function refund(\Magento\Payment\Model\InfoInterface $payment, $amount): self
    {
        $order = $payment->getOrder();
        $transactionId = PaymentRegistrationChecker::getTransactionId($payment);
        $pointOfSaleId = $this->configureGateway($payment, $transactionId);
        $currency = (string)$order->getOrderCurrencyCode();
        $creditmemo = $payment->getCreditmemo();
        $refundAmount = MinorUnits::fromAmount(
            $creditmemo ? $creditmemo->getGrandTotal() : $this->sameCurrencyAmount($order, $amount),
            $currency
        );
        $refunded = MinorUnits::fromAmount($payment->getAmountRefunded() ?? 0, $currency);
        $transaction = $this->epayHandler->getTransaction($transactionId);
        if (($transaction->transaction->id ?? null) !== $transactionId
            || ($transaction->transaction->pointOfSaleId ?? null) !== $pointOfSaleId
            || ($transaction->transaction->currency ?? null) !== $currency
            || ($transaction->aggregates->refunded ?? null) !== $refunded
        ) {
            throw new LocalizedException(__('The ePay refund must be reconciled before another operation can be submitted.'));
        }

        $key = hash('sha256', implode('|', ['refund', $transactionId, $payment->getRefundTransactionId(), $refunded, $refundAmount]));
        $result = json_decode($this->epayHandler->refund($transactionId, $refundAmount, $key));
        $operationIds = [];
        foreach ($result->operations ?? [] as $operation) {
            if (($operation->success ?? false) !== true || ($operation->state ?? 'SUCCESS') !== 'SUCCESS'
                || empty($operation->operationId)
            ) {
                throw new LocalizedException(__('The ePay refund must be reconciled before another operation can be submitted.'));
            }
            $operationIds[] = $operation->operationId;
        }
        if ($operationIds === []) {
            throw new LocalizedException(__('The ePay refund could not be verified.'));
        }

        $payment->setAdditionalInformation('epay_payment_id', $transactionId);
        $payment->setTransactionId($operationIds[0]);
        $payment->setLastTransId($operationIds[0]);
        $payment->setIsTransactionClosed(true);
        $payment->setTransactionAdditionalInfo('epay_operation_ids', $operationIds);

        return $this;
    }

    public function cancel(\Magento\Payment\Model\InfoInterface $payment): self
    {
        $order = $payment->getOrder();
        if (
            $this->request->getActionName() === 'save'
            && $order
            && $this->scopeConfig->isSetFlag(
                'payment/' . self::SHARED_CONFIG_CODE . '/keep_payment_onedit',
                ScopeInterface::SCOPE_STORE,
                (int)$order->getStoreId()
            )
        ) {
            $this->messageManager->addSuccessMessage(
                __('The ePay payment was kept for order #%1.', $order->getIncrementId())
            );

            return $this;
        }

        return $this->void($payment);
    }

    public function canEdit(): bool
    {
        return true;
    }

    public function void(\Magento\Payment\Model\InfoInterface $payment): self
    {
        $this->processAuthorization($payment, 'VOID', null, hash('sha256', 'void|' . $payment->getOrder()->getEntityId()));

        return $this;
    }

    public function isAvailable(?\Magento\Quote\Api\Data\CartInterface $quote = null)
    {
        if (!parent::isAvailable($quote) || !$quote) {
            return parent::isAvailable($quote);
        }

        $storeId = (int)$quote->getStoreId();
        if (!$this->isCurrencyAllowed((string)$quote->getQuoteCurrencyCode(), $storeId)) {
            return false;
        }

        return $this->isCountryAllowed($quote, $storeId);
    }

    protected function isCurrencyAllowed(string $currencyCode, int $storeId): bool
    {
        $configuredCurrencies = trim((string)$this->scopeConfig->getValue('payment/' . $this->_code . '/allowed_currencies', ScopeInterface::SCOPE_STORE, $storeId));
        if ($configuredCurrencies === '') {
            return true;
        }

        return in_array($currencyCode, array_map('trim', explode(',', $configuredCurrencies)), true);
    }

    private function isCountryAllowed(\Magento\Quote\Api\Data\CartInterface $quote, int $storeId): bool
    {
        $allowSpecific = (string)$this->scopeConfig->getValue('payment/' . $this->_code . '/allowspecific', ScopeInterface::SCOPE_STORE, $storeId);
        if ($allowSpecific !== '1') {
            return true;
        }

        $address = $quote->getBillingAddress();
        $countryId = $address ? (string)$address->getCountryId() : '';
        if ($countryId === '') {
            $shippingAddress = $quote->getShippingAddress();
            $countryId = $shippingAddress ? (string)$shippingAddress->getCountryId() : '';
        }
        if ($countryId === '') {
            return true;
        }

        $specificCountries = (string)$this->scopeConfig->getValue('payment/' . $this->_code . '/specificcountry', ScopeInterface::SCOPE_STORE, $storeId);

        return in_array($countryId, array_map('trim', explode(',', $specificCountries)), true);
    }

    private function processAuthorization(\Magento\Payment\Model\InfoInterface $payment, string $type, $amount, string $intent): void
    {
        $transactionId = PaymentRegistrationChecker::getTransactionId($payment);
        $currency = (string)$payment->getOrder()->getOrderCurrencyCode();
        $result = $this->authorizationOperations->execute(
            $transactionId,
            $this->configureGateway($payment, $transactionId),
            $currency,
            MinorUnits::fromAmount($payment->getAmountPaid() ?? 0, $currency),
            $type,
            $type === 'VOID' ? null : MinorUnits::fromAmount($amount, $currency),
            $intent
        );

        $payment->setAdditionalInformation('epay_payment_id', $transactionId);
        $payment->setTransactionId($result['id']);
        $payment->setParentTransactionId($transactionId);
        $payment->setIsTransactionPending(false);
        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction($result['remaining'] === 0);
        $payment->setTransactionAdditionalInfo('epay_operation_id', $result['id']);
        $payment->setTransactionAdditionalInfo('epay_amount_minor', $result['amount']);
    }

    private function isFullyCaptured(\Magento\Payment\Model\InfoInterface $payment): bool
    {
        $order = $payment->getOrder();
        $currency = (string)$order->getOrderCurrencyCode();

        return MinorUnits::fromAmount($payment->getAmountPaid() ?? 0, $currency) >=
            MinorUnits::fromAmount($order->getGrandTotal(), $currency);
    }

    private function sameCurrencyAmount($order, $amount)
    {
        if ($order->getOrderCurrencyCode() !== $order->getBaseCurrencyCode()) {
            throw new LocalizedException(__('The ePay amount in the order currency could not be determined.'));
        }

        return $amount;
    }

    private function configureGateway(\Magento\Payment\Model\InfoInterface $payment, string $transactionId): string
    {
        $storeId = (int)$payment->getOrder()->getStoreId();
        $apiKey = trim((string)$this->scopeConfig->getValue('payment/' . self::SHARED_CONFIG_CODE . '/apikey', ScopeInterface::SCOPE_STORE, $storeId));
        $pointOfSaleId = trim((string)$payment->getAdditionalInformation('epay_payment_posid'));
        if ($pointOfSaleId === '') {
            $pointOfSaleId = trim((string)$this->scopeConfig->getValue('payment/' . self::SHARED_CONFIG_CODE . '/posid', ScopeInterface::SCOPE_STORE, $storeId));
        }
        if ($transactionId === '' || $apiKey === '' || $pointOfSaleId === '') {
            throw new LocalizedException(__('The ePay authorization could not be identified.'));
        }
        $this->epayHandler->setAuthData($apiKey, $pointOfSaleId);

        return $pointOfSaleId;
    }
}
