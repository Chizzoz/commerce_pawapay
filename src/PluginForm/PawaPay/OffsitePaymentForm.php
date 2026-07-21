<?php

namespace Drupal\commerce_pawapay\PluginForm\PawaPay;

use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

class OffsitePaymentForm extends BasePaymentOffsiteForm {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $this->entity;
    /** @var \Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway\PawaPayOffsite $payment_gateway_plugin */
    $payment_gateway_plugin = $payment->getPaymentGateway()->getPlugin();

    $order = $payment->getOrder();
    $amount = $payment->getAmount();
    
    $uuid_service = \Drupal::service('uuid');
    $deposit_id = $uuid_service->generate();

    // Set the remote ID early so onReturn can find it.
    $payment->setRemoteId($deposit_id);
    $payment->save();

    // Prepare return URL where PawaPay will redirect the customer after payment.
    // Ensure we handle absolute routing correctly.
    $return_url = $form['#return_url'];

    // If the order has billing profile, fetch phone, else default or omit
    $phone_number = ''; // User inputs this on PawaPay page if not provided.
    if ($billing_profile = $order->getBillingProfile()) {
       if ($billing_profile->hasField('field_phone') && !$billing_profile->get('field_phone')->isEmpty()) {
          $phone_number = $billing_profile->get('field_phone')->value;
       }
    }

    $payload = [
      'depositId' => $deposit_id,
      'returnUrl' => $return_url,
      'customerMessage' => 'Payment for Order ' . $order->getOrderNumber(),
      'amountDetails' => [
        'amount' => number_format((float) $amount->getNumber(), 2, '.', ''),
        'currency' => $amount->getCurrencyCode(),
      ],
      'language' => 'EN',
      // We could infer country or set a generic standard, defaulting to ZMB per example
      'country' => 'ZMB',
      'reason' => 'Order ' . ($order->getOrderNumber() ?: $order->id()),
    ];

    if (!empty($phone_number)) {
       $payload['phoneNumber'] = ltrim($phone_number, '+');
    }

    // Attempt the API request to get the redirect URL
    try {
      $response = $payment_gateway_plugin->doRequest('POST', '/paymentpage', $payload);

      if (isset($response['redirectUrl'])) {
        $redirect_url = $response['redirectUrl'];
        return $this->buildRedirectForm($form, $form_state, $redirect_url, [], self::REDIRECT_GET);
      } else {
        throw new PaymentGatewayException('No redirect URL returned by PawaPay endpoint.');
      }
    } catch (\Drupal\commerce\Response\NeedsRedirectException $e) {
      // Allow the redirect exception to bubble up so Drupal can perform the redirect.
      throw $e;
    } catch (\Throwable $e) {
      \Drupal::logger('commerce_pawapay')->error('Failed to generate off-site payment redirect: @class - @message - @trace', [
        '@class' => get_class($e),
        '@message' => $e->getMessage(),
        '@trace' => $e->getTraceAsString()
      ]);
      throw new PaymentGatewayException('Failed to communicate with PawaPay. Please try again later.');
    }
  }

}
