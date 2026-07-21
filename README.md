# PawaPay for Drupal Commerce

A robust integration between Drupal Commerce and the PawaPay Mobile Money API, supporting network providers in Zambia (MTN, Airtel, Zamtel) and beyond.

## Features

- **Direct Mobile Money Gateway**: Collect phone numbers and network providers directly on your checkout page.
- **Off-site Redirect Gateway**: Redirect customers to the secure PawaPay hosted payment page.
- **Full Refund Support**: Initiate partial or full refunds directly through the Drupal Commerce payment interface.
- **Advanced Reconciliation System**: Ensure no payment "goes missing" with multiple layers of status synchronization.
- **Webhook Receiver**: Real-time push notifications from PawaPay instantly update payment and refund statuses.
- **Drush Integration**: Manage and sync payments from the command line.
- **Configurable Payment Instructions**: Display custom instructions to customers at the checkout review step.

---

## Installation & Configuration

1. Enable the module: `drush en commerce_pawapay`.
2. Navigate to **Commerce > Configuration > Payment Gateways**.
3. Create a new gateway using either its **PawaPay** or **PawaPay Offsite** plugin.
4. Enter your **Sandbox** and **Production** API tokens.
5. If you enabled signed financial calls in the PawaPay Dashboard, also configure the **Signature key ID** and paste the PEM-formatted **Signature private key** in the gateway settings.
6. *(Direct gateway only)* Optionally set a **Payment Instructions** message (e.g. `"Please approve the prompt on your mobile phone."`). This is shown to customers on the checkout review step.
7. Switch between **Test** and **Live** modes as needed.

---

## Reconciliation (Status Sync)

Mobile money transactions are often asynchronous. This module provides four ways to ensure your order statuses stay accurate:

### 1. Webhooks (Real-time)
PawaPay can push status updates to your site the moment a transaction completes or fails. Register the following URLs in your **PawaPay Dashboard** under webhook settings:

| Event | Endpoint |
|---|---|
| Deposit status updates | `https://your-site.com/api/webhooks/payments` |
| Refund status updates | `https://your-site.com/api/webhooks/refunds` |

These endpoints are publicly accessible and will immediately update the corresponding payment entity when a notification is received.

### 2. Manual Reconciliation
On any individual Order page (View or Edit), look for the **"Reconcile PawaPay"** button. This button:
- Only appears for orders with pending PawaPay payments.
- Triggers an immediate real-time status check with the PawaPay API.
- Automatically updates the payment and order balance if the status has changed.

### 3. Automated Background Sync (Cron)
The module implements `hook_cron` to perform headless synchronization.
- **Frequency**: Every time Drupal cron runs.
- **Scope**: Automatically finds all payments currently in a "Pending" or "Authorized" state.
- **Safety**: Processes payments in batches of 50 to ensure system performance.

### 4. Drush Commands
For advanced administration or bulk processing, use the dedicated Drush command:

```bash
# Sync ALL pending payments across the entire site
drush pawapay:reconcile

# Sync all payments for a specific Order ID
drush pawapay:reconcile [ORDER_ID]

# Sync a specific PawaPay Transaction ID (depositId UUID)
drush pawapay:reconcile [UUID]

# Sync a specific Drupal Payment entity ID
drush pawapay:reconcile [PAYMENT_ID]
```

The command accepts three types of identifiers:
- **UUID** (e.g. `50064304-0b9f-4142-a73b-1405e5b42648`) — matched against the PawaPay `depositId`.
- **Order ID** (numeric) — reconciles all payments belonging to that order.
- **Payment ID** (numeric) — reconciles a single Drupal payment entity by its internal ID.

---

## Refunds

The module supports full and partial refunds through the standard Drupal Commerce interface:

1. Navigate to the **Payments** tab of an order.
2. Click **Refund** on a completed PawaPay payment.
3. Enter the amount to refund.
4. The module initiates a `POST /refunds` request to PawaPay.
5. Upon successful acceptance by PawaPay, the Drupal payment state is updated automatically.

> **Note:** Refund webhook notifications (`/api/webhooks/refunds`) are also handled. If a refund completes asynchronously after the initial API call, the webhook will log the outcome and can be used to reconcile the payment state accordingly.

---

## Logging & Troubleshooting

All API interactions are logged to the `commerce_pawapay` watchdog channel.

- **Success Logs**: Viewable at the `DEBUG` level in `/admin/reports/dblog`.
- **Error Logs**: API failures (e.g., "Insufficient Balance") are logged as `ERROR` or `CRITICAL` statuses.
- **Audit Trail**: Every time a reconciliation changes a payment status, an `INFO` log records the transition (e.g., `Pending -> Completed`).

---

## Security Safeguards

To prevent redundant API calls and processing overhead:
- **Safety Locks**: The reconciliation logic will return immediately without hitting the API if a payment is already in a final state (`Completed`, `Failed`, or `Refunded`).
- **Mode Validation**: The system ensures synchronization only occurs against the environment (Sandbox/Production) that matches the current gateway configuration.
- **Request Signing**: When a Signature key ID and private key are configured, all outgoing financial API calls are signed using RFC 9421 HTTP Message Signatures, protecting requests against tampering in transit.
