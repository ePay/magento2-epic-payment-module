# ePay Payment Solutions - Gateway for Magento 2

**Version:** 4.0.47
**License:** MIT

Integrates the ePay payment gateway with Magento 2.

## Description

Important: This module must only be installed by merchants using ePay's EPIC payment gateway. It is not compatible with the ePay Classic gateway.

With ePay Payment Solutions for Magento 2, merchants can offer the ePay payment window in checkout and manage ePay payments directly from Magento administration.

## Features

- Receive payments securely through the ePay payment window.
- Capture, refund, and void payments from the Magento order view.
- Create payment links for eligible unpaid orders from Magento administration.
- Offer Anyday, Apple Pay, Google Pay, Klarna, MobilePay, Swish, and ViaBill as separate checkout payment methods.
- Configure payment-method availability by country and currency.
- Configure checkout card logos without changing the payment methods accepted by the merchant.
- Optionally send customer, invoice, and order-line data to the payment window; this data is always sent for Anyday, Klarna, and ViaBill.
- Display a configurable consumer-credit warning for Anyday, Klarna, and ViaBill.
- Support instant capture when the goods are supplied immediately.
- Configure whether ePay surcharge fees are added as an order line or to shipping & handling.
- Restore the customer's cart after a cancelled or failed payment when possible.
- Support optional age verification based on product and category configuration.

## Requirements

- Magento 2.
- An ePay account with an API key and Point of Sale ID.
- A publicly reachable HTTPS URL for the payment callback.

## Installation

Install the module using Composer:

```bash
composer require epay/magento2-epic-payment-module
php bin/magento module:enable Epay_Magento2EpicPaymentModule
php bin/magento setup:upgrade
php bin/magento cache:flush
```

Then configure and enable the payment method in **Stores > Configuration > Sales > Payment Methods > ePay Payment Solutions**.

## Configuration

Configure the following values in Magento administration:

- API Key
- Point of Sale ID
- Webhook Authorization token
- Instant capture, invoice data, cancelled-payment order status, and age-verification settings as required

Enable and configure separate payment methods only when they are enabled for the merchant's Point of Sale.

## External Services

This module connects to ePay's payment services to process online payments securely.

When a customer starts a payment, the module creates and manages payment sessions, receives payment-status callbacks, and performs capture, refund, or void operations. These connections are required for the module to process payments.

### Data sent to ePay

- Order reference, amount, and currency.
- Customer IP address and optional customer or invoice data when enabled.
- Order lines when invoice data is enabled.
- Transaction and payment-session identifiers.
- Age-verification data only when the merchant enables the feature.

During capture, refund, and void operations, the module sends the ePay transaction reference and applicable amount. No card data is stored or processed by Magento or this module; payment details are handled by ePay's payment window and infrastructure.

### Purpose and provider

The data is necessary to authorize and complete payments, issue refunds, void authorizations, display payment status, and perform optional age verification.

All payment transactions are handled by ePay Payment Solutions.

- Service website: <https://epay.eu>
- Terms of use: <https://epay.eu/terms>
- Privacy policy: <https://epay.eu/privacy>
- Service API endpoint: <https://payments.epay.eu>

## Changelog

### 4.0.47

- Fix checkout redirects for MobilePay, Apple Pay, Google Pay, Anyday, Klarna, Swish, and ViaBill. Orders placed with these dedicated methods now start in `pending_payment` so customers reach the ePay payment window instead of an empty cart.

### 4.0.46

- Add Apple Pay, Google Pay, and MobilePay as selectable logos for the main ePay payment method in checkout.
- Omit `allowedPaymentMethods` from payment session and payment link requests for the main ePay payment method so ePay uses the Point of Sale configuration. Dedicated payment methods still send their own filters.

### 4.0.45

- Support multiple partial captures against the same ePay authorization when the payment method and acquirer agreement allow it. Record each invoice capture as a separate Magento transaction with its own ePay operation ID.
- Allow merchants to void the remaining authorization after a partial capture while preserving the amount already captured.
- Preserve capture and void attempts across retries and reconcile uncertain results with ePay before submitting another operation. Run `bin/magento setup:upgrade` to create the payment-attempt table.

### 4.0.44

- Keep canceled orders canceled when ePay sends a late successful payment notification and log the order and transaction references for reconciliation.
- Process expiry notifications only for the current payment session and matching Point of Sale on orders still awaiting payment. Ignore duplicate expiry notifications.
- Return customers from the payment failure page to the cart without canceling the order.
- Prevent the checkout redirect from starting another payment session for an order with a recorded payment. Reuse an existing payment window when ePay confirms the session is pending, and create a replacement only after confirmed expiry.
- Disable full-page caching on the payment return page and show a neutral payment status when the checkout session is unavailable.

### 4.0.43

- Send order confirmation emails for all ePay payment methods only after ePay reports a successful payment.

### 4.0.42

- Verify the ePay payment-session status before restoring a customer's cart after returning from the payment window, preventing a new checkout after a completed payment.

### 4.0.41

- Disabled the main ePay payment method by default; merchants must now enable it explicitly in Magento configuration.

### 4.0.40

- Report expired ePay payment sessions to Magento and handle the final session state without treating failed retryable attempts as canceled orders.

### 4.0.39

- Prevented MSI inventory processing from resolving the synthetic surcharge order line as a catalog product when saving an invoice.

### 4.0.38

- Removed deprecated `curl_close()` calls to maintain payment processing compatibility with PHP 8.5.

### 4.0.37

- Updated the visual prominence of the configurable BNPL warning text in Luma checkout.

### 4.0.36

- Added mandatory invoice data and a configurable consumer-credit warning for Anyday, Klarna, and ViaBill payments.
- Improved Magento configuration guidance for ePay payment settings.

### 4.0.35

- Prevented Magento from recording capture, refund, or void operations when ePay returns an error, an unsuccessful response, or a transport failure.

### 4.0.34

- Added the option to retain an authorized payment when an order is edited, with a secure admin action to move it to the edited order.

### 4.0.33

- Added configurable surcharge-fee handling, including order-line and shipping modes.

### 4.0.32

- Synchronize release tags to the GitHub mirror.

### 4.0.31

- Updated the module documentation.

### 4.0.30

- Maintenance release.

### 4.0.28

- Added payment links for eligible unpaid orders in Magento administration.

### 4.0.26

- Added configurable checkout card logos and separate payment-method options.

### 4.0.24

- Added Hyvä Checkout compatibility support.
