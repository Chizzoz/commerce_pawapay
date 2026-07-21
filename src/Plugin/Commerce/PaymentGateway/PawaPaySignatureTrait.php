<?php

namespace Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormStateInterface;

trait PawaPaySignatureTrait {

  /**
   * Adds form fields for signing financial requests.
   */
  protected function buildSignatureConfigurationForm(array $form, FormStateInterface $form_state) {
    $form['signature_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Signed request settings'),
      '#description' => $this->t('Configure a signing key and key ID when signed requests are enabled in the PawaPay Dashboard.'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $form['signature_settings']['signature_key_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Signature key ID'),
      '#default_value' => $this->configuration['signature_key_id'] ?? '',
      '#description' => $this->t('The key ID you uploaded in the PawaPay Dashboard for your signing public key.'),
    ];

    $form['signature_settings']['signature_private_key'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Signature private key'),
      '#default_value' => $this->configuration['signature_private_key'] ?? '',
      '#description' => $this->t('Paste the PEM-formatted private key used to sign financial requests.'),
      '#rows' => 8,
    ];

    return $form;
  }

  /**
   * Saves signing configuration values.
   */
  protected function submitSignatureConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValue($form['#parents']);
    $signature_settings = $values['signature_settings'] ?? $values;
    $this->configuration['signature_key_id'] = $signature_settings['signature_key_id'] ?? $values['signature_key_id'] ?? '';
    $this->configuration['signature_private_key'] = $signature_settings['signature_private_key'] ?? $values['signature_private_key'] ?? '';
  }

  /**
   * Adds PawaPay signature headers to a request when signing is configured.
   */
  protected function addPawaPayRequestSignatureHeaders(array &$headers, string $method, string $endpoint, array $body = []) {
    $config = $this->getConfiguration();

    if (empty($config['signature_key_id']) || empty($config['signature_private_key'])) {
      return;
    }

    $private_key = openssl_pkey_get_private($config['signature_private_key']);
    if ($private_key === FALSE) {
      throw new PaymentGatewayException($this->t('Unable to load PawaPay signing private key.')); 
    }

    $key_details = openssl_pkey_get_details($private_key);
    if ($key_details === FALSE) {
      throw new PaymentGatewayException($this->t('Unable to read PawaPay signing private key details.'));
    }

    $api_url = $this->getApiUrl();
    $parsed_api_url = parse_url($api_url);
    $authority = $parsed_api_url['host'] . (!empty($parsed_api_url['port']) ? ':' . $parsed_api_url['port'] : '');

    // The @path must match the actual HTTP request path.
    // The API URL includes a base path (e.g., /v2), so we need to combine it
    // with the endpoint to get the full path.
    $api_base_path = !empty($parsed_api_url['path']) ? rtrim($parsed_api_url['path'], '/') : '';
    $path = $api_base_path . $endpoint;
    $parsed_endpoint = parse_url($endpoint);
    if ($parsed_endpoint !== false && !empty($parsed_endpoint['path'])) {
      $path = $api_base_path . $parsed_endpoint['path'];
      if (!empty($parsed_endpoint['query'])) {
        $path .= '?' . $parsed_endpoint['query'];
      }
    }

    $body_string = $this->encodeBody($body);
    $content_digest = 'sha-512=:' . base64_encode(hash('sha512', $body_string, TRUE)) . ':';
    $content_length = strlen($body_string);

    $signature_date = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    $created = time();
    $expires = $created + 120;

    $headers['Content-Digest'] = $content_digest;
    $headers['Content-Length'] = (string) $content_length;
    $headers['Signature-Date'] = $signature_date;
    $headers['Accept-Signature'] = 'rsa-pss-sha512,ecdsa-p256-sha256,rsa-v1_5-sha256,ecdsa-p384-sha384';
    $headers['Accept-Digest'] = 'sha-256,sha-512';

    $algorithm = $this->getSignatureAlgorithm($key_details);
    // The signature params value used in the @signature-params line of the
    // signature base. Per RFC 9421, this does NOT include the "sig-pp=" prefix.
    $signature_params = sprintf(
      '("@method" "@authority" "@path" "signature-date" "content-digest" "content-type" "content-length");keyid="%s";alg="%s";created=%d;expires=%d',
      $config['signature_key_id'],
      $algorithm,
      $created,
      $expires
    );

    $signature_base = $this->buildSignatureBase($method, $authority, $path, $signature_date, $content_digest, $headers['Content-Type'], $content_length, $signature_params);

    $signature_value = '';
    $openssl_algo = $this->getOpenSslAlgo($algorithm);
    if (!openssl_sign($signature_base, $signature_value, $private_key, $openssl_algo)) {
      throw new PaymentGatewayException($this->t('Unable to sign the PawaPay request.'));
    }

    $headers['Signature'] = 'sig-pp=:' . base64_encode($signature_value) . ':';
    $headers['Signature-Input'] = 'sig-pp=' . $signature_params;

    \Drupal::logger('commerce_pawapay')->debug('PawaPay signature details: @signature_input | Content-Digest: @content_digest | Signature base: @signature_base', [
      '@signature_input' => $headers['Signature-Input'],
      '@content_digest' => $content_digest,
      '@signature_base' => $signature_base,
    ]);
  }

  /**
   * Builds the signature base string per RFC 9421 HTTP Message Signatures.
   *
   * Each line must end with "\n" (including the last line).
   * The final line is "@signature-params" containing the metadata.
   */
  protected function buildSignatureBase(string $method, string $authority, string $path, string $signature_date, string $content_digest, string $content_type, int $content_length, string $signature_input) : string {
    $lines = [
      '"@method": ' . strtoupper($method),
      '"@authority": ' . $authority,
      '"@path": ' . $path,
      '"signature-date": ' . $signature_date,
      '"content-digest": ' . $content_digest,
      '"content-type": ' . $content_type,
      '"content-length": ' . $content_length,
      '"@signature-params": ' . $signature_input,
    ];

    // RFC 9421 requires each line to end with "\n", including the last.
    return implode("\n", $lines);
  }

  /**
   * Encodes the request body for digest/signature creation.
   */
  protected function encodeBody(array $body) : string {
    return empty($body) ? '' : Json::encode($body);
  }

  /**
   * Returns the signature algorithm name based on private key details.
   */
  protected function getSignatureAlgorithm(array $key_details) : string {
    if ($key_details['type'] === OPENSSL_KEYTYPE_EC) {
      $curve_name = $key_details['ec']['curve_name'] ?? '';
      if ($curve_name === 'secp384r1') {
        return 'ecdsa-p384-sha384';
      }
      return 'ecdsa-p256-sha256';
    }
    return 'rsa-v1_5-sha256';
  }

  /**
   * Maps the signature algorithm to the OpenSSL constant.
   */
  protected function getOpenSslAlgo(string $algorithm) : int {
    switch ($algorithm) {
      case 'ecdsa-p384-sha384':
        return OPENSSL_ALGO_SHA384;
      case 'ecdsa-p256-sha256':
      case 'rsa-v1_5-sha256':
        return OPENSSL_ALGO_SHA256;
      default:
        return OPENSSL_ALGO_SHA256;
    }
  }

}

