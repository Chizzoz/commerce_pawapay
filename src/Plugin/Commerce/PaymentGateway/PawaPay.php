<?php

namespace Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\HasPaymentInstructionsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OnsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\Core\Form\FormStateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Component\Serialization\Json;

/**
 * Provides the PawaPay payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "pawapay",
 *   label = "PawaPay",
 *   display_label = "PawaPay Mobile Money",
 *   forms = {
 *     "add-payment-method" = "Drupal\commerce_pawapay\PluginForm\PawaPay\PaymentMethodAddForm",
 *   },
 *   payment_method_types = {"pawapay"},
 * )
 */
class PawaPay extends OnsitePaymentGatewayBase implements HasPaymentInstructionsInterface, SupportsRefundsInterface {

  use PawaPaySignatureTrait;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The token service.
   *
   * @var \Drupal\Core\Utility\Token
   */
  protected $token;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->setHttpClient($container->get('http_client'));
    $instance->token = $container->get('token');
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
      'instructions' => [
        'value' => '',
        'format' => 'plain_text',
      ],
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

    $form['instructions'] = [
      '#type' => 'text_format',
      '#title' => $this->t('Payment instructions'),
      '#description' => $this->t('Shown to customers at the end of checkout. e.g. "Please approve the prompt on your mobile phone."'),
      '#default_value' => $this->configuration['instructions']['value'],
      '#format' => $this->configuration['instructions']['format'],
    ];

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
    
    // Check if mode is coming from base class submission
    $values = $form_state->getValue($form['#parents']);
    $this->configuration['instructions'] = $values['instructions'];
    $this->configuration['sandbox_token'] = $values['sandbox_token'];
    $this->configuration['production_token'] = $values['production_token'];
    $this->submitSignatureConfigurationForm($form, $form_state);
  }

  /**
   * Gets the PawaPay API base URL.
   *
   * @return string
   *   The base URL.
   */
  protected function getApiUrl() {
    return $this->getMode() === 'live' ? 'https://api.pawapay.io/v2' : 'https://api.sandbox.pawapay.io/v2';
  }

  protected function getApiToken() {
    $config = $this->getConfiguration();
    return $this->getMode() === 'live' ? $config['production_token'] : $config['sandbox_token'];
  }

  /**
   * Dispatches a request to PawaPay API.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $endpoint
   *   The endpoint path (e.g., '/deposits').
   * @param array $body
   *   The request body.
   *
   * @return array
   *   The API response.
   *
   * @throws \Drupal\commerce_payment\Exception\PaymentGatewayException
   *   If the request fails.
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

    // Log the outgoing request for debugging
    \Drupal::logger('commerce_pawapay')->debug('PawaPay API Request: @method @url | Headers: @headers | Body: @body', [
      '@method' => $method,
      '@url' => $url,
      '@headers' => print_r($log_headers, TRUE),
      '@body' => $body_string === '' ? 'None' : $body_string,
    ]);

    try {
      $response = $this->httpClient->request($method, $url, $options);
      $response_body = $response->getBody()->getContents();
      
      \Drupal::logger('commerce_pawapay')->debug('PawaPay API Response: @response', [
        '@response' => $response_body,
      ]);
      
      $result = Json::decode($response_body);
      return $result;
    }
    catch (RequestException $e) {
      $message = $e->getMessage();
      if ($e->hasResponse()) {
        $responseBody = $e->getResponse()->getBody()->getContents();
        \Drupal::logger('commerce_pawapay')->error('PawaPay API Error Response: @response', [
          '@response' => $responseBody,
        ]);
        $errorData = Json::decode($responseBody);
        if (isset($errorData['message'])) {
          $message = $errorData['message'];
        }
      } else {
         \Drupal::logger('commerce_pawapay')->error('PawaPay API Request Exception: @message', [
          '@message' => $message,
        ]);
      }
      throw new PaymentGatewayException(sprintf('PawaPay API Request Failed: %s', $message));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function createPayment(PaymentInterface $payment, $capture = TRUE) {
    if ($payment->getState()->value !== 'new') {
      throw new \InvalidArgumentException('The provided payment is in an invalid state.');
    }

    /** @var \Drupal\commerce_payment\Entity\PaymentMethodInterface $payment_method */
    $payment_method = $payment->getPaymentMethod();
    if (!$payment_method) {
      throw new \InvalidArgumentException('The provided payment has no payment method referenced.');
    }

    $order = $payment->getOrder();
    $amount = $payment->getAmount();
    
    // Generate an ID for the deposit
    // AUUID is required by PawaPay
    $uuid_service = \Drupal::service('uuid');
    $deposit_id = $uuid_service->generate();

    // Initialize values from payment method.
    $provider = NULL;
    $phone_number = NULL;
    
    // Check if the custom fields exist on the payment method entity.
    if ($payment_method->hasField('pawapay_provider') && !$payment_method->get('pawapay_provider')->isEmpty()) {
       $provider = $payment_method->get('pawapay_provider')->value;
    }
    if ($payment_method->hasField('pawapay_phone_number') && !$payment_method->get('pawapay_phone_number')->isEmpty()) {
       $phone_number = $payment_method->get('pawapay_phone_number')->value;
    }

    if (empty($provider) || empty($phone_number)) {
      \Drupal::logger('commerce_pawapay')->error('Payment creation failed: Missing provider or phone number for payment method @id', [
        '@id' => $payment_method->id(),
      ]);
      throw new PaymentGatewayException('The payment method is missing required mobile money information (provider or phone number).');
    }

    $payload = [
      'amount' => number_format((float) $amount->getNumber(), 2, '.', ''),
      'currency' => $amount->getCurrencyCode(),
      'depositId' => $deposit_id,
      'payer' => [
        'type' => 'MMO',
        'accountDetails' => [
          'provider' => $provider,
          'phoneNumber' => ltrim($phone_number, '+'),
        ],
      ],
      'clientReferenceId' => $order->getOrderNumber() ?: 'ORD-' . $order->id(),
      'customerMessage' => 'Payment for Order ' . $order->id(),
    ];

    $response = $this->doRequest('POST', '/deposits', $payload);

    if (isset($response['status']) && $response['status'] === 'ACCEPTED') {
      // The deposit request was accepted. 
      $payment->setRemoteId($deposit_id);
      $payment->set('state', 'authorization');
      
      // Let's do an immediate check to see if it's already COMPLETED
      try {
        $status_response = $this->doRequest('GET', '/deposits/' . $deposit_id);
        if (isset($status_response['data']['status'])) {
           if ($status_response['data']['status'] === 'COMPLETED') {
             $payment->set('state', 'completed');
           } elseif ($status_response['data']['status'] === 'FAILED') {
             throw new PaymentGatewayException('The deposit request failed immediately.');
           }
        }
      } catch (\Exception $e) {
        // Status check failed, leave as authorization and rely on webhooks/polling.
        \Drupal::logger('commerce_pawapay')->warning('Immediate status check failed for deposit ID @id: @message', [
          '@id' => $deposit_id,
          '@message' => $e->getMessage(),
        ]);
      }

      $payment->save();

    } else {
      $error_msg = isset($response['message']) ? $response['message'] : 'Unknown error.';
      throw new PaymentGatewayException('PawaPay deposit initiation failed: ' . $error_msg);
    }
  }

  /**
   * Checks the remote status of a payment.
   *
   * @param \Drupal\commerce_payment\Entity\PaymentInterface $payment
   *   The payment.
   *
   * @throws \Drupal\commerce_payment\Exception\PaymentGatewayException
   *   If the request fails.
   */
  public function checkPaymentStatus(PaymentInterface $payment) {
    if (!$deposit_id = $payment->getRemoteId()) {
      return;
    }

    $response = $this->doRequest('GET', '/deposits/' . $deposit_id);

    // The API structure for GET deposits typically returns data wrapped in a 'data' key or directly.
    $remote_status = NULL;
    if (isset($response['data']['status'])) {
      $remote_status = $response['data']['status'];
    } elseif (isset($response['status'])) {
      $remote_status = $response['status'];
    }

    if ($remote_status) {
      $old_state = $payment->getState()->getId();

      switch ($remote_status) {
        case 'COMPLETED':
          $payment->setState('completed');
          break;

        case 'FAILED':
        case 'REJECTED':
          $payment->setState('failed');
          break;
      }

      if ($payment->getState()->getId() !== $old_state) {
        \Drupal::logger('commerce_pawapay')->info('Payment @id updated from @old up to @new based on remote status @status.', [
          '@id' => $payment->id(),
          '@old' => $old_state,
          '@new' => $payment->getState()->getId(),
          '@status' => $remote_status,
        ]);
        $payment->save();
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function refundPayment(PaymentInterface $payment, ?\Drupal\commerce_price\Price $amount = NULL) {
    $this->assertPaymentState($payment, ['completed', 'partially_refunded']);
    
    // If not specified, refund the entire amount.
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

  /**
   * {@inheritdoc}
   */
  public function createPaymentMethod(PaymentMethodInterface $payment_method, array $payment_details) {
    // PawaPay is an off-site/direct MMO push model, we don't strictly "tokenize"
    // cards like Stripe. However, our PaymentMethodAddForm saves the phone number.
    // The base method exists to satisfy SupportsCreatingPaymentMethodsInterface logic
    // if $payment_method->save() isn't already called earlier.
    
    $payment_method->setReusable(FALSE);
    $payment_method->save();
  }

  /**
   * {@inheritdoc}
   */
  public function deletePaymentMethod(PaymentMethodInterface $payment_method) {
    // We don't have remote records to delete for Mobile Money numbers.
    // Just delete the local entity.
    $payment_method->delete();
  }

  /**
   * {@inheritdoc}
   */
  public function buildPaymentInstructions(PaymentInterface $payment) {
    $instructions = [];
    if (!empty($this->configuration['instructions']['value'])) {
      $instructions_text = $this->token->replace($this->configuration['instructions']['value'], [
        'commerce_order' => $payment->getOrder(),
        'commerce_payment' => $payment,
      ]);
      $instructions = [
        '#type' => 'processed_text',
        '#text' => $instructions_text,
        '#format' => $this->configuration['instructions']['format'],
      ];
    }
    return $instructions;
  }

}
