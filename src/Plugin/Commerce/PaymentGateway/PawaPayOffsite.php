<?php

namespace Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpFoundation\Request;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Component\Serialization\Json;

/**
 * Provides the PawaPay Off-site payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "pawapay_offsite",
 *   label = "PawaPay (Redirect to Payment Page)",
 *   display_label = "PawaPay",
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_pawapay\PluginForm\PawaPay\OffsitePaymentForm",
 *   },
 *   payment_method_types = {"pawapay_offsite"},
 * )
 */
class PawaPayOffsite extends OffsitePaymentGatewayBase implements SupportsRefundsInterface {

  use PawaPaySignatureTrait;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->setHttpClient($container->get('http_client'));
    return $instance;
  }

  /**
   * Sets the HTTP client.
   *
   * @param \GuzzleHttp\ClientInterface $client
   *   The HTTP client.
   */
  public function setHttpClient(ClientInterface $client) {
    $this->httpClient = $client;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'sandbox_token' => '',
      'production_token' => '',
      'signature_key_id' => '',
      'signature_private_key' => '',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    $form = $this->buildSignatureConfigurationForm($form, $form_state);

    $form['sandbox_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sandbox API Token'),
      '#default_value' => $this->configuration['sandbox_token'],
      '#maxlength' => 1024,
      '#states' => [
        'visible' => [
          ':input[name="configuration[' . $this->pluginId . '][mode]"]' => ['value' => 'test'],
        ],
      ],
    ];

    $form['production_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Production API Token'),
      '#default_value' => $this->configuration['production_token'],
      '#maxlength' => 1024,
      '#states' => [
        'visible' => [
          ':input[name="configuration[' . $this->pluginId . '][mode]"]' => ['value' => 'live'],
        ],
      ],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    
    $values = $form_state->getValue($form['#parents']);
    $this->configuration['sandbox_token'] = $values['sandbox_token'];
    $this->configuration['production_token'] = $values['production_token'];
    $this->submitSignatureConfigurationForm($form, $form_state);
  }

  protected function getApiUrl() {
    return $this->getMode() === 'live' ? 'https://api.pawapay.io/v2' : 'https://api.sandbox.pawapay.io/v2';
  }

  protected function getApiToken() {
    $config = $this->getConfiguration();
    return $this->getMode() === 'live' ? $config['production_token'] : $config['sandbox_token'];
  }

  /**
   * Dispatches a request to PawaPay API.
   */
  public function doRequest($method, $endpoint, array $body = []) {
    $url = $this->getApiUrl() . $endpoint;
    $headers = [
      'Authorization' => 'Bearer ' . $this->getApiToken(),
      'Content-Type' => 'application/json',
      'Accept' => 'application/json',
    ];

    $body_string = empty($body) ? '' : $this->encodeBody($body);
    $this->addPawaPayRequestSignatureHeaders($headers, $method, $endpoint, $body);

    $options = [
      'headers' => $headers,
    ];

    if ($body_string !== '') {
      $options['body'] = $body_string;
    }

    $log_headers = $options['headers'];
    if (isset($log_headers['Authorization'])) {
      $log_headers['Authorization'] = 'Bearer ********';
    }

    \Drupal::logger('commerce_pawapay')->debug('PawaPay Offsite API Request: @method @url | Headers: @headers | Body: @body', [
      '@method' => $method,
      '@url' => $url,
      '@headers' => print_r($log_headers, TRUE),
      '@body' => $body_string === '' ? 'None' : $body_string,
    ]);

    try {
      $response = $this->httpClient->request($method, $url, $options);
      $response_body = $response->getBody()->getContents();
      
      \Drupal::logger('commerce_pawapay')->debug('PawaPay Offsite API Response: @response', [
        '@response' => $response_body,
      ]);
      
      return Json::decode($response_body);
    }
    catch (RequestException $e) {
      $message = $e->getMessage();
      if ($e->hasResponse()) {
        $responseBody = $e->getResponse()->getBody()->getContents();
        \Drupal::logger('commerce_pawapay')->error('PawaPay Offsite API Error Response: @response', [
          '@response' => $responseBody,
        ]);
        $errorData = Json::decode($responseBody);
        if (isset($errorData['message'])) {
          $message = $errorData['message'];
        }
      } else {
         \Drupal::logger('commerce_pawapay')->error('PawaPay Offsite API Request Exception: @message', [
          '@message' => $message,
        ]);
      }
      throw new PaymentGatewayException(sprintf('PawaPay API Request Failed: %s', $message));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onReturn(OrderInterface $order, Request $request) {
    // PawaPay returns the depositId as a query parameter usually, or we can look it up from the latest payment.
    $deposit_id = $request->query->get('depositId');
    
    $payment_storage = \Drupal::entityTypeManager()->getStorage('commerce_payment');
    $payments = $payment_storage->loadByProperties(['order_id' => $order->id(), 'payment_gateway' => $this->parentEntity->id()]);
    if (empty($payments)) {
      throw new PaymentGatewayException('Payment not found for order.');
    }
    
    // Get the most recent payment
    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = end($payments);
    
    if (empty($deposit_id)) {
      $deposit_id = $payment->getRemoteId();
    }

    if (empty($deposit_id)) {
       throw new PaymentGatewayException('No remote deposit ID associated with this payment.');
    }

    $this->checkPaymentStatus($payment);
  }

  /**
   * Checks the status of a payment from PawaPay and updates it.
   *
   * @param \Drupal\commerce_payment\Entity\PaymentInterface $payment
   *   The payment to check.
   *
   * @throws \Drupal\commerce_payment\Exception\PaymentGatewayException
   *   Thrown if the API request fails.
   */
  public function checkPaymentStatus(PaymentInterface $payment) {
    if (!$deposit_id = $payment->getRemoteId()) {
      throw new PaymentGatewayException('Payment remote ID is missing.');
    }

    // Defensive check: If the payment is already finalized, don't hit the API.
    if (in_array($payment->getState()->getId(), ['completed', 'failed', 'refunded'])) {
      return;
    }

    $old_state = $payment->getState()->getId();
    $response = $this->doRequest('GET', '/deposits/' . $deposit_id);

    if (isset($response['data']['status'])) {
      $status = $response['data']['status'];

      switch ($status) {
        case 'COMPLETED':
          $payment->setState('completed');
          break;

        case 'FAILED':
        case 'REJECTED':
          $payment->setState('failed');
          break;
      }

      if ($payment->getState()->getId() !== $old_state) {
        \Drupal::logger('commerce_pawapay')->info('Offsite Payment @id updated from @old to @new based on remote status @status.', [
          '@id' => $payment->id(),
          '@old' => $old_state,
          '@new' => $payment->getState()->getId(),
          '@status' => $status,
        ]);
        $payment->save();
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onCancel(OrderInterface $order, Request $request) {
    \Drupal::messenger()->addMessage($this->t('You have canceled the payment process.'), 'warning');
  }

  /**
   * {@inheritdoc}
   */
  public function refundPayment(PaymentInterface $payment, ?\Drupal\commerce_price\Price $amount = NULL) {
    $this->assertPaymentState($payment, ['completed', 'partially_refunded']);
    
    $amount = $amount ?: $payment->getAmount();
    $this->assertRefundAmount($payment, $amount);

    $uuid_service = \Drupal::service('uuid');
    $refund_id = $uuid_service->generate();

    $payload = [
      'refundId' => $refund_id,
      'depositId' => $payment->getRemoteId(),
      'amount' => number_format((float) $amount->getNumber(), 2, '.', ''),
      'currency' => $amount->getCurrencyCode(),
    ];

    $response = $this->doRequest('POST', '/refunds', $payload);

    if (isset($response['status']) && ($response['status'] === 'ACCEPTED' || $response['status'] === 'COMPLETED')) {
      $old_refunded_amount = $payment->getRefundedAmount();
      $new_refunded_amount = $old_refunded_amount->add($amount);
      if ($new_refunded_amount->lessThan($payment->getAmount())) {
        $payment->state = 'partially_refunded';
      }
      else {
        $payment->state = 'refunded';
      }
      $payment->setRefundedAmount($new_refunded_amount);
      $payment->save();
    } else {
      $error_msg = isset($response['message']) ? $response['message'] : 'Unknown error.';
      throw new PaymentGatewayException('PawaPay refund initiation failed: ' . $error_msg);
    }
  }

}
