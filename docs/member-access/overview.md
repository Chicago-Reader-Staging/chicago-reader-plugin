# Member access for print subscribers

A reader who pays for the Chicago Reader print edition gets member access on the website and a Membership record in Salesforce. Stripe holds the payment and decides access. The website and Salesforce each follow Stripe.

## What a print subscriber gets

- A reader account on chicagoreader.com, made from the checkout email if the person has none.
- Access to every post behind the members gate.
- A Contact and a Membership in Salesforce.

## How a payment becomes access

The following steps happen after a reader pays on the Stripe Payment Link:

1. Stripe creates a Customer and a Subscription on the print Stripe account.
2. Stripe sends the payment events to the website and to Salesforce.
3. The website gives the reader a $0 site subscription. Newspack Access Control opens gated posts to any reader with one.
4. Salesforce creates or updates the reader's Contact and Membership.
5. Every later change in Stripe, such as a renewal, failed payment or cancellation, updates both systems the same way.

## Where the money goes

The payment of $100.00 a year stays in the print Stripe account. The website records a $0 subscription and no revenue. Salesforce records the Membership status without an amount, and keeps a copy of the Stripe invoices for reference.

## Status rules

| Stripe Subscription | Website access | Salesforce Membership |
|---|---|---|
| Active or in a trial | Yes | Active |
| Payment overdue or paused | No | Lapsed |
| Cancelled | No | Ended |
| Set to cancel at the end of the period | Yes, until the period ends | Active, with a scheduled end |

## Safeguards

- **Missed events**: a daily reconciliation compares every print Subscription in Stripe with the website and repairs any difference.
- **Staff emails**: a checkout with a staff email never changes a staff account. The plugin sends an alert instead.
- **Duplicates**: a repeated Stripe event changes nothing.
- **Failures**: a failed event retries for up to 6 hours between attempts, then sends an alert.

## Status

Built and tested on staging, the Stripe sandbox and the Salesforce sandbox. Nothing is live yet, and open launch blockers remain. The runbook, the test results and the blockers are in the private [salesforce-member-access](https://github.com/Chicago-Reader-Staging/salesforce-member-access) repository, under `docs/member-access`.
