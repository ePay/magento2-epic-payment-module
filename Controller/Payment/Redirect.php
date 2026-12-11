<?php
namespace Epay\Magento2EpicPaymentModule\Controller\Payment;

use Epay\Magento2EpicPaymentModule\Helper\EpayPaymentHelper;
use Epay\Magento2EpicPaymentModule\Model\Payment\LinkGenerator;
use Epay\Magento2EpicPaymentModule\Model\Payment\PaymentRegistrationChecker;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

class Redirect extends Action
{
    /** @var CheckoutSession */
    protected $checkoutSession;

    /** @var RedirectFactory */
    protected $resultRedirectFactory;

    /** @var LinkGenerator */
    protected $linkGenerator;

    private OrderRepositoryInterface $orderRepository;
    private PaymentRegistrationChecker $paymentRegistrationChecker;
    private LockManagerInterface $lockManager;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        RedirectFactory $resultRedirectFactory,
        LinkGenerator $linkGenerator,
        OrderRepositoryInterface $orderRepository,
        PaymentRegistrationChecker $paymentRegistrationChecker,
        LockManagerInterface $lockManager
    ) {
        parent::__construct($context);
        $this->checkoutSession      = $checkoutSession;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->linkGenerator        = $linkGenerator;
        $this->orderRepository = $orderRepository;
        $this->paymentRegistrationChecker = $paymentRegistrationChecker;
        $this->lockManager = $lockManager;
    }

    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setHeader('Cache-Control', 'no-store', true);
        $orderId = (int)$this->checkoutSession->getLastOrderId();
        if ($orderId <= 0) {
            return $redirect->setPath('checkout/cart');
        }

        $lockName = EpayPaymentHelper::ORDER_PAYMENT_LOCK_PREFIX . $orderId;
        if (!$this->lockManager->lock($lockName, 3)) {
            return $redirect->setPath('epay/payment/accept');
        }

        try {
            $order = $this->orderRepository->get($orderId);
            $payment = $order->getPayment();
            if (!$payment || !$this->linkGenerator->supportsPaymentMethod((string)$payment->getMethod())) {
                return $redirect->setPath('checkout/cart');
            }

            if ($this->paymentRegistrationChecker->hasPaymentReference($order)) {
                return $redirect->setPath('epay/payment/accept');
            }

            if ($order->getState() !== Order::STATE_PENDING_PAYMENT) {
                return $redirect->setPath('checkout/cart');
            }

            return $redirect->setUrl($this->linkGenerator->generateLink($order));
        } catch (NoSuchEntityException $exception) {
            return $redirect->setPath('checkout/cart');
        } catch (LocalizedException $exception) {
            $this->messageManager->addNoticeMessage(__('We are verifying your payment. Please wait before trying again.'));
            return $redirect->setPath('epay/payment/accept');
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }
}
