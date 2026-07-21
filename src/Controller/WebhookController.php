<?php

namespace Drupal\commerce_pawapay\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Component\Serialization\Json;
use Psr\Log\LoggerInterface;

/**
 * Handles PawaPay webhooks for payments and refunds.
 */
class WebhookController extends ControllerBase {

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a new WebhookController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, LoggerInterface $logger) {
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('logger.factory')->get('commerce_pawapay')
    );
  }

  /**
   * Handles payment webhooks from PawaPay.
   */
  public function handlePaymentWebhook(Request $request) {
    $content = $request->getContent();
    if (empty($content)) {
      return new Response('Empty body', Response::HTTP_BAD_REQUEST);
    }

    try {
      $payload = Json::decode($content);
    } catch (\Exception $e) {
      $this->logger->error('Invalid JSON in webhook payload from PawaPay: @error', ['@error' => $e->getMessage()]);
      return new Response('Invalid JSON', Response::HTTP_BAD_REQUEST);
    }
    
    // According to PawaPay documentation, the webhook contains depositId and status
    $deposit_id = $payload['depositId'] ?? NULL;
    $status = $payload['status'] ?? NULL;

    if (!$deposit_id || !$status) {
      $this->logger->error('Missing depositId or status in PawaPay webhook. Payload: @payload', [
        '@payload' => print_r($payload, TRUE),
      ]);
      return new Response('Missing parameters', Response::HTTP_BAD_REQUEST);
    }

    $this->processPaymentWebhook($deposit_id, $status);

    return new Response('OK', Response::HTTP_OK);
  }

  /**
   * Handles refund webhooks from PawaPay.
   */
  public function handleRefundWebhook(Request $request) {
    $content = $request->getContent();
    if (empty($content)) {
      return new Response('Empty body', Response::HTTP_BAD_REQUEST);
    }

    try {
      $payload = Json::decode($content);
    } catch (\Exception $e) {
      $this->logger->error('Invalid JSON in refund webhook payload from PawaPay: @error', ['@error' => $e->getMessage()]);
      return new Response('Invalid JSON', Response::HTTP_BAD_REQUEST);
    }
    
    // Refunds webhook structure might be slightly different.
    // Documentation usually has refundId and depositId.
    $refund_id = $payload['refundId'] ?? NULL;
    $deposit_id = $payload['depositId'] ?? NULL;
    $status = $payload['status'] ?? NULL;
    $amount = $payload['amount'] ?? NULL;

    if (!$refund_id || !$status) {
      $this->logger->error('Missing refundId or status in PawaPay refund webhook. Payload: @payload', [
        '@payload' => print_r($payload, TRUE),
      ]);
      return new Response('Missing parameters', Response::HTTP_BAD_REQUEST);
    }
    
    // Identify the payment by depositId if available (this is our remote_id)
    if ($deposit_id) {
       $this->processRefundWebhook($deposit_id, $refund_id, $amount, $status);
    }

    return new Response('OK', Response::HTTP_OK);
  }

  /**
   * Processes the payment webhook status update.
   */
  protected function processPaymentWebhook($deposit_id, $status) {
    $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
    
    // Find the payment by the remote_id, which we set to the depositId during creation
    $query = $payment_storage->getQuery()
      ->condition('remote_id', $deposit_id)
      ->condition('payment_gateway', 'pawapay_mobile_money', 'CONTAINS'); // PawaPay gateway ID usually ends up as something specific, might need adjustment based on config entity id.
      
    // A safer way if gateway isn't guaranteed by machine name is just to query by remote_id:
    $query = $payment_storage->getQuery()
      ->condition('remote_id', $deposit_id)
      ->accessCheck(FALSE)
      ->range(0, 1);
      
    $payment_ids = $query->execute();

    if (empty($payment_ids)) {
      $this->logger->warning('Received payment webhook for unknown deposit ID: @id', ['@id' => $deposit_id]);
      return;
    }

    $payment_id = reset($payment_ids);
    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $payment_storage->load($payment_id);

    if ($status === 'COMPLETED') {
      if ($payment->getState()->value !== 'completed') {
        $payment->state = 'completed';
        $payment->save();
        $this->logger->info('Payment @id marked as completed from PawaPay webhook.', ['@id' => $payment->id()]);
      }
    } elseif ($status === 'FAILED') {
      if ($payment->getState()->value !== 'failed') {
        $payment->state = 'failed';
        $payment->save();
        $this->logger->info('Payment @id marked as failed from PawaPay webhook.', ['@id' => $payment->id()]);
      }
    } else {
       // Could be other intermediate states, ignore.
       $this->logger->notice('Received non-terminating payment webhook status @status for deposit ID @id', ['@status' => $status, '@id' => $deposit_id]);
    }
  }

  /**
   * Processes the refund webhook status update.
   * 
   * Note: This implementation assumes we don't have a separate refund entity to update,
   * but rather we update the main payment if it is fully refunded.
   */
  protected function processRefundWebhook($deposit_id, $refund_id, $amount, $status) {
    $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
    
    $query = $payment_storage->getQuery()
      ->condition('remote_id', $deposit_id)
      ->accessCheck(FALSE)
      ->range(0, 1);
      
    $payment_ids = $query->execute();

    if (empty($payment_ids)) {
      $this->logger->warning('Received refund webhook for unknown deposit ID: @id', ['@id' => $deposit_id]);
      return;
    }

    $payment_id = reset($payment_ids);
    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $payment_storage->load($payment_id);

    if ($status === 'COMPLETED') {
        // Find if this specific refund was already processed
        // For commerce refunds, usually we update the refunded amount on the payment.
        // It should have been updated synchronously during refundPayment call.
        // If refund was async, we might need to update the refunded amount here, 
        // but our refundPayment expects it to be synchronous right now.
        $this->logger->info('Refund @refund_id for payment @id marked as completed from PawaPay webhook.', [
          '@refund_id' => $refund_id,
          '@id' => $payment->id()
        ]);
    } elseif ($status === 'FAILED') {
        $this->logger->error('Refund @refund_id for payment @id marked as failed from PawaPay webhook.', [
          '@refund_id' => $refund_id,
          '@id' => $payment->id()
        ]);
    }
  }

}
