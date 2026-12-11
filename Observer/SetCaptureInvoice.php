<?php
declare(strict_types=1);

namespace Epay\Magento2EpicPaymentModule\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class SetCaptureInvoice implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        $payment = $observer->getEvent()->getPayment();
        if (str_starts_with((string)$payment->getMethod(), 'epayepicpayment')) {
            $payment->setData('epay_capture_invoice', $observer->getEvent()->getInvoice());
        }
    }
}
