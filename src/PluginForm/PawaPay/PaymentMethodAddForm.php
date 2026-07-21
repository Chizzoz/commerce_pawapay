<?php

namespace Drupal\commerce_pawapay\PluginForm\PawaPay;

use Drupal\commerce_payment\PluginForm\PaymentMethodAddForm as BasePaymentMethodAddForm;
use Drupal\Core\Form\FormStateInterface;

class PaymentMethodAddForm extends BasePaymentMethodAddForm {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['pawapay_provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Mobile Money Provider'),
      '#options' => [
        'MTN_MOMO_ZMB' => $this->t('MTN'),
        'AIRTEL_OAPI_ZMB' => $this->t('Airtel'),
        'ZAMTEL_ZMB' => $this->t('Zamtel'),
      ],
      '#required' => TRUE,
    ];

    $form['pawapay_phone_number'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Phone Number'),
      '#description' => $this->t('Enter your mobile money number (e.g. 0977123456, 977123456, or 260977123456)'),
      '#required' => TRUE,
      '#maxlength' => 18,
      '#pattern' => '^\+?[0-9\s\-]{9,18}$', // Allow spaces, dashes, and 9 to 18 digits.
    ];
    
    // We do not support reusing these payment methods since it's an MMO push.
    // The parent form might add a 'Save for future use' checkbox. Hide it.
    if (isset($form['payment_details']['reusable'])) {
      $form['payment_details']['reusable']['#access'] = FALSE;
      $form['payment_details']['reusable']['#default_value'] = FALSE;
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::validateConfigurationForm($form, $form_state);

    $values = $form_state->getValue($form['#parents']);
    $raw_phone = trim($values['pawapay_phone_number']);
    $provider = $values['pawapay_provider'];

    // 1. Strip all non-digits (except optional leading plus, which we handle next)
    $cleaned = preg_replace('/\D/', '', $raw_phone);

    // 2. Identify the core 9-digit number
    $core = '';
    if (strlen($cleaned) === 12 && strpos($cleaned, '260') === 0) {
      $core = substr($cleaned, 3);
    } elseif (strlen($cleaned) === 10 && strpos($cleaned, '0') === 0) {
      $core = substr($cleaned, 1);
    } elseif (strlen($cleaned) === 9) {
      $core = $cleaned;
    }

    if (strlen($core) !== 9) {
      $form_state->setError($form['pawapay_phone_number'], $this->t('Please enter a valid 9, 10, or 12-digit Zambian phone number (e.g., 0977123456 or 260977123456).'));
      return;
    }

    // 3. Extract the 2-digit prefix
    $prefix = substr($core, 0, 2);

    // 4. Validate prefix matches the expected provider list
    $airtel_prefixes = ['77', '97', '57'];
    $mtn_prefixes = ['76', '96'];
    $zamtel_prefixes = ['95'];

    $all_valid_prefixes = array_merge($airtel_prefixes, $mtn_prefixes, $zamtel_prefixes);

    if (!in_array($prefix, $all_valid_prefixes)) {
      $form_state->setError($form['pawapay_phone_number'], $this->t('The phone number prefix "@prefix" is not a recognized Zambian mobile network prefix. Valid prefixes are: Airtel (77, 97, 57), MTN (76, 96), Zamtel (95).', ['@prefix' => $prefix]));
      return;
    }

    // 5. Cross-validate selected provider with the number's prefix
    if ($provider === 'AIRTEL_OAPI_ZMB' && !in_array($prefix, $airtel_prefixes)) {
      $form_state->setError($form['pawapay_phone_number'], $this->t('The entered number starts with "@prefix", which is not an Airtel number. Please check the number or select the correct provider.', ['@prefix' => $prefix]));
      return;
    }
    if ($provider === 'MTN_MOMO_ZMB' && !in_array($prefix, $mtn_prefixes)) {
      $form_state->setError($form['pawapay_phone_number'], $this->t('The entered number starts with "@prefix", which is not an MTN number. Please check the number or select the correct provider.', ['@prefix' => $prefix]));
      return;
    }
    if ($provider === 'ZAMTEL_ZMB' && !in_array($prefix, $zamtel_prefixes)) {
      $form_state->setError($form['pawapay_phone_number'], $this->t('The entered number starts with "@prefix", which is not a Zamtel number. Please check the number or select the correct provider.', ['@prefix' => $prefix]));
      return;
    }

    // 6. Normalize to 12 digits (260 + 9-digit core) and save to form state
    $normalized = '260' . $core;
    $parents = array_merge($form['#parents'], ['pawapay_phone_number']);
    $form_state->setValue($parents, $normalized);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValue($form['#parents']);
    
    /** @var \Drupal\commerce_payment\Entity\PaymentMethodInterface $payment_method */
    $payment_method = $this->entity;

    // Set the properties on the PaymentMethod entity instance BEFORE saving
    $payment_method->set('pawapay_provider', $values['pawapay_provider']);
    $phone = ltrim($values['pawapay_phone_number'], '+');
    $payment_method->set('pawapay_phone_number', $phone);

    // Provide some logging for debug
    \Drupal::logger('commerce_pawapay')->debug('Saving payment method with provider @provider and phone @phone', [
      '@provider' => $values['pawapay_provider'],
      '@phone' => $phone,
    ]);

    parent::submitConfigurationForm($form, $form_state);
    
    // Explicitly save again to be absolutely sure, as some parent logic might re-load or overwrite.
    $payment_method->save();
  }

}
