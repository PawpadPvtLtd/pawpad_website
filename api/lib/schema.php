<?php
/**
 * Database tables. setup.php runs this; every statement is safe to run again.
 */

declare(strict_types=1);

if (!defined('PAWPAD_API')) {
    http_response_code(404);
    exit;
}

// Raise this whenever create_tables() gains a table, so servers add it on the next request.
const SCHEMA_VERSION = 15;

/**
 * Creates any missing tables after an update, without needing setup.php again.
 */
function ensure_schema(PDO $pdo): void
{
    try {
        $current = (int) $pdo->query('SELECT version FROM schema_info WHERE id = 1')->fetchColumn();
    } catch (PDOException $e) {
        $current = 0;
    }
    if ($current >= SCHEMA_VERSION) {
        return;
    }
    create_tables($pdo);
    // Columns added after the tables first went live.
    add_column_if_missing($pdo, 'bookings', 'admin_log', "MEDIUMTEXT NULL");
    add_column_if_missing($pdo, 'slot_blocks', 'calendar_href', "VARCHAR(500) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'bookings', 'price', "DECIMAL(10,2) NULL");
    add_column_if_missing($pdo, 'applications', 'enrolled_at', "DATETIME NULL");
    add_column_if_missing($pdo, 'bookings', 'source', "VARCHAR(20) NOT NULL DEFAULT 'website'");
    add_column_if_missing($pdo, 'boarding_requests', 'stay_end', "VARCHAR(40) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'boarding_requests', 'nights', "SMALLINT UNSIGNED NOT NULL DEFAULT 0");
    add_column_if_missing($pdo, 'boarding_requests', 'check_in', "DATE NULL");
    add_column_if_missing($pdo, 'boarding_requests', 'check_out', "DATE NULL");
    add_column_if_missing($pdo, 'boarding_requests', 'dogs', "SMALLINT UNSIGNED NOT NULL DEFAULT 0");
    // Scheduling by person (schema 10): blocks for Leena only, blocks with an end time,
    // the Matted Dogs extra, and team time for bookings made before.
    add_column_if_missing($pdo, 'slot_blocks', 'staff', "VARCHAR(20) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'slot_blocks', 'end_time', "CHAR(5) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'bookings', 'matted', "TINYINT(1) NOT NULL DEFAULT 0");
    // Invoices (schema 11): the Matted Dogs price on its own invoice line.
    add_column_if_missing($pdo, 'bookings', 'matted_price', "DECIMAL(10,2) NULL");
    // Razorpay deposits (schema 12): per booking / boarding stay, and its payment.
    add_column_if_missing($pdo, 'bookings', 'deposit', "DECIMAL(10,2) NULL");
    add_column_if_missing($pdo, 'bookings', 'deposit_status', "VARCHAR(20) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'bookings', 'payment_ref', "INT UNSIGNED NULL");
    add_column_if_missing($pdo, 'boarding_requests', 'deposit', "DECIMAL(10,2) NULL");
    add_column_if_missing($pdo, 'boarding_requests', 'deposit_status', "VARCHAR(20) NOT NULL DEFAULT ''");
    add_column_if_missing($pdo, 'boarding_requests', 'payment_ref', "INT UNSIGNED NULL");
    // WhatsApp review request (schema 13): the customer agreed to WhatsApp messages.
    add_column_if_missing($pdo, 'bookings', 'whatsapp_optin', "TINYINT(1) NOT NULL DEFAULT 0");
    // Blog sections (schema 14): each with its own heading, picture, description and text.
    add_column_if_missing($pdo, 'blog_posts', 'sections', "MEDIUMTEXT NULL");
    // Invoice payment links (schema 15): the Razorpay link for what is due on an invoice.
    add_column_if_missing($pdo, 'payments', 'invoice_id', "INT UNSIGNED NULL");
    replace_unique_key($pdo, 'slot_blocks', 'uniq_block', 'uniq_block_staff', 'slot_date, slot_time, staff');
    blog_go_live($pdo);
    if (!function_exists('backfill_booking_segments')) {
        return; // setup.php: the API finishes this on its next request
    }
    backfill_booking_segments($pdo);
    $pdo->prepare('INSERT INTO schema_info (id, version) VALUES (1, ?) ON DUPLICATE KEY UPDATE version = VALUES(version)')
        ->execute([SCHEMA_VERSION]);
}

function add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

/**
 * The Blog goes live with schema 10 (November 2026): if its switch was saved as
 * off while it was being prepared, it is switched on once. It can be switched off
 * again in Website Content CMS → Blog & Vlogs.
 */
function blog_go_live(PDO $pdo): void
{
    $stmt = $pdo->prepare('SELECT data FROM site_content WHERE page_key = ?');
    $stmt->execute(['blog']);
    $data = json_decode((string) $stmt->fetchColumn(), true);
    if (!is_array($data) || !empty($data['enabled'])) {
        return;
    }
    $data['enabled'] = true;
    $pdo->prepare('UPDATE site_content SET data = ?, updated_at = ?, updated_by = ? WHERE page_key = ?')
        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), gmdate('Y-m-d H:i:s'), 'Blog launch (automatic)', 'blog']);
}

/** Swaps a unique key for another one (only if the old one is still there). */
function replace_unique_key(PDO $pdo, string $table, string $old, string $new, string $columns): void
{
    $has = function (string $name) use ($pdo, $table): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $stmt->execute([$table, $name]);
        return (int) $stmt->fetchColumn() > 0;
    };
    if (!$has($new)) {
        $pdo->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$new` ($columns)");
    }
    if ($has($old)) {
        $pdo->exec("ALTER TABLE `$table` DROP INDEX `$old`");
    }
}

function create_tables(PDO $pdo): void
{
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_info (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        version INT UNSIGNED NOT NULL
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'admin',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_sessions (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        INDEX idx_sessions_user (user_id),
        INDEX idx_sessions_expiry (expires_at)
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS course_sequences (
        prefix VARCHAR(20) NOT NULL PRIMARY KEY,
        last_number INT UNSIGNED NOT NULL DEFAULT 0
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS applications (
        id VARCHAR(40) NOT NULL PRIMARY KEY,
        course_key VARCHAR(60) NOT NULL DEFAULT '',
        course_code VARCHAR(20) NOT NULL DEFAULT '',
        course_name VARCHAR(255) NOT NULL DEFAULT '',
        course_fee VARCHAR(60) NOT NULL DEFAULT '',
        status VARCHAR(30) NOT NULL DEFAULT 'pending_review',
        interview_date VARCHAR(40) NOT NULL DEFAULT '',
        applicant_name VARCHAR(255) NOT NULL DEFAULT '',
        applicant_phone VARCHAR(60) NOT NULL DEFAULT '',
        applicant_email VARCHAR(255) NOT NULL DEFAULT '',
        applicant_city VARCHAR(120) NOT NULL DEFAULT '',
        responses MEDIUMTEXT NOT NULL,
        acknowledgments TEXT NOT NULL,
        staff_notes MEDIUMTEXT NOT NULL,
        communications MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        INDEX idx_applications_created (created_at),
        INDEX idx_applications_status (status)
    ) $opts");

    // Website content published from the admin panel: one row per page (home, grooming, ...).
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_content (
        page_key VARCHAR(40) NOT NULL PRIMARY KEY,
        data MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        updated_by VARCHAR(190) NOT NULL DEFAULT ''
    ) $opts");

    // Images and PDFs uploaded from the admin panel (files live in uploads/).
    $pdo->exec("CREATE TABLE IF NOT EXISTS uploads (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL,
        path VARCHAR(255) NOT NULL UNIQUE,
        original_name VARCHAR(255) NOT NULL DEFAULT '',
        bytes INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL,
        created_by VARCHAR(190) NOT NULL DEFAULT ''
    ) $opts");

    // Grooming bookings. One row per pet; several pets in one order share a ref.
    $pdo->exec("CREATE TABLE IF NOT EXISTS bookings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ref VARCHAR(20) NOT NULL,
        slot_date DATE NOT NULL,
        slot_time CHAR(5) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'booked',
        service_id VARCHAR(60) NOT NULL DEFAULT '',
        service_title VARCHAR(255) NOT NULL DEFAULT '',
        pet MEDIUMTEXT NOT NULL,
        customer_name VARCHAR(255) NOT NULL DEFAULT '',
        customer_email VARCHAR(255) NOT NULL DEFAULT '',
        customer_phone VARCHAR(60) NOT NULL DEFAULT '',
        customer_area VARCHAR(255) NOT NULL DEFAULT '',
        contact_method VARCHAR(30) NOT NULL DEFAULT '',
        notes TEXT NOT NULL,
        calendar_href VARCHAR(500) NOT NULL DEFAULT '',
        calendar_status VARCHAR(20) NOT NULL DEFAULT 'pending',
        email_status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL,
        cancelled_at DATETIME NULL,
        cancelled_by VARCHAR(190) NOT NULL DEFAULT '',
        INDEX idx_bookings_slot (slot_date, slot_time),
        INDEX idx_bookings_ref (ref)
    ) $opts");

    // The unique (date, start time) rule: a slot can only ever have one row here,
    // so two people can never book the same start time, even at the same moment.
    $pdo->exec("CREATE TABLE IF NOT EXISTS slot_locks (
        slot_date DATE NOT NULL,
        slot_time CHAR(5) NOT NULL,
        booking_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (slot_date, slot_time)
    ) $opts");

    // Slots or whole days blocked by an admin (slot_time '' = the whole day).
    $pdo->exec("CREATE TABLE IF NOT EXISTS slot_blocks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slot_date DATE NOT NULL,
        slot_time CHAR(5) NOT NULL DEFAULT '',
        reason VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        created_by VARCHAR(190) NOT NULL DEFAULT '',
        staff VARCHAR(20) NOT NULL DEFAULT '',
        end_time CHAR(5) NOT NULL DEFAULT '',
        UNIQUE KEY uniq_block_staff (slot_date, slot_time, staff)
    ) $opts");

    // Team time each booking reserves (scheduling by person): who, and from/to in minutes.
    $pdo->exec("CREATE TABLE IF NOT EXISTS booking_segments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        slot_date DATE NOT NULL,
        staff VARCHAR(20) NOT NULL,
        start_min SMALLINT UNSIGNED NOT NULL,
        end_min SMALLINT UNSIGNED NOT NULL,
        kind VARCHAR(20) NOT NULL DEFAULT 'service',
        INDEX idx_day (slot_date, staff),
        INDEX idx_booking (booking_id)
    ) $opts");

    // Grooming invoices (numbers per financial year; the items are kept as issued).
    $pdo->exec("CREATE TABLE IF NOT EXISTS invoices (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        number VARCHAR(30) NOT NULL UNIQUE,
        invoice_date DATE NOT NULL,
        booking_ref VARCHAR(20) NOT NULL DEFAULT '',
        data MEDIUMTEXT NOT NULL,
        revision SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        email_status VARCHAR(20) NOT NULL DEFAULT 'not_sent',
        emailed_to VARCHAR(255) NOT NULL DEFAULT '',
        emailed_at DATETIME NULL,
        created_by VARCHAR(190) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        updated_by VARCHAR(190) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL,
        INDEX idx_ref (booking_ref, invoice_date)
    ) $opts");

    // Which bookings each invoice covers (a booking is on one invoice at most).
    $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_bookings (
        invoice_id INT UNSIGNED NOT NULL,
        booking_id INT UNSIGNED NOT NULL PRIMARY KEY,
        INDEX idx_invoice (invoice_id)
    ) $opts");

    // Razorpay deposits: one row per checkout order or payment link.
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL,
        purpose VARCHAR(20) NOT NULL DEFAULT 'grooming',
        razorpay_id VARCHAR(60) NOT NULL UNIQUE,
        booking_ref VARCHAR(20) NOT NULL DEFAULT '',
        boarding_id INT UNSIGNED NULL,
        amount DECIMAL(10,2) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'created',
        payment_id VARCHAR(60) NOT NULL DEFAULT '',
        link_url VARCHAR(255) NOT NULL DEFAULT '',
        hold_until DATETIME NOT NULL,
        paid_at DATETIME NULL,
        refunded_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        INDEX idx_hold (status, hold_until)
    ) $opts");

    // WhatsApp messages (the review request after a visit): one per invoice, with what happened.
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        invoice_id INT UNSIGNED NULL UNIQUE,
        booking_ref VARCHAR(20) NOT NULL DEFAULT '',
        kind VARCHAR(20) NOT NULL DEFAULT 'review',
        phone VARCHAR(20) NOT NULL DEFAULT '',
        status VARCHAR(20) NOT NULL,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        error VARCHAR(255) NOT NULL DEFAULT '',
        wamid VARCHAR(120) NOT NULL DEFAULT '',
        sent_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        INDEX idx_wamid (wamid)
    ) $opts");

    // One row per day, locked while a booking for that day is saved (so two can't overlap).
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedule_locks (
        slot_date DATE NOT NULL PRIMARY KEY
    ) $opts");

    // Short-lived copy of the calendar's busy times, so every visitor doesn't query the calendar.
    $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_cache (
        cache_key VARCHAR(64) NOT NULL PRIMARY KEY,
        fetched_at INT UNSIGNED NOT NULL,
        data MEDIUMTEXT NOT NULL
    ) $opts");

    // Course fee payments recorded by staff (an application can have several).
    $pdo->exec("CREATE TABLE IF NOT EXISTS course_payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        application_id VARCHAR(40) NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        paid_on DATE NOT NULL,
        mode VARCHAR(20) NOT NULL,
        reference VARCHAR(120) NOT NULL DEFAULT '',
        recorded_by VARCHAR(190) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        INDEX idx_payments_application (application_id),
        INDEX idx_payments_day (paid_on)
    ) $opts");

    // Studio closures: a date range, either all day or only some start times.
    $pdo->exec("CREATE TABLE IF NOT EXISTS closures (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        all_day TINYINT(1) NOT NULL DEFAULT 1,
        times VARCHAR(200) NOT NULL DEFAULT '[]',
        reason VARCHAR(255) NOT NULL DEFAULT '',
        calendar_hrefs TEXT NULL,
        created_by VARCHAR(190) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        INDEX idx_closures_range (start_date, end_date)
    ) $opts");

    // The daily closing: what actually happened with each booking.
    $pdo->exec("CREATE TABLE IF NOT EXISTS booking_closing (
        booking_id INT UNSIGNED NOT NULL PRIMARY KEY,
        status VARCHAR(20) NOT NULL DEFAULT '',
        amount DECIMAL(10,2) NULL,
        mode VARCHAR(20) NOT NULL DEFAULT '',
        reference VARCHAR(120) NOT NULL DEFAULT '',
        note VARCHAR(500) NOT NULL DEFAULT '',
        updated_by VARCHAR(190) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL
    ) $opts");

    // Every daily report that was emailed (a re-send is a new, corrected version).
    $pdo->exec("CREATE TABLE IF NOT EXISTS daily_reports (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        report_date DATE NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        sent_at DATETIME NOT NULL,
        sent_by VARCHAR(190) NOT NULL DEFAULT '',
        recipients TEXT NOT NULL,
        subject VARCHAR(300) NOT NULL DEFAULT '',
        html MEDIUMTEXT NOT NULL,
        text_body MEDIUMTEXT NOT NULL,
        INDEX idx_reports_date (report_date)
    ) $opts");

    // Boarding requests from the website checkout (confirmed by the team, not instantly).
    // Blog & Vlogs (Website Content CMS → Blog & Vlogs).
    $pdo->exec("CREATE TABLE IF NOT EXISTS blog_posts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(120) NOT NULL UNIQUE,
        kind VARCHAR(10) NOT NULL DEFAULT 'article',
        status VARCHAR(10) NOT NULL DEFAULT 'draft',
        title VARCHAR(200) NOT NULL DEFAULT '',
        summary VARCHAR(400) NOT NULL DEFAULT '',
        body MEDIUMTEXT NOT NULL,
        cover VARCHAR(500) NOT NULL DEFAULT '',
        cover_alt VARCHAR(200) NOT NULL DEFAULT '',
        video_url VARCHAR(500) NOT NULL DEFAULT '',
        keywords VARCHAR(400) NOT NULL DEFAULT '',
        seo_title VARCHAR(200) NOT NULL DEFAULT '',
        seo_description VARCHAR(300) NOT NULL DEFAULT '',
        author VARCHAR(120) NOT NULL DEFAULT '',
        published_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        created_by VARCHAR(190) NOT NULL DEFAULT '',
        updated_by VARCHAR(190) NOT NULL DEFAULT '',
        INDEX idx_blog_status (status, published_at)
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS boarding_requests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ref VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        customer_name VARCHAR(255) NOT NULL DEFAULT '',
        customer_email VARCHAR(255) NOT NULL DEFAULT '',
        customer_phone VARCHAR(60) NOT NULL DEFAULT '',
        contact_method VARCHAR(30) NOT NULL DEFAULT '',
        stay_date VARCHAR(40) NOT NULL DEFAULT '',
        stay_time VARCHAR(40) NOT NULL DEFAULT '',
        stay_end VARCHAR(40) NOT NULL DEFAULT '',
        nights SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        check_in DATE NULL,
        check_out DATE NULL,
        dogs SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        pets MEDIUMTEXT NOT NULL,
        items MEDIUMTEXT NOT NULL,
        total VARCHAR(40) NOT NULL DEFAULT '',
        trial_fee VARCHAR(40) NOT NULL DEFAULT '',
        notes TEXT NOT NULL,
        admin_log MEDIUMTEXT NULL,
        email_status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        INDEX idx_boarding_created (created_at),
        INDEX idx_boarding_status (status)
    ) $opts");

    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(20) NOT NULL,
        ip VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_rate_lookup (kind, ip, created_at)
    ) $opts");
}
