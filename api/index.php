<?php
/**
 * Pawpad API — https://api.pawpad.in/index.php?action=<name>
 *
 * Public:  health (GET), get_content (GET or POST), submit_application,
 *          booking_availability (GET or POST), service_plans (who does each service, how long), create_booking, boarding_availability, create_boarding_request,
 *          list_posts, get_post (Blog & Vlogs; GET or POST),
 *          confirm_payment, razorpay_webhook (Razorpay deposits; signature-checked),
 *          whatsapp_webhook (Meta: GET check, POST delivery updates; signature-checked)
 * Staff (Owner, Administrator and Manager):
 *          login, logout, me, change_password,
 *          list_bookings, list_upcoming_bookings, cancel_booking, reschedule_booking, set_matted,
 *          list_applications, update_application (Manager: interviews, notes, enrol only),
 *          record_payment, closing_day, save_closing, add_walkin, preview_report, send_report,
 *          get_invoice, save_invoice, invoice_pdf, email_invoice, list_invoices, send_boarding_deposit_link, send_review_whatsapp,
 *          list_boarding_requests, update_boarding_request
 * Owner and Administrator only:
 *          cleanup_calendar, block_slot, unblock_slot (whole studio, or Leena only),
 *          closure_preview, create_closure, list_closures, delete_closure,
 *          delete_applications, delete_payment, list_daily_reports, get_daily_report,
 *          save_content, upload_file, list_uploads, delete_upload, convert_uploads,
 *          admin_list_posts, save_post, delete_post, refund_deposit, refund_boarding_deposit,
 *          list_admins, add_admin, remove_admin (owner only: add/remove)
 * Staff actions need the X-Pawpad-Token header returned by "login". The role
 * is checked here on the server, so a hidden button can't be worked around.
 */

declare(strict_types=1);

define('PAWPAD_API', true);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/schema.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/admins.php';
require __DIR__ . '/lib/applications.php';
require __DIR__ . '/lib/content.php';
require __DIR__ . '/lib/uploads.php';
require __DIR__ . '/lib/mailer.php';
require __DIR__ . '/lib/caldav.php';
require __DIR__ . '/lib/schedule.php';
require __DIR__ . '/lib/bookings.php';
require __DIR__ . '/lib/closures.php';
require __DIR__ . '/lib/closing.php';
require __DIR__ . '/lib/invoices.php';
require __DIR__ . '/lib/payments.php';
require __DIR__ . '/lib/whatsapp.php';
require __DIR__ . '/lib/boarding.php';
require __DIR__ . '/lib/blog.php';

apply_security_headers();
apply_cors();

$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    ensure_schema(db());
    expire_payment_holds();
} catch (PDOException $e) {
    error_log('Pawpad API schema update failed: ' . $e->getMessage());
    json_error('The database could not be prepared. Check the db_* settings in config.php.', 500);
}

// Meta checks the WhatsApp webhook address with a GET when it is set up.
if ($action === 'whatsapp_webhook' && $method === 'GET') {
    whatsapp_webhook_verify();
}

if ($action === 'health') {
    send_json([
        'ok' => true,
        'database' => true,
        'email' => mail_configured(),
        'bookingEmail' => mail_configured('info'),
        'calendar' => caldav_configured(),
    ]);
}
// Public reads may use a plain GET (no CORS preflight for visitors).
$publicGet = ['get_content', 'booking_availability', 'service_plans', 'list_posts', 'get_post'];
if ($method !== 'POST' && !($method === 'GET' && in_array($action, $publicGet, true))) {
    json_error('Use POST.', 405);
}

// Uploads carry a whole file, so they may be bigger than other requests.
$input = $method === 'POST' ? request_json($action === 'upload_file' ? 8000000 : 200000) : [];

try {
    switch ($action) {
        // --- Public -------------------------------------------------------
        case 'get_content':
            send_json(['ok' => true] + get_content());
            break;
        case 'submit_application':
            send_json(['ok' => true] + submit_application($input), 201);
            break;
        case 'booking_availability':
            send_json(['ok' => true] + booking_availability());
            break;
        case 'confirm_payment':
            rate_limit('payment', 60, 3600);
            send_json(['ok' => true] + confirm_payment($input));
            break;
        case 'whatsapp_webhook':
            send_json(['ok' => true] + whatsapp_webhook((string) file_get_contents('php://input')));
            break;
        case 'razorpay_webhook':
            send_json(['ok' => true] + razorpay_webhook((string) file_get_contents('php://input')));
            break;
        case 'service_plans':
            send_json(['ok' => true] + public_plans());
            break;
        case 'create_booking':
            send_json(['ok' => true] + create_booking($input), 201);
            break;
        case 'boarding_availability':
            send_json(['ok' => true] + boarding_availability());
            break;
        case 'notify_studio':
            send_json(['ok' => true] + notify_studio($input));
            break;
        case 'create_boarding_request':
            send_json(['ok' => true] + create_boarding_request($input), 201);
            break;
        case 'list_posts':
            send_json(['ok' => true] + list_posts($method === 'GET' ? $_GET : $input));
            break;
        case 'get_post':
            send_json(['ok' => true] + get_post($method === 'GET' ? $_GET : $input));
            break;
        case 'login':
            send_json(['ok' => true] + login($input));
            break;
        case 'logout':
            send_json(['ok' => true] + logout());
            break;

        // --- Every signed-in person (Owner, Administrator, Manager) -------
        case 'me':
            send_json(['ok' => true, 'user' => public_user(require_role(STAFF_ROLES))]);
            break;
        case 'change_password':
            send_json(['ok' => true] + change_password(require_role(STAFF_ROLES), $input));
            break;
        case 'list_applications':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + list_applications());
            break;
        case 'update_application':
            send_json(['ok' => true] + update_application(require_role(STAFF_ROLES), $input));
            break;
        case 'record_payment':
            send_json(['ok' => true] + record_payment(require_role(STAFF_ROLES), $input));
            break;
        case 'list_bookings':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + list_bookings($input));
            break;
        case 'list_upcoming_bookings':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + list_upcoming_bookings());
            break;
        case 'reschedule_booking':
            send_json(['ok' => true] + reschedule_booking(require_role(STAFF_ROLES), $input));
            break;
        case 'send_review_whatsapp':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + send_review_whatsapp($input));
            break;
        case 'refund_deposit':
            send_json(['ok' => true] + refund_deposit(require_role(ADMIN_ROLES), $input));
            break;
        case 'refund_boarding_deposit':
            send_json(['ok' => true] + refund_boarding_deposit(require_role(ADMIN_ROLES), $input));
            break;
        case 'send_boarding_deposit_link':
            send_json(['ok' => true] + send_boarding_deposit_link(require_role(STAFF_ROLES), $input));
            break;
        case 'set_matted':
            send_json(['ok' => true] + set_matted(require_role(STAFF_ROLES), $input));
            break;
        case 'cancel_booking':
            send_json(['ok' => true] + cancel_booking(require_role(STAFF_ROLES), $input));
            break;
        case 'list_boarding_requests':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + list_boarding_requests());
            break;
        case 'update_boarding_request':
            send_json(['ok' => true] + update_boarding_request(require_role(STAFF_ROLES), $input));
            break;
        case 'closing_day':
            require_role(STAFF_ROLES);
            // Payment links of the day that still look unpaid are checked with Razorpay first.
            sync_day_link_payments(closing_date($input, true)->format('Y-m-d'));
            send_json(['ok' => true] + closing_day($input));
            break;
        case 'resend_payment_link':
            send_json(['ok' => true] + resend_payment_link(require_role(STAFF_ROLES), $input));
            break;
        case 'save_closing':
            send_json(['ok' => true] + save_closing(require_role(STAFF_ROLES), $input));
            break;
        case 'get_invoice':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + get_invoice($input));
            break;
        case 'save_invoice':
            send_json(['ok' => true] + save_invoice(require_role(STAFF_ROLES), $input));
            break;
        case 'invoice_pdf':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + invoice_pdf($input));
            break;
        case 'email_invoice':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + email_invoice($input));
            break;
        case 'list_invoices':
            require_role(STAFF_ROLES);
            send_json(['ok' => true] + list_invoices($input));
            break;
        case 'add_walkin':
            send_json(['ok' => true] + add_walkin(require_role(STAFF_ROLES), $input), 201);
            break;
        case 'preview_report':
            send_json(['ok' => true] + preview_report(require_role(STAFF_ROLES), $input));
            break;
        case 'send_report':
            send_json(['ok' => true] + send_report(require_role(STAFF_ROLES), $input));
            break;

        // --- Owner and Administrator only ---------------------------------
        case 'delete_applications':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + delete_applications($input));
            break;
        case 'delete_payment':
            send_json(['ok' => true] + delete_payment(require_role(ADMIN_ROLES), $input));
            break;
        case 'cleanup_calendar':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + cleanup_calendar());
            break;
        case 'block_slot':
            send_json(['ok' => true] + block_slot(require_role(ADMIN_ROLES), $input));
            break;
        case 'unblock_slot':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + unblock_slot($input));
            break;
        case 'closure_preview':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + closure_preview($input));
            break;
        case 'create_closure':
            send_json(['ok' => true] + create_closure(require_role(ADMIN_ROLES), $input), 201);
            break;
        case 'list_closures':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + list_closures());
            break;
        case 'delete_closure':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + delete_closure($input));
            break;
        case 'list_daily_reports':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + list_daily_reports());
            break;
        case 'get_daily_report':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + get_daily_report($input));
            break;
        case 'save_content':
            send_json(['ok' => true] + save_content(require_role(ADMIN_ROLES), $input));
            break;
        case 'admin_list_posts':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + admin_list_posts());
            break;
        case 'save_post':
            send_json(['ok' => true] + save_post(require_role(ADMIN_ROLES), $input));
            break;
        case 'delete_post':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + delete_post($input));
            break;
        case 'upload_file':
            send_json(['ok' => true] + upload_file(require_role(ADMIN_ROLES), $input), 201);
            break;
        case 'list_uploads':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + list_uploads($input));
            break;
        case 'convert_uploads':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + convert_existing_uploads());
            break;
        case 'delete_upload':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + delete_upload($input));
            break;
        case 'list_admins':
            require_role(ADMIN_ROLES);
            send_json(['ok' => true] + list_admins());
            break;
        case 'add_admin':
            send_json(['ok' => true] + add_admin(require_role(ADMIN_ROLES), $input));
            break;
        case 'remove_admin':
            send_json(['ok' => true] + remove_admin(require_role(ADMIN_ROLES), $input));
            break;
        default:
            json_error('Unknown action.', 404);
    }
} catch (Throwable $e) {
    error_log('Pawpad API error in ' . $action . ': ' . $e->getMessage());
    json_error('Something went wrong on the server.', 500);
}
