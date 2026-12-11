<?php
declare(strict_types=1);

namespace Epay\Magento2EpicPaymentModule\Model\Payment;

use Magento\Framework\Exception\LocalizedException;
use NumberFormatter;

final class MinorUnits
{
    public static function fromAmount($amount, string $currency): int
    {
        $formatter = new NumberFormatter('en', NumberFormatter::CURRENCY);
        if (!preg_match('/^[A-Z]{3}$/D', $currency)
            || !$formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency)
            || !preg_match('/^(\d+)(?:\.(\d+))?$/D', (string)$amount, $parts)
        ) {
            throw new LocalizedException(__('The ePay payment amount or currency is invalid.'));
        }

        $precision = (int)$formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);
        $fraction = str_pad($parts[2] ?? '', $precision + 1, '0');
        $units = ltrim($parts[1] . substr($fraction, 0, $precision), '0') ?: '0';
        if ($fraction[$precision] >= '5') {
            $units = bcadd($units, '1', 0);
        }
        if (bccomp($units, (string)PHP_INT_MAX, 0) > 0) {
            throw new LocalizedException(__('The ePay payment amount is out of range.'));
        }

        return (int)$units;
    }
}
