# Seller Subscription Payment Flow

This document describes the paid seller-plan flow before and after automatic
activation, including the responsibilities of the API and clients.

## Before: Admin approval required

1. The seller selected a paid plan, started a payment session, and paid through
   the selected wallet.
2. The client checked the payment status and submitted the payment reference
   and method to `POST /api/v1/seller/subscription/upgrade`.
3. The API checked that the payment was confirmed and matched the seller, plan,
   method, and amount, then created a `pending_payment` subscription request.
4. The seller kept using the existing plan while admins received a request
   notification.
5. An admin approved the request through the admin subscription workflow. The
   API activated the plan and sent the seller the existing subscription
   confirmation notification.

## After: Automatic activation on confirmed payment

1. The seller selects a paid plan. The client calls
   `POST /api/v1/seller/subscription/payment-session` and presents the returned
   wallet payment instructions.
2. The client checks
   `POST /api/v1/seller/subscription/payment-session/verify` until the API
   reports that payment is confirmed. A pending or failed payment does not
   activate a plan.
3. The client submits the payment reference and method to
   `POST /api/v1/seller/subscription/upgrade`.
4. The API verifies that the confirmed payment belongs to the seller and
   selected plan, uses the selected method, and matches the plan price. It
   locks the seller and payment while activating the subscription in a
   transaction.
5. The paid plan becomes active immediately. The previous active subscription
   and other pending requests are cancelled. If a matching legacy
   `pending_payment` request exists, it is updated rather than duplicated.
6. Repeating the request for the same payment returns the already-active
   subscription without sending duplicate notifications. A payment already
   applied to an ended or cancelled subscription cannot be reused; the API
   rejects it.
7. The seller continues to receive the existing subscription confirmation
   notification, including its email. Admins receive an informational
   activation notification; they do not need to approve the payment.

## Client and legacy behavior

- The web seller subscription page initiates and verifies payments before
  submitting the upgrade request.
- Native seller subscription management continues through the website-hosted
  subscription flow; this change does not add in-app subscription billing.
- Free-plan changes remain immediate and do not require a paid payment.
- Existing pending requests that are not converted by a matching confirmed
  payment can still be handled through the admin approval/rejection workflow.
