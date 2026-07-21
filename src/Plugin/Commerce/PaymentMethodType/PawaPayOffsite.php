<?php

namespace Drupal\commerce_pawapay\Plugin\Commerce\PaymentMethodType;

use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentMethodType\PaymentMethodTypeBase;

/**
 * Provides the PawaPay Offsite payment method type.
 *
 * @CommercePaymentMethodType(
 *   id = "pawapay_offsite",
 *   label = @Translation("PawaPay Payment Page"),
 *   create_label = @Translation("PawaPay Checkout")
 * )
 */
class PawaPayOffsite extends PaymentMethodTypeBase {

  /**
   * {@inheritdoc}
   */
  public function buildLabel(PaymentMethodInterface $payment_method) {
    return $this->t('PawaPay (Redirect)');
  }

}
