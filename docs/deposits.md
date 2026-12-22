# Online payments (Razorpay)

Since November 2026 there is **no ₹500 token / deposit**. Customers pay the **full price**
of the service online when they book.

## The rules

- **Grooming:** the full price of each service (as on the website's price list) is paid
  online at booking. Two pets: the two prices together. A customer must choose a service
  to book a time.
- **Extras** decided at the studio (Matted, add-ons, anything not booked online) are paid
  at the studio. Today's Closing shows "₹X paid online" and pre-fills only what is left
  to pay (normally ₹0). The invoice shows "Paid online (Razorpay)" and "Paid at the studio".
- **Boarding:** Boarding Requests → check the **Stay amount** (pre-filled from the
  estimated total; correct it if needed) → **Confirm with payment link (full stay)**.
  The nights are held for 2 hours; once paid, the stay is **Confirmed** and the customer
  is emailed.
- **Cancelled 24 hours or more before** (boarding: before check-in): refunded in full.
- **Cancelled later, or a no-show:** the staff decide each time: **Refund all**,
  **Refund all but ₹500**, or **Keep the whole payment**. The website's Refund Policy says
  a late refund is at Pawpad's discretion (partial or none).
- A reschedule keeps the payment on the booking.
- **Website:** the customer pays in the Razorpay window at checkout. The time is held for
  **15 minutes** while they pay. If they close the window, pressing the button again opens
  the same payment. Unpaid, the time is released.
- **The payment mode decides whether Razorpay is used.** In the walk-in form and in Today's Closing,
  choose **Razorpay (online link)** to be paid online. Cash, UPI, Card and Bank transfer never
  create a Razorpay link (and cancel an old unpaid one).
  - Phone booking for later, with **Razorpay (online link)** and no status yet: a link for the full
    price (all pets, one link) is made and holds the time for **2 hours**. Nothing is sent until you
    click **Email Payment Link** (from info@pawpad.in), **WhatsApp** or **Copy link** in the
    "Waiting for payment" strip under the booking.
  - When the visit is **Completed** with Razorpay, the invoice is made (not emailed) and carries a
    link for exactly the **amount due**, extras included; the older booking link is cancelled.
    Send it with **Email invoice** ("Email invoice + link" in the strip). The PDF shows "Pay online".
  - Paid at the studio (Cash, UPI, Card, Bank transfer): the invoice is marked paid and emailed as
    a receipt, as before. Changing the mode later updates the invoice (and its link).
- **Invoices:** the invoice window only saves (**Save invoice**); use **Email invoice** afterwards.
  If it was already emailed, you're asked before it is sent again.
- **Several pets in one booking** show as one group in Today's Closing: one header with the shared
  payment mode, reference and note, then each pet with its own status and amount, one invoice.
- **Cancelled:** choosing Cancelled in Today's Closing cancels the booking (removed from the
  calendar and Upcoming Grooming, unpaid link cancelled, no email to the customer); changing it
  back puts it on again. A booking paid online is cancelled with **Cancel booking** in Upcoming
  Grooming (to choose the refund). Cancelled there, it shows as Cancelled in Today's Closing.
- **Paid but still showing as unpaid?** Today's Closing asks Razorpay directly whenever it
  opens, and **Check payment** on the row asks again. A walk-in that pays after its time was
  released is still booked (a clash shows on the timeline), and an amount already typed in the
  closing is reduced by what was paid online.

Nothing changes until the Razorpay keys are on the server. Without them, bookings work
as before (payment at the studio).

## In the admin panel

- Each booking shows its payment: *Awaiting payment* (with the link), *Paid online*,
  *Refunded*, *Partly refunded*, *Payment kept*, or *Not paid (released)*.
- **Cancel booking:** when the booking was paid online, choose **Refund all**,
  **Refund all but ₹500**, or **Keep the whole payment**. 24 hours or more ahead,
  "Refund all" is pre-selected; later, nothing is pre-selected and you must choose.
  Refunds go back through Razorpay (5 to 7 working days). The customer's email says what
  was refunded.
- **Refund all** / **Refund all but ₹500** buttons (Owner / Administrator) refund a payment
  by hand, for example after a no-show or as a goodwill gesture. You are asked to confirm.
- A **No-show** in Today's Closing marks the payment as kept (it can still be refunded with
  the buttons above).

## Setting up Razorpay (one time)

> Type the keys **only** in cPanel's File Manager, in `config.php`. Never in a chat, email or GitHub.

Start in **Test Mode** (the switch at the top of the Razorpay Dashboard) to try it with
Razorpay's test cards. Then repeat the steps in **Live Mode**.

1. **API keys:** Razorpay Dashboard → **Account & Settings** → **API Keys** → **Generate Key**.
   Keep the window open: the *Key Secret* is shown only once.
2. **Webhook:** Razorpay Dashboard → **Account & Settings** → **Webhooks** → **Add New Webhook**:
   - Webhook URL: `https://api.pawpad.in/index.php?action=razorpay_webhook`
   - Secret: make up a long random phrase (you'll type the same one in `config.php`)
   - Active events: **payment.captured**, **order.paid**, **payment_link.paid**
3. **config.php:** cPanel → File Manager → `public_html/api.pawpad.in/config.php` → Edit.
   Add these lines just before the last `];`, with your values:
   ```php
       'razorpay_key_id'         => 'rzp_live_…',
       'razorpay_key_secret'     => '…',
       'razorpay_webhook_secret' => '…',
   ```
   Save. Online payment starts straight away.
4. **Try it:** book a grooming time on pawpad.in, pay, and check that the booking shows
   *Paid online* in Grooming Bookings. Then cancel it to see the refund.

To switch online payment off without removing the keys, add `'deposits_enabled' => false,`.
Other settings (optional): `deposit_amount` (500: what "Refund all but ₹500" keeps),
`deposit_hold_minutes` (15), `deposit_link_hours` (2).

## For the developer

- Code: `api/lib/payments.php`. Table `payments` (schema 12), plus `deposit`,
  `deposit_status` and `payment_ref` on `bookings` and `boarding_requests`. The names
  still say "deposit" but hold the full amount paid online.
- Prices: the service's price from the CMS when known on the server, else
  `DEPOSIT_KNOWN_PRICES` in `payments.php` (keep it in step with the price list).
  A service with no known price can't be booked online while payments are on.
- A held booking has status `pending`. It counts as busy team time until its payment's
  `hold_until` time. Expired holds are released at the start of every API request.
- Every payment is checked by its Razorpay signature. The server then fetches it from
  Razorpay (amount, order) and captures it if needed. The webhook and the browser can
  both report the same payment safely: it is handled once.
