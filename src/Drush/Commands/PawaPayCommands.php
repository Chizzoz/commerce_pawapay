<?php

namespace Drupal\commerce_pawapay\Drush\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * PawaPay Drush commands.
 */
class PawaPayCommands extends DrushCommands {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a new PawaPayCommands object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    parent::__construct();
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager')
    );
  }

  /**
   * Reconciles PawaPay payments.
   *
   * @param string|null $id
   *   Optional ID to reconcile. Can be an Order ID, Payment ID, or Remote Transaction ID (depositId).
   *   If omitted, all pending payments are processed.
   *
   * @command pawapay:reconcile
   * @aliases pp-rec, pawapay-reconcile
   * @usage drush pawapay:reconcile
   *   Reconcile all pending payments.
   * @usage drush pawapay:reconcile 123
   *   Reconcile Order 123.
   * @usage drush pawapay:reconcile 50064304-0b9f-4142-a73b-1405e5b42648
   *   Reconcile by PawaPay depositId.
   */
  public function reconcile($id = NULL) {
    $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
    $payments = [];

    if ($id) {
      // 1. If it looks like a UUID, try Remote ID (depositId) first.
      if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
        $remote_payments = $payment_storage->loadByProperties(['remote_id' => $id]);
        if (!empty($remote_payments)) {
          $payments = $remote_payments;
          $this->io()->section(dt('Reconciling payments matching Remote Transaction ID @id...', ['@id' => $id]));
        }
      }

      // 2. Try to load as an Order ID if not already found.
      if (empty($payments)) {
        $order_payments = $payment_storage->loadByProperties(['order_id' => $id]);
        if (!empty($order_payments)) {
          $payments = $order_payments;
          $this->io()->section(dt('Reconciling payments for Order @id...', ['@id' => $id]));
        }
      }
      
      // 3. Try to load as a Payment ID (numeric) if not already found.
      if (empty($payments) && is_numeric($id)) {
        $payment = $payment_storage->load($id);
        if ($payment) {
          $payments = [$payment];
          $this->io()->section(dt('Reconciling Payment @id...', ['@id' => $id]));
        }
      }

      if (empty($payments)) {
        $this->io()->error(dt('Could not find any PawaPay payments matching ID "@id". Checked Remote ID, Order ID, and Payment ID.', ['@id' => $id]));
        return;
      }
    }
    else {
      // Logic similar to hook_cron but with more output.
      $this->io()->section(dt('Reconciling all pending PawaPay payments...'));
      
      $gateway_ids = $this->entityTypeManager
        ->getStorage('commerce_payment_gateway')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('plugin', ['pawapay', 'pawapay_offsite'], 'IN')
        ->execute();

      if (empty($gateway_ids)) {
        $this->io()->error(dt('No PawaPay gateways found.'));
        return;
      }

      $query = $payment_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('payment_gateway', $gateway_ids, 'IN')
        ->condition('state', ['completed', 'failed', 'refunded'], 'NOT IN');
      
      $payment_ids = $query->execute();
      if (empty($payment_ids)) {
        $this->io()->success(dt('No pending payments to reconcile.'));
        return;
      }
      $payments = $payment_storage->loadMultiple($payment_ids);
    }

    $reconciled_count = 0;
    $found_count = count($payments);
    $errors_count = 0;

    foreach ($payments as $payment) {
      /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
      $this->io()->text(dt('Processing Payment @id...', ['@id' => $payment->id()]));
      
      $gateway = $payment->getPaymentGateway();
      $gateway_plugin_id = $gateway ? $gateway->getPluginId() : 'unknown';
      
      // Only process PawaPay payments.
      if (!in_array($gateway_plugin_id, ['pawapay', 'pawapay_offsite'])) {
        $this->io()->note(dt('  - Skipping: Payment uses "@gateway" gateway, not a PawaPay gateway.', ['@gateway' => $gateway_plugin_id]));
        continue;
      }

      $state = $payment->getState()->getId();
      // Check if we should process this specific state.
      if (!in_array($state, ['completed', 'failed', 'refunded'])) {
        try {
          /** @var \Drupal\commerce_pawapay\Plugin\Commerce\PaymentGateway\PawaPay $plugin */
          $plugin = $gateway->getPlugin();
          $this->io()->text(dt('  - Requesting status from PawaPay API for Remote ID @remote_id...', [
            '@remote_id' => $payment->getRemoteId() ?: 'none',
          ]));
          
          $old_state_label = $payment->getState()->getLabel();
          $plugin->checkPaymentStatus($payment);
          $new_state_label = $payment->getState()->getLabel();

          if ($old_state_label != $new_state_label) {
            $this->io()->success(dt('  - SUCCESS: Status updated: @old -> @new', ['@old' => $old_state_label, '@new' => $new_state_label]));
          }
          else {
            $this->io()->text(dt('  - NO CHANGE: Remote status still maps to "@status".', ['@status' => $old_state_label]));
          }
          $reconciled_count++;
        }
        catch (\Exception $e) {
          $errors_count++;
          $this->io()->error(dt('  - API ERROR: @message', ['@message' => $e->getMessage()]));
        }
      }
      else {
        $this->io()->note(dt('  - Skipping: Already in final state "@state".', [
          '@state' => $payment->getState()->getLabel(),
        ]));
      }
    }

    $this->io()->newLine();
    $this->io()->table(['Summary', 'Total'], [
      [dt('Payments Found'), $found_count],
      [dt('Processed'), $reconciled_count],
      [dt('Errors'), $errors_count],
    ]);
  }

}
