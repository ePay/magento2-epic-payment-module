<?php
namespace Epay\Magento2EpicPaymentModule\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\Controller\Result\Redirect;

class Failure extends Action
{
    public function execute(): Redirect
    {
        $this->messageManager->addErrorMessage(
            __('We could not confirm this payment attempt. Check your order before trying again.')
        );

        return $this->resultRedirectFactory->create()->setPath('checkout/cart');
    }
}
