<?php
declare(strict_types=1);
namespace Epay\Magento2EpicPaymentModule\Controller\Payment;

use Epay\Magento2EpicPaymentModule\Helper\EpayPaymentHelper;
use Epay\Magento2EpicPaymentModule\Model\Config\Source\SurchargeMode;
use Epay\Magento2EpicPaymentModule\Model\Payment\PaymentRegistrationChecker;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\ItemFactory;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;


class Callback extends Action implements CsrfAwareActionInterface
{
    private CheckoutSession $checkoutSession;
    private OrderRepositoryInterface $orderRepository;
    private OrderSender $orderSender;
    private LoggerInterface $logger;
    private EpayPaymentHelper $epayPaymentHelper;
    private ScopeConfigInterface $scopeConfig;
    private SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory;
    private ItemFactory $orderItemFactory;
    private LockManagerInterface $lockManager;
    private PaymentRegistrationChecker $paymentRegistrationChecker;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        OrderRepositoryInterface $orderRepository,
        OrderSender $orderSender,
        LoggerInterface $logger,
        EpayPaymentHelper $epayPaymentHelper,
        ScopeConfigInterface $scopeConfig,
        SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory,
        ItemFactory $orderItemFactory,
        LockManagerInterface $lockManager,
        PaymentRegistrationChecker $paymentRegistrationChecker
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->orderRepository = $orderRepository;
        $this->orderSender = $orderSender;
        $this->logger = $logger;
        $this->epayPaymentHelper = $epayPaymentHelper;
        $this->scopeConfig = $scopeConfig;
        $this->searchCriteriaBuilderFactory = $searchCriteriaBuilderFactory;
        $this->orderItemFactory = $orderItemFactory;
        $this->lockManager = $lockManager;
        $this->paymentRegistrationChecker = $paymentRegistrationChecker;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): bool
    {
        return true;
    }

    public function execute()
    {
        $rawBodyJson = $this->getRequest()->getContent();
        $postData = json_decode($rawBodyJson, true);
        $postData = is_array($postData) ? $postData : [];

        $callbackOrder = null;
        $reference = (string)(
            $postData['transaction']['reference']
            ?? $postData['session']['reference']
            ?? ''
        );
        if ($reference !== '') {
            try {
                $callbackOrder = $this->getOrderByIncrementId($reference);
            } catch (NoSuchEntityException $e) {
                $callbackOrder = null;
            }
        }

        $authError = $this->validateWebhookAuth(
            $callbackOrder ? (int)$callbackOrder->getStoreId() : null
        );
        if ($authError !== null) {
            $this->logger->warning('ePay callback authorization failed', [
                'reason' => $authError['message'] ?? 'unknown'
            ]);

            return $this->getResponse()
                ->setHeader('Content-Type', 'application/json', true)
                ->setHeader('X-EPay-System', $this->epayPaymentHelper->getModuleHeaderInfo(), true)
                ->setStatusCode(401)
                ->setBody(json_encode($authError));
        }

        $this->logger->info('ePay callback received', [
            'reference' => $reference,
            'transaction_id' => $postData['transaction']['id'] ?? null,
            'state' => $postData['transaction']['state'] ?? null,
            'session_state' => $postData['session']['state'] ?? null,
        ]);

        $responseBody = [
            'success' => true,
            'message' => 'Callback received'
        ];

        $lockedOrder = null;
        try {
            $reference = $postData['transaction']['reference']
                ?? $postData['session']['reference']
                ?? '';
            $transactionId = $postData['transaction']['id'] ?? null;
            $state = $postData['transaction']['state'] ?? null;
            $sessionState = $postData['session']['state'] ?? null;
            $errorCode = $postData['transaction']['errorCode'] ?? null;
            $instantCapture = ($postData['transaction']['instantCapture'] ?? '') === 'NO_VOID';

            if ($reference === '') {
                $this->logger->warning('ePay callback received without order reference');
                $responseBody = ['success' => false, 'message' => 'Missing order reference'];

                return $this->createCallbackResponse($responseBody);
            }

            $responseBody = [
                'success' => true,
                'message' => 'Payment updated from callback',
                'reference' => (string) $reference,
                'transactionId' => $transactionId,
                'state' => $state
            ];

            if ($state === 'SUCCESS' || $sessionState === 'EXPIRED') {
                $order = $callbackOrder ?: $this->getOrderByIncrementId((string)$reference);
                $orderId = (int)$order->getEntityId();
                $lockName = EpayPaymentHelper::ORDER_PAYMENT_LOCK_PREFIX . $orderId;
                if (!$this->lockManager->lock($lockName, 3)) {
                    return $this->createCallbackResponse(['success' => false, 'message' => 'Order payment is busy'], 503);
                }

                $lockedOrder = $lockName;
                $order = $this->orderRepository->get($orderId);
            }

            if ($state === 'SUCCESS') {
                if ($order->getState() === Order::STATE_CANCELED) {
                    $this->logger->warning('ePay payment on canceled order requires reconciliation', [
                        'order_id' => $order->getEntityId(),
                        'reference' => $reference,
                        'store_id' => $order->getStoreId(),
                        'transaction_id' => $transactionId,
                    ]);
                    $responseBody['message'] = 'Payment requires reconciliation for canceled order';
                    $responseBody['orderStateChanged'] = false;

                    return $this->createCallbackResponse($responseBody);
                }

                $payment = $order->getPayment();
                $storedFee = (float)$payment->getAdditionalInformation('epay_card_fee_amount');
                $this->applyCardFee($order, $payment, $postData);
                $feeApplied = $storedFee <= 0.0 && (float)$payment->getAdditionalInformation('epay_card_fee_amount') > 0.0;
                $amount  = (float)$order->getGrandTotal();
                $isNewTransaction = $transactionId && !$payment->getLastTransId();

                if ($isNewTransaction) {
                    $payment->setTransactionId($transactionId);
                    $payment->setLastTransId($transactionId);
                    $payment->setIsTransactionClosed(false);
                    $payment->setShouldCloseParentTransaction(false);
                    if ($instantCapture) {
                        $payment->registerCaptureNotification($amount);
                    } else {
                        $payment->registerAuthorizationNotification($amount);
                    }
                }

                if ($isNewTransaction) {
                    $payment->setCcType($postData['transaction']['paymentMethodSubType'] ?? null);
                    $payment->setCcNumberEnc($postData['transaction']['paymentMethodDisplayText'] ?? null);
                    $payment->setAdditionalInformation('method_title', $payment->getMethodInstance()->getTitle());
                    $payment->setAdditionalInformation('epay_payment_cardnumber', $postData['transaction']['paymentMethodDisplayText'] ?? null);
                    $payment->setAdditionalInformation('epay_payment_subtype', $postData['transaction']['paymentMethodSubType'] ?? null);
                    $payment->setAdditionalInformation('epay_payment_expiry', $postData['transaction']['paymentMethodExpiry'] ?? null);
                    $payment->setAdditionalInformation('epay_payment_type', $postData['transaction']['paymentMethodType'] ?? null);
                    $payment->setAdditionalInformation('epay_payment_posid', $postData['transaction']['pointOfSaleId'] ?? null);
                    $payment->setAdditionalInformation('epay_payment_id', $postData['transaction']['id'] ?? null);

                    $order->setState(\Magento\Sales\Model\Order::STATE_PROCESSING)
                        ->setStatus(\Magento\Sales\Model\Order::STATE_PROCESSING);

                    $this->orderRepository->save($order);

                    $responseBody['message'] = 'Order set to processing';
                    $responseBody['orderStateChanged'] = true;

                    $emailSent = (int)$order->getData('email_sent');

                    if ($emailSent !== 1) {
                        $order->setSendEmail(true);
                        $order->setCanSendNewEmailFlag(true);

                        try {
                            $sent = (bool)$this->orderSender->send($order, true);
                            if ($sent) {
                                $responseBody['email'] = 'sent';
                            } else {
                                $responseBody['email'] = 'not_sent';
                            }
                        } catch (\Exception $e) {
                            $this->logger->error('Fejl ved afsendelse af ordrebekræftelse', [
                                'exception' => $e->getMessage(),
                                'order_id'  => $order->getEntityId()
                            ]);

                            $responseBody['email'] = 'failed';
                            $responseBody['emailError'] = $e->getMessage();
                            $responseBody['message'] = 'Order set to processing (email failed)';
                        }
                    } else {
                        $responseBody['email'] = 'already_sent';
                    }
                } else {
                    $responseBody['message'] = 'Payment callback already processed';
                    $responseBody['orderStateChanged'] = false;
                    if ($feeApplied) {
                        $this->orderRepository->save($order);
                    }
                }
            } elseif ($sessionState === 'EXPIRED') {
                $sessionExpired = $this->handleExpiredSession($order, $postData['session']);

                $responseBody['message'] = $sessionExpired
                    ? 'Payment session expired'
                    : 'Payment session expiration ignored';
                $responseBody['orderStateChanged'] = $sessionExpired;
            } else {
                $responseBody['orderStateChanged'] = false;
                $responseBody['message'] = $errorCode;
            }

        } catch (\Exception $e) {
            $this->logger->error('Fejl ved behandling af ePay callback', [
                'exception' => $e->getMessage(),
                'reference' => $reference,
            ]);

            $responseBody = ['success' => false, 'message' => 'Internal error'];
        } finally {
            if ($lockedOrder !== null) {
                $this->lockManager->unlock($lockedOrder);
            }
        }

        return $this->createCallbackResponse($responseBody);
    }

    private function createCallbackResponse(array $body, int $statusCode = 200)
    {
        return $this->getResponse()
            ->setHeader('Content-Type', 'application/json', true)
            ->setHeader('X-EPay-System', $this->epayPaymentHelper->getModuleHeaderInfo(), true)
            ->setStatusCode($statusCode)
            ->setBody(json_encode($body));
    }

    private function handleExpiredSession(OrderInterface $order, array $session): bool
    {
        if ($order->getState() !== Order::STATE_PENDING_PAYMENT || $this->paymentRegistrationChecker->hasPaymentReference($order)) {
            return false;
        }

        $payment = $order->getPayment();
        $sessionId = $session['id'] ?? null;
        if (!$payment || !is_string($sessionId) || $sessionId === ''
            || $sessionId !== $payment->getAdditionalInformation('epay_payment_session_id')
            || $sessionId === $payment->getAdditionalInformation('epay_expired_session_id')
        ) {
            return false;
        }

        $pointOfSaleId = trim((string)$this->scopeConfig->getValue(
            'payment/epayepicpayment/posid',
            ScopeInterface::SCOPE_STORE,
            (int)$order->getStoreId()
        ));
        if ($pointOfSaleId === '' || ($session['pointOfSaleId'] ?? null) !== $pointOfSaleId) {
            return false;
        }

        $payment->setAdditionalInformation('epay_expired_session_id', $sessionId);
        $order->addCommentToStatusHistory(__('ePay payment session expired.'));

        $orderStatusAfterCancelPayment = (string)$this->scopeConfig->getValue(
            'payment/epayepicpayment/orderStatusAfterCancelPayment',
            ScopeInterface::SCOPE_STORE,
            (int)$order->getStoreId()
        );

        if ($orderStatusAfterCancelPayment === 'canceled' && $order->canCancel()) {
            $order->cancel();
        }

        $this->orderRepository->save($order);

        return true;
    }

    private function validateWebhookAuth(?int $storeId): ?array
    {
        $configPath = 'payment/epayepicpayment/webhookAuth';

        $expectedToken = (string) $this->scopeConfig->getValue(
            $configPath,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        $expectedToken = trim($expectedToken);

        if ($expectedToken === '') {
            return ['success' => false, 'message' => 'Webhook authorization is not configured'];
        }

        if (stripos($expectedToken, 'Bearer ') === 0) {
            $expectedToken = trim(substr($expectedToken, 7));
        }

        $authHeader =
            $this->getRequest()->getHeader('Authorization')
            ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? null)
            ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null);

        $authHeader = trim((string) $authHeader);

        if ($authHeader === '') {
            return ['success' => false, 'message' => 'Missing Authorization header'];
        }

        if (stripos($authHeader, 'Bearer ') === 0) {
            $receivedToken = trim(substr($authHeader, 7));
        } else {
            $receivedToken = $authHeader;
        }

        if ($receivedToken === '') {
            return ['success' => false, 'message' => 'Missing bearer token'];
        }

        if (!hash_equals($expectedToken, $receivedToken)) {
            return ['success' => false, 'message' => 'Invalid webhook token'];
        }

        return null;
    }

    /**
     * ePay supplies the card fee in minor units. Apply it once before Magento
     * registers the payment so the order and PSP totals agree.
     */
    private function applyCardFee(
        \Magento\Sales\Api\Data\OrderInterface $order,
        \Magento\Sales\Api\Data\OrderPaymentInterface $payment,
        array $postData
    ): void {
        $feeInMinorUnits = (int)($postData['transaction']['fee'] ?? 0);
        $transactionCurrency = (string)($postData['transaction']['currency'] ?? '');
        $storeId = (int)$order->getStoreId();

        if (
            $feeInMinorUnits <= 0
            || $transactionCurrency !== (string)$order->getOrderCurrencyCode()
            || !$this->scopeConfig->isSetFlag(
                'payment/epayepicpayment/addsurchargetopayment',
                ScopeInterface::SCOPE_STORE,
                $storeId
            )
        ) {
            return;
        }

        $feeAmount = round($feeInMinorUnits / 100, 2);
        $appliedFee = (float)$payment->getAdditionalInformation('epay_card_fee_amount');
        if (abs($appliedFee - $feeAmount) < 0.0001) {
            return;
        }

        if ($appliedFee > 0.0) {
            $this->logger->warning('ePay callback card fee does not match the fee already stored on the order', [
                'order_id' => $order->getEntityId(),
                'stored_fee' => $appliedFee,
                'received_fee' => $feeAmount,
            ]);
            return;
        }

        $baseFeeAmount = $feeAmount;
        if ((string)$order->getBaseCurrencyCode() !== (string)$order->getOrderCurrencyCode()) {
            $rate = (float)$order->getBaseToOrderRate();
            if ($rate <= 0.0) {
                $this->logger->warning('ePay card fee was not applied because the order exchange rate is missing', [
                    'order_id' => $order->getEntityId(),
                ]);
                return;
            }
            $baseFeeAmount = round($feeAmount / $rate, 4);
        }

        $surchargeMode = (string)$this->scopeConfig->getValue(
            'payment/epayepicpayment/surchargemode',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($surchargeMode === SurchargeMode::SHIPPING) {
            $this->addSurchargeToShipping($order, $baseFeeAmount, $feeAmount);
        } else {
            $this->addSurchargeOrderItem($order, $baseFeeAmount, $feeAmount);
            $surchargeMode = SurchargeMode::ORDER_LINE;
        }

        $order->setGrandTotal((float)$order->getGrandTotal() + $feeAmount)
            ->setTotalDue((float)$order->getTotalDue() + $feeAmount)
            ->setBaseGrandTotal((float)$order->getBaseGrandTotal() + $baseFeeAmount)
            ->setBaseTotalDue((float)$order->getBaseTotalDue() + $baseFeeAmount);
        $payment->setAdditionalInformation('epay_card_fee_amount', $feeAmount);
        $payment->setAdditionalInformation('epay_card_fee_currency', $transactionCurrency);
        $payment->setAdditionalInformation('epay_card_fee_mode', $surchargeMode);
        $order->addCommentToStatusHistory(
            __('ePay card fee added: %1 %2.', number_format($feeAmount, 2, '.', ''), $transactionCurrency)
        );
    }

    private function addSurchargeOrderItem(
        \Magento\Sales\Api\Data\OrderInterface $order,
        float $baseFeeAmount,
        float $feeAmount
    ): void {
        $feeItem = $this->orderItemFactory->create();
        $feeItem->setSku('epay_surcharge_fee')
            ->setName((string)__('Surcharge fee'))
            ->setQtyOrdered(1)
            ->setProductType(\Magento\Catalog\Model\Product\Type::TYPE_VIRTUAL)
            ->setIsVirtual(1)
            ->setBasePrice($baseFeeAmount)
            ->setBasePriceInclTax($baseFeeAmount)
            ->setBaseOriginalPrice($baseFeeAmount)
            ->setBaseRowTotal($baseFeeAmount)
            ->setBaseRowTotalInclTax($baseFeeAmount)
            ->setPrice($feeAmount)
            ->setPriceInclTax($feeAmount)
            ->setOriginalPrice($feeAmount)
            ->setRowTotal($feeAmount)
            ->setRowTotalInclTax($feeAmount);

        $order->addItem($feeItem);
        $order->setBaseSubtotal((float)$order->getBaseSubtotal() + $baseFeeAmount)
            ->setBaseSubtotalInclTax((float)$order->getBaseSubtotalInclTax() + $baseFeeAmount)
            ->setSubtotal((float)$order->getSubtotal() + $feeAmount)
            ->setSubtotalInclTax((float)$order->getSubtotalInclTax() + $feeAmount);
    }

    private function addSurchargeToShipping(
        \Magento\Sales\Api\Data\OrderInterface $order,
        float $baseFeeAmount,
        float $feeAmount
    ): void {
        $order->setBaseShippingAmount((float)$order->getBaseShippingAmount() + $baseFeeAmount)
            ->setBaseShippingInclTax((float)$order->getBaseShippingInclTax() + $baseFeeAmount)
            ->setShippingAmount((float)$order->getShippingAmount() + $feeAmount)
            ->setShippingInclTax((float)$order->getShippingInclTax() + $feeAmount);
    }
    private function getOrderByIncrementId(string $incrementId): \Magento\Sales\Api\Data\OrderInterface
    {

        $searchCriteria = $this->searchCriteriaBuilderFactory->create()
            ->addFilter('increment_id', $incrementId, 'eq')
            ->setPageSize(1)
            ->setCurrentPage(1)
            ->create();
        $orders = $this->orderRepository->getList($searchCriteria)->getItems();
        $order = reset($orders);

        if (!$order) {
            throw new NoSuchEntityException(__('Order with increment_id "%1" was not found.', $incrementId));
        }

        return $order;
    }

}
