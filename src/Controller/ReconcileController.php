<?php

namespace Drupal\commerce_pawapay\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Messenger\MessengerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Url;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\RedirectCommand;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for reconciling PawaPay payments.
 */
class ReconcileController extends ControllerBase {

  /**
   * {@inheritdoc}
   */
  /**
   * {@inheritdoc}
   */
  public function reconcile(OrderInterface $commerce_order, Request $request) {
    $payments = $this->entityTypeManager()
      ->getStorage('commerce_payment')
      ->loadByProperties(['order_id' => $commerce_order->id()]);

    $reconciled_count = 0;
    $errors_count = 0;

    foreach ($payments as $payment) {
      /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
      $gateway = $payment->getPaymentGateway();
      
      // Only process PawaPay payments that are not already in a final state.
      if ($gateway && $gateway->getPluginId() === 'pawapay') {
        $state = $payment->getState()->getId();
        if (!in_array($state, ['completed', 'failed', 'refunded'])) {
          try {
            /** @var \Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway\PawaPay $plugin */
            $plugin = $gateway->getPlugin();
            $plugin->checkPaymentStatus($payment);
            $reconciled_count++;
          }
          catch (\Exception $e) {
            $errors_count++;
            $this->getLogger('commerce_pawapay')->error('Manual reconciliation failed for payment @id: @message', [
              '@id' => $payment->id(),
              '@message' => $e->getMessage(),
            ]);
          }
        }
      }
    }

    if ($reconciled_count > 0) {
      $this->messenger()->addMessage($this->t('Successfully reconciled @count PawaPay payment(s).', [
        '@count' => $reconciled_count,
      ]));
    }
    elseif ($errors_count > 0) {
      $this->messenger()->addWarning($this->t('Attempted to reconcile payments, but encountered @count error(s). Check logs for details.', [
        '@count' => $errors_count,
      ]));
    }
    else {
      $this->messenger()->addMessage($this->t('No pending PawaPay payments found for this order.'));
    }

    $url = Url::fromRoute('entity.commerce_order.canonical', [
      'commerce_order' => $commerce_order->id(),
    ])->setAbsolute()->toString();

    // If this is an AJAX request, return an AjaxResponse with a RedirectCommand.
    if ($request->isXmlHttpRequest() || $request->query->get('_wrapper_format') === 'drupal_ajax') {
      $response = new AjaxResponse();
      $response->addCommand(new RedirectCommand($url));
      return $response;
    }

    return new RedirectResponse($url);
  }

}
