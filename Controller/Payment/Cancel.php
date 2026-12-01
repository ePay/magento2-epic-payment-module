<?php
namespace Epay\Magento2EpicPaymentModule\Controller\Payment;

use Epay\Magento2EpicPaymentModule\Model\Payment\EpayHandler;
use Epay\Magento2EpicPaymentModule\Model\Payment\PaymentRegistrationChecker;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Store\Model\ScopeInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

class Cancel extends Action
{
    /** @var CheckoutSession */
    protected $checkoutSession;

    /** @var OrderRepositoryInterface */
    protected $orderRepository;

    /** @var ScopeConfigInterface */
    protected $scopeConfig;

    /** @var EpayHandler */
    protected $epayHandler;

    /** @var PaymentRegistrationChecker */
    protected $paymentRegistrationChecker;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        OrderRepositoryInterface $orderRepository,
        ScopeConfigInterface $scopeConfig,
        EpayHandler $epayHandler,
        PaymentRegistrationChecker $paymentRegistrationChecker
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->orderRepository = $orderRepository;
        $this->scopeConfig = $scopeConfig;
        $this->epayHandler = $epayHandler;
        $this->paymentRegistrationChecker = $paymentRegistrationChecker;
    }

    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultRedirectFactory->create();

        $orderId = (int)$this->checkoutSession->getLastOrderId();
        if (!$orderId) {
            return $resultRedirect->setPath('checkout/cart');
        }

        try {
            $order = $this->orderRepository->get($orderId);
            $storeId = (int)$order->getStoreId();

            if ($this->paymentRegistrationChecker->isPaymentRegistered($order)) {
                return $resultRedirect->setPath('checkout/onepage/success');
            }

            if ($this->hasSuccessfulEpayPayment($order, $storeId)) {
                $this->messageManager->addNoticeMessage(
                    __('Your payment is being processed. Please wait.')
                );

                return $resultRedirect->setPath('epay/payment/accept');
            }

            $orderStatusAfterCancelPayment = (string)$this->scopeConfig->getValue(
                'payment/epayepicpayment/orderStatusAfterCancelPayment',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );

            if ($orderStatusAfterCancelPayment === 'canceled' && $order->canCancel()) {
                $order->cancel();
                $this->orderRepository->save($order);
            }

            $this->checkoutSession->restoreQuote();

            $this->messageManager->addNoticeMessage(
                __('Payment was canceled and your cart has been restored.')
            );
        } catch (\Throwable $e) {
            $this->messageManager->addNoticeMessage(
                __('We are verifying your payment. Please wait before trying again.')
            );

            return $resultRedirect->setPath('epay/payment/accept');
        }

        return $resultRedirect->setPath('checkout/cart');
    }

    private function hasSuccessfulEpayPayment(Order $order, int $storeId): bool
    {
        $sessionId = trim((string)$order->getPayment()->getAdditionalInformation('epay_payment_session_id'));
        if ($sessionId === '') {
            return false;
        }

        $apiKey = trim((string)$this->scopeConfig->getValue(
            'payment/epayepicpayment/apikey',
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        if ($apiKey === '') {
            return false;
        }

        $this->epayHandler->setAuthData($apiKey);
        $paymentSession = $this->epayHandler->getPaymentSession($sessionId);

        return isset($paymentSession->transaction->state)
            && $paymentSession->transaction->state === 'SUCCESS';
    }
}
