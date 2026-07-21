<?php

namespace Drupal\commerce_pawapay\Plugin\Commerce\PaymentMethodType;

use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentMethodType\PaymentMethodTypeBase;

/**
 * Provides the PawaPay payment method type.
 *
 * @CommercePaymentMethodType(
 *   id = "pawapay",
 *   label = @Translation("PawaPay"),
 *   create_label = @Translation("PawaPay Mobile Money")
 * )
 */
class PawaPay extends PaymentMethodTypeBase {

  /**
   * {@inheritdoc}
   */
  public function buildLabel(PaymentMethodInterface $payment_method) {
    if ($payment_method->hasField('pawapay_phone_number') && !$payment_method->get('pawapay_phone_number')->isEmpty()) {
      return $this->t('Mobile Money - @number', [
        '@number' => $payment_method->get('pawapay_phone_number')->value,
      ]);
    }
    return $this->t('Mobile Money');
  }

}
