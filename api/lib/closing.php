<?php
/**
 * Daily closing: what happened with each grooming booking of a day (status,
 * amount collected, payment mode), walk-in / phone bookings, and the daily
 * report emailed from info@ to every Owner and Administrator.
 */

declare(strict_types=1);

if (!defined('PAWPAD_API')) {
    http_response_code(404);
    exit;
}

const CLOSING_STATUSES = ['completed' => 'Completed', 'no_show' => 'No-show', 'cancelled' => 'Cancelled'];

function closing_modes(): array
{
    // "Razorpay (online link)": paid with a Razorpay link (the invoice carries it); not money taken at the studio.
    return PAYMENT_MODES + ['razorpay' => 'Razorpay (online link)', 'not_paid' => 'Not paid'];
}

/** The closing date: today by default, up to a year back (or 30 days ahead for phone bookings). */
function closing_date(array $input, bool $allowFuture = false): DateTimeImmutable
{
    $date = (string) ($input['date'] ?? '');
    $day = $date === '' ? studio_today() : parse_studio_date($date);
    if (!$day || $day < studio_today()->modify('-1 year')) {
        json_error('Please choose a valid date (up to a year back).');
    }
    $latest = $allowFuture ? studio_today()->modify('+' . booking_days_ahead() . ' days') : studio_today();
    if ($day > $latest) {
        json_error($allowFuture ? 'Please choose a date up to ' . booking_days_ahead() . ' days ahead.' : 'The closing can only be done for today or an earlier day.');
    }
    return $day;
}

/**
 * Every booking of the day in time order, with its closing details. A booking
 * cancelled in the admin panel starts as "Cancelled"; the amount starts as
 * the service price (the admin panel may fill in the price list's price).
 */
function closing_rows(string $date): array
{
    $stmt = db()->prepare(
        'SELECT b.*, c.status AS c_status, c.amount AS c_amount, c.mode AS c_mode, c.reference AS c_reference,
                c.note AS c_note, c.updated_by AS c_updated_by, c.updated_at AS c_updated_at
         FROM bookings b LEFT JOIN booking_closing c ON c.booking_id = b.id
         WHERE b.slot_date = ? ORDER BY b.slot_time, b.id'
    );
    $stmt->execute([$date]);
    $rows = $stmt->fetchAll();
    // The invoice each booking is on, if any.
    $invoices = [];
    $inv = db()->prepare('SELECT ib.booking_id, i.id, i.number, i.email_status, i.emailed_to, i.emailed_at, i.revision, i.data, w.status AS w_status, w.reason AS w_reason, w.error AS w_error
        FROM invoice_bookings ib JOIN invoices i ON i.id = ib.invoice_id JOIN bookings b ON b.id = ib.booking_id
        LEFT JOIN whatsapp_messages w ON w.invoice_id = i.id WHERE b.slot_date = ?');
    $inv->execute([$date]);
    foreach ($inv->fetchAll() as $r) {
        $balance = (float) ((json_decode((string) $r['data'], true) ?: [])['balance'] ?? 0);
        $invoices[(int) $r['booking_id']] = ['id' => (int) $r['id'], 'number' => $r['number'], 'emailStatus' => $r['email_status'], 'revision' => (int) $r['revision'],
            'emailedTo' => (string) $r['emailed_to'], 'emailedAt' => to_iso($r['emailed_at']),
            'review' => $r['w_status'] !== null ? ['status' => $r['w_status'], 'reason' => $r['w_reason'], 'error' => $r['w_error']] : null,
            // What is still due, and its Razorpay link (shown under the booking in Today's Closing).
            'balance' => $balance, 'payLink' => invoice_pay_link_to_array((int) $r['id'], $balance)];
    }
    // The payment link of walk-in / phone bookings, so its buttons can show on the row.
    $payments = [];
    $refs = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'payment_ref')))));
    if ($refs) {
        $stmt = db()->prepare('SELECT * FROM payments WHERE id IN (' . implode(',', array_fill(0, count($refs), '?')) . ')');
        $stmt->execute($refs);
        foreach ($stmt->fetchAll() as $p) {
            $payments[(int) $p['id']] = deposit_payment_to_array($p);
        }
    }
    return array_map(function (array $row) use ($invoices, $payments): array {
        $b = booking_to_array($row);
        $b['payment'] = $payments[(int) ($row['payment_ref'] ?? 0)] ?? null;
        $b['invoice'] = $invoices[(int) $row['id']] ?? null;
        $saved = $row['c_updated_at'] !== null;
        $b['closing'] = [
            'saved' => $saved,
            // A booking cancelled in the admin panel is always "Cancelled" here.
            'status' => $row['status'] === 'cancelled' ? 'cancelled' : ($saved ? $row['c_status'] : ''),
            // What is still to pay at the studio: the price less a deposit paid online.
            'amount' => $saved && $row['c_amount'] !== null ? (float) $row['c_amount']
                : ($saved ? null : ($b['price'] !== null ? max(0, $b['price'] - ($b['depositStatus'] === 'paid' ? (float) $b['deposit'] : 0)) : null)),
            'mode' => $saved ? $row['c_mode'] : '',
            'reference' => $saved ? $row['c_reference'] : '',
            'note' => $saved ? $row['c_note'] : '',
            'updatedBy' => $saved ? $row['c_updated_by'] : '',
            'updatedAt' => $saved ? to_iso($row['c_updated_at']) : null,
        ];
        return $b;
    }, $rows);
}

function course_payments_on(string $date): array
{
    $stmt = db()->prepare(
        'SELECT p.*, a.applicant_name, a.course_name FROM course_payments p
         LEFT JOIN applications a ON a.id = p.application_id WHERE p.paid_on = ? ORDER BY p.id'
    );
    $stmt->execute([$date]);
    return array_map(function (array $row): array {
        return payment_to_array($row) + [
            'applicationId' => $row['application_id'],
            'candidate' => (string) ($row['applicant_name'] ?? ''),
            'course' => (string) ($row['course_name'] ?? ''),
        ];
    }, $stmt->fetchAll());
}

function closing_totals(array $rows, array $coursePayments): array
{
    $counts = ['completed' => 0, 'no_show' => 0, 'cancelled' => 0, 'none' => 0];
    $perMode = array_fill_keys(array_keys(PAYMENT_MODES), 0.0);
    $collected = 0.0;
    $online = 0.0; // paid online (Razorpay): website checkout, booking links and invoice links
    $notPaid = [];
    $missing = [];
    foreach ($rows as $b) {
        $c = $b['closing'];
        $counts[$c['status'] !== '' ? $c['status'] : 'none']++;
        if ($c['status'] === '') {
            $missing[] = $b;
        }
        if (isset(PAYMENT_MODES[$c['mode']]) && $c['amount'] !== null) {
            $perMode[$c['mode']] += $c['amount'];
            $collected += $c['amount'];
        }
        $paidOnline = ($b['depositStatus'] ?? '') === 'paid' ? (float) $b['deposit'] : 0.0;
        if ($c['status'] !== 'cancelled') {
            $online += $paidOnline;
        }
        $coveredOnline = $paidOnline > 0 && ($c['amount'] === null || (float) $c['amount'] <= 0);
        if ($c['status'] === 'completed' && !isset(PAYMENT_MODES[$c['mode']]) && !$coveredOnline) {
            $notPaid[] = $b;
        }
    }
    $courseTotal = array_sum(array_column($coursePayments, 'amount'));
    return [
        'counts' => $counts,
        'collected' => $collected,
        'perMode' => $perMode,
        'online' => $online,
        'notPaid' => $notPaid,
        'missing' => $missing,
        'courseTotal' => (float) $courseTotal,
        'grandTotal' => $collected + $courseTotal,
    ];
}

/**
 * Admissions for the report: applications waiting for an Owner/Administrator's
 * decision, interviews on the next day, and candidates enrolled on this day.
 */
function course_report_sections(string $date): array
{
    $next = parse_studio_date($date)->modify('+1 day')->format('Y-m-d');
    $awaiting = db()->query("SELECT * FROM applications WHERE status = 'interview_scheduled' ORDER BY interview_date, id")->fetchAll();
    $stmt = db()->prepare("SELECT * FROM applications WHERE status = 'interview_scheduled' AND interview_date LIKE ? ORDER BY interview_date, id");
    $stmt->execute([$next . '%']);
    $tomorrow = $stmt->fetchAll();
    // enrolled_at is stored in UTC; the day is the studio's (IST) day.
    $from = slot_start($date, '00:00')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $to = slot_start($next, '00:00')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $stmt = db()->prepare("SELECT * FROM applications WHERE status = 'enrolled' AND enrolled_at >= ? AND enrolled_at < ? ORDER BY enrolled_at");
    $stmt->execute([$from, $to]);
    $payments = payments_by_application();
    $enrolled = array_map(function (array $row) use ($payments): array {
        $list = $payments[$row['id']] ?? [];
        return $row + ['paid_total' => array_sum(array_column($list, 'amount')), 'paid_modes' => implode(', ', array_unique(array_column($list, 'modeLabel')))];
    }, $stmt->fetchAll());
    return ['next' => $next, 'awaiting' => $awaiting, 'tomorrow' => $tomorrow, 'enrolled' => $enrolled];
}

function daily_report_versions(string $date): array
{
    $stmt = db()->prepare('SELECT id, report_date, version, sent_at, sent_by, recipients, subject FROM daily_reports WHERE report_date = ? ORDER BY version');
    $stmt->execute([$date]);
    return array_map('daily_report_meta', $stmt->fetchAll());
}

function daily_report_meta(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'date' => $row['report_date'],
        'version' => (int) $row['version'],
        'corrected' => (int) $row['version'] > 1,
        'sentAt' => to_iso($row['sent_at']),
        'sentBy' => $row['sent_by'],
        'recipients' => json_decode((string) $row['recipients'], true) ?: [],
        'subject' => $row['subject'],
    ];
}

function closing_day(array $input): array
{
    $day = closing_date($input, true);
    $date = $day->format('Y-m-d');
    $rows = closing_rows($date);
    $payments = course_payments_on($date);
    $totals = closing_totals($rows, $payments);
    return [
        'date' => $date,
        'label' => $day->format('l, j F Y'),
        'isFuture' => $day > studio_today(),
        'bookings' => $rows,
        'coursePayments' => $payments,
        'totals' => [
            'counts' => $totals['counts'],
            'collected' => $totals['collected'],
            'perMode' => $totals['perMode'],
            'online' => $totals['online'],
            'courseTotal' => $totals['courseTotal'],
            'grandTotal' => $totals['grandTotal'],
            'notPaidCount' => count($totals['notPaid']),
            'missingCount' => count($totals['missing']),
        ],
        'reports' => daily_report_versions($date),
        'statuses' => CLOSING_STATUSES,
        'modes' => closing_modes(),
    ];
}

function save_closing(array $admin, array $input): array
{
    $booking = find_booking((int) ($input['bookingId'] ?? 0));
    if (parse_studio_date($booking['slot_date']) > studio_today()) {
        json_error('This booking is in the future. Its closing can be filled in on the day.');
    }
    $status = (string) ($input['status'] ?? '');
    if ($status !== '' && !isset(CLOSING_STATUSES[$status])) {
        json_error('Unknown status.');
    }
    $mode = (string) ($input['mode'] ?? '');
    if ($mode !== '' && !isset(closing_modes()[$mode])) {
        json_error('Unknown payment mode.');
    }
    $amountInput = $input['amount'] ?? '';
    $amount = null;
    if ($amountInput !== '' && $amountInput !== null) {
        $amount = parse_amount($amountInput);
        if ($amount === null) {
            json_error('The amount must be a number, for example 1500.');
        }
    }
    $reference = clean_text(str_replace(["\r", "\n"], ' ', (string) ($input['reference'] ?? '')), 120);
    $note = clean_text(str_replace(["\r", "\n"], ' ', (string) ($input['note'] ?? '')), 500);
    // "Cancelled" here cancels the booking itself (calendar, Upcoming Grooming, unpaid link).
    // A booking paid online is cancelled from Upcoming Grooming, where the refund is chosen.
    $cancelNow = $status === 'cancelled' && in_array($booking['status'], ['booked', 'pending'], true);
    if ($cancelNow && ($booking['deposit_status'] ?? '') === 'paid') {
        json_error('This booking was paid online. Please cancel it with "Cancel booking" in Upcoming Grooming, so you can choose the refund.');
    }
    db()->prepare(
        'INSERT INTO booking_closing (booking_id, status, amount, mode, reference, note, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status), amount = VALUES(amount), mode = VALUES(mode), reference = VALUES(reference),
            note = VALUES(note), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
    )->execute([$booking['id'], $status, $amount, $mode, $reference, $note, $admin['email'], now_utc()]);

    if ($cancelNow) {
        cancel_booking_from_closing($admin, $booking);
        $booking = find_booking((int) $booking['id']);
    } elseif ($status !== 'cancelled' && $booking['status'] === 'cancelled' && !in_array($booking['deposit_status'] ?? '', ['refunded', 'partly_refunded'], true)) {
        restore_cancelled_booking($admin, $booking);
        $booking = find_booking((int) $booking['id']);
    }

    // Completed and the payment mode chosen: the invoice is made (and emailed) once every pet of this booking is done.
    // A no-show keeps the deposit (Leena's rule); changing it back makes it "paid" again.
    if (in_array($booking['deposit_status'] ?? '', ['paid', 'kept'], true)) {
        db()->prepare('UPDATE bookings SET deposit_status = ? WHERE id = ?')->execute([$status === 'no_show' ? 'kept' : 'paid', $booking['id']]);
        $booking['deposit_status'] = $status === 'no_show' ? 'kept' : 'paid';
    }
    $paidUp = $mode !== '' || ($amount !== null && $amount <= 0 && ($booking['deposit_status'] ?? '') === 'paid');
    $invoice = $status === 'completed' && $paidUp ? auto_invoice($admin, (int) $booking['id']) : null;
    // An invoice that already exists follows the payment mode (paid at the studio, or a Razorpay link).
    $existing = invoice_for_booking((int) $booking['id']);
    if ($existing && !$invoice) {
        refresh_invoice_payment((int) $existing['id']);
    }
    $group = invoice_group_rows($booking['ref'], $booking['slot_date']);
    foreach (closing_rows($booking['slot_date']) as $row) {
        if ($row['id'] === (int) $booking['id']) {
            return ['booking' => $row, 'invoiceNotice' => $invoice['message'] ?? '', 'invoiceEmailed' => $invoice['emailSent'] ?? false,
                'group' => array_map(function (array $b): array {
                    return ['id' => $b['id'], 'invoice' => $b['invoice']];
                }, $group)];
        }
    }
    return [];
}

/**
 * A walk-in or phone booking, at any start time. It reserves the team's time
 * (who does what, from schedule.php) and adds an event to the info@ calendar.
 * If the time clashes, the admin panel is told first and can choose "Book anyway".
 */
function add_walkin(array $admin, array $input): array
{
    $day = closing_date($input, true);
    $date = $day->format('Y-m-d');
    $name = clean_text($input['customerName'] ?? '', 255);
    $phone = clean_text($input['phone'] ?? '', 60);
    $email = clean_text($input['email'] ?? '', 255);
    if ($name === '') {
        json_error('Please enter the customer\'s name.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('The email address doesn\'t look right.');
    }
    // One or more pets, each with its own service and start time (older clients send one pet's fields).
    $rawPets = is_array($input['pets'] ?? null) && $input['pets'] ? array_values($input['pets']) : [$input];
    if (count($rawPets) > 10) {
        json_error('Please add at most 10 pets at a time.');
    }
    $pets = [];
    foreach ($rawPets as $n => $rp) {
        if (!is_array($rp)) {
            json_error('Pet ' . ($n + 1) . ' is not filled in correctly.');
        }
        $time = (string) ($rp['time'] ?? '');
        if (!valid_hm($time)) {
            json_error(count($rawPets) > 1 ? 'Please choose the time for pet ' . ($n + 1) . '.' : 'Please choose the time.');
        }
        $serviceId = substr(strtolower(preg_replace('/[^A-Za-z0-9-]/', '', (string) ($rp['serviceId'] ?? ''))), 0, 60) ?: 'grooming-unspecified';
        $amount = null;
        if (($rp['amount'] ?? '') !== '' && ($rp['amount'] ?? null) !== null) {
            $amount = parse_amount($rp['amount']);
            if ($amount === null) {
                json_error('The amount' . (count($rawPets) > 1 ? ' for pet ' . ($n + 1) : '') . ' must be a number, for example 1500.');
            }
        }
        $pets[] = [
            'time' => $time,
            'serviceId' => $serviceId,
            'serviceTitle' => clean_text($rp['serviceTitle'] ?? '', 255) ?: 'Grooming',
            'pet' => clean_pet(['name' => $rp['petName'] ?? '', 'type' => clean_text($rp['petType'] ?? '', 10), 'breed' => $rp['breed'] ?? '']),
            'matted' => !empty($rp['matted']) && $serviceId !== MATTED_SERVICE,
            'amount' => $amount,
        ];
    }
    $mode = (string) ($input['mode'] ?? '');
    if ($mode !== '' && !isset(closing_modes()[$mode])) {
        json_error('Unknown payment mode.');
    }
    $status = (string) ($input['status'] ?? '');
    if ($status !== '' && !isset(CLOSING_STATUSES[$status])) {
        json_error('Unknown status.');
    }
    if ($day > studio_today()) {
        $status = ''; // a phone booking for a later day has not happened yet
    }
    $notes = clean_text($input['notes'] ?? '', 2000);
    $past = $day < studio_today();
    // Earlier days are only recorded for the closing: no clash check.
    $force = !empty($input['force']) || $past;
    // Phone / WhatsApp bookings: one Razorpay payment link for the full price of every pet;
    // the times are held until it is paid.
    $depositLink = ($mode === 'razorpay' || !empty($input['depositLink'])) && deposits_active() && !$past && $status === '';
    if ($depositLink && $phone === '' && $email === '') {
        json_error('To send a payment link, please enter the customer\'s phone number or email.');
    }
    $total = 0.0;
    foreach ($pets as $n => $pt) {
        $pets[$n]['deposit'] = $depositLink ? deposit_for($pt['amount'] ?? server_service_price($pt['serviceId'])) : null;
        if ($depositLink && $pets[$n]['deposit'] === null) {
            json_error('Please choose the service or type the amount' . (count($pets) > 1 ? ' for pet ' . ($n + 1) : '') . ', so the payment link can be made for the full price.');
        }
        $total += (float) $pets[$n]['deposit'];
    }

    // Calendar events added by hand (read fresh). If it can't be read, the team's time is still checked.
    $calendar = $past ? ['ok' => true, 'busy' => []] : calendar_busy($day, $day->modify('+1 day'), true);
    $calendarNote = $calendar['ok'] ? '' : ' (The info@ calendar could not be read, so its events were not checked.)';

    $now = now_utc();
    $pdo = db();
    for ($attempt = 1; ; $attempt++) {
        $pdo->beginTransaction();
        try {
            lock_schedule_day($pdo, $date);
            $ref = 'PAW-' . str_pad((string) next_sequence($pdo, '#GROOMING'), 4, '0', STR_PAD_LEFT);
            $ids = [];
            $clashes = [];
            $warnings = [];
            foreach ($pets as $n => $pt) {
                // Read again for each pet, so the pets added just before are counted too.
                $schedule = day_schedules([$date], true, $calendar['ok'] ? $calendar : ['ok' => true, 'busy' => []])[$date];
                $fit = fit_booking($schedule, $pt['serviceId'], $pt['matted'], hm_to_min($pt['time']), $force);
                $who = count($pets) > 1 ? ($pt['pet']['name'] !== '' ? $pt['pet']['name'] : 'pet ' . ($n + 1)) . ': ' : '';
                if ($fit['segments'] === null) {
                    $pdo->rollBack();
                    send_clash($who . $fit['clash']);
                }
                if ($fit['clash'] !== '' && !$past) {
                    $clashes[] = $who . $fit['clash'];
                }
                if ($fit['warning'] !== '') {
                    $warnings[] = $who . $fit['warning'];
                }
                $logText = 'Walk-in / phone booking added from the daily closing.'
                    . ($fit['clash'] !== '' && !$past ? ' Booked despite a clash: ' . $fit['clash'] . '.' : '');
                $log = json_encode([['date' => to_iso($now), 'by' => $admin['email'], 'text' => $logText]], JSON_UNESCAPED_UNICODE);
                $pdo->prepare(
                    'INSERT INTO bookings (ref, slot_date, slot_time, status, service_id, service_title, pet, customer_name,
                        customer_email, customer_phone, customer_area, contact_method, notes, created_at, price, source, admin_log, email_status, matted, deposit, deposit_status, whatsapp_optin)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$ref, $date, $pt['time'], $depositLink ? 'pending' : 'booked', $pt['serviceId'], $pt['serviceTitle'], json_encode($pt['pet'], JSON_UNESCAPED_UNICODE),
                    $name, $email, $phone, '', 'walk-in', $notes, $now, $pt['amount'], 'walkin', $log, $email !== '' && $depositLink ? 'pending' : 'not_needed', $pt['matted'] ? 1 : 0,
                    $pt['deposit'], $depositLink ? 'awaiting' : '', !empty($input['whatsappOptIn']) ? 1 : 0]);
                $id = (int) $pdo->lastInsertId();
                save_segments($pdo, $id, $date, $fit['segments']);
                $pets[$n]['id'] = $id;
                $pets[$n]['segments'] = $fit['segments'];
                $ids[] = $id;
                // With a payment link, the price is paid online: the closing shows only what is left (extras).
                $closingAmount = $depositLink ? null : $pt['amount'];
                if ($status !== '' || $closingAmount !== null || $mode !== '') {
                    $pdo->prepare('INSERT INTO booking_closing (booking_id, status, amount, mode, reference, note, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$id, $status, $closingAmount, $mode, clean_text($input['reference'] ?? '', 120), '', $admin['email'], $now]);
                }
            }
            $pdo->commit();
            break;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($attempt < 5 && is_retryable_lock_error($e)) {
                usleep(random_int(20000, 120000));
                continue;
            }
            throw $e;
        }
    }
    $warning = trim(($clashes ? 'Booked despite a clash: ' . implode('; ', $clashes) . '. ' : '') . implode(' ', $warnings));
    $first = $pets[0];
    $petNames = implode(', ', array_filter(array_map(function (array $pt): string {
        return $pt['pet']['name'];
    }, $pets)));
    $what = count($pets) > 1 ? count($pets) . ' pets' . ($petNames !== '' ? ' (' . $petNames . ')' : '') : $first['serviceTitle'];

    if ($depositLink) {
        // Valid 2 hours (never past the first appointment, never under Razorpay's 15-minute minimum).
        $nowTs = time();
        $startTs = min(array_map(function (array $pt) use ($date): int {
            return slot_start($date, $pt['time'])->getTimestamp();
        }, $pets));
        $expiresTs = max($nowTs + 16 * 60, min($nowTs + (int) round(deposit_link_hours() * 3600), $startTs));
        $expires = (new DateTimeImmutable('@' . $expiresTs))->setTimezone(studio_tz());
        $link = create_razorpay_link($total, 'Pawpad booking ' . $ref . ' (' . $what . ', ' . friendly_slot($date, $first['time']) . ')',
            ['name' => $name, 'phone' => $phone, 'email' => $email], $expires, $ref, ['ref' => $ref, 'purpose' => 'grooming'], false);
        if ($link) {
            $paymentRow = new_payment('link', 'grooming', $link['id'], $ref, $total, $expires, $link['url']);
            $pdo->prepare('UPDATE bookings SET payment_ref = ? WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')')->execute([$paymentRow]);
            // The calendar events and confirmation follow when the payment is made.
            return closing_day(['date' => $date]) + [
                'added' => ['id' => $ids[0], 'ids' => $ids, 'ref' => $ref],
                'slotBlocked' => true,
                'calendarSynced' => false,
                'warning' => $warning,
                'invoiceNotice' => '',
                'depositLink' => ['url' => $link['url'], 'amount' => $total, 'expires' => $expires->format('g:i A, j M')],
                'slotMessage' => 'Payment link for ' . inr($total) . ' made; the team\'s time is held until ' . $expires->format('g:i A, j M') . '. '
                    . 'It has not been sent yet: use Email Payment Link, Send on WhatsApp or Copy link on the booking row.',
            ];
        }
        // Razorpay couldn't be reached: keep the bookings, paid at the studio.
        $pdo->prepare("UPDATE bookings SET status = 'booked', deposit = NULL, deposit_status = '' WHERE id IN (" . implode(',', array_map('intval', $ids)) . ')')->execute();
        $warning = trim($warning . ' Razorpay could not make the payment link, so the booking was saved without an online payment.');
    }

    $synced = true;
    foreach ($pets as $pt) {
        $href = '';
        if (!$past) {
            $href = add_booking_event(['id' => $pt['id'], 'ref' => $ref, 'date' => $date, 'time' => $pt['time'], 'pet' => $pt['pet'], 'serviceTitle' => $pt['serviceTitle'], 'segments' => $pt['segments']],
                $name, $phone, '(walk-in / phone)', $notes);
            $synced = $synced && $href !== '';
        }
        $pdo->prepare('UPDATE bookings SET calendar_href = ?, calendar_status = ? WHERE id = ?')
            ->execute([$href, $href !== '' ? 'synced' : ($past ? 'not_blocked' : 'failed'), $pt['id']]);
    }
    if (!$past) {
        forget_calendar_cache();
    }

    // Added as completed (a walk-in that is done): its invoice (one for all the pets) is made straight away.
    $invoice = $status === 'completed' && $mode !== '' ? auto_invoice($admin, $ids[0]) : null;
    $segments = [];
    foreach ($pets as $pt) {
        $segments = array_merge($segments, $pt['segments']);
    }
    return closing_day(['date' => $date]) + [
        'invoiceNotice' => $invoice['message'] ?? '',
        'added' => ['id' => $ids[0], 'ids' => $ids, 'ref' => $ref],
        'slotBlocked' => !$past,
        'calendarSynced' => !$past && $synced,
        'warning' => $warning,
        'slotMessage' => $past
            ? 'Recorded for the closing.'
            : 'Team time reserved: ' . segments_label($segments) . '.'
                . ($synced ? ' Added to the info@ calendar.' : ' ⚠️ A calendar event could not be added.') . $calendarNote,
    ];
}

// ---------------------------------------------------------------------------
// The daily report
// ---------------------------------------------------------------------------

function report_recipients(): array
{
    $stmt = db()->query("SELECT email FROM admin_users WHERE role IN ('owner', 'admin') ORDER BY FIELD(role, 'owner', 'admin'), email");
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function html_text(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function booking_pet_label(array $b): string
{
    $pet = $b['pet'];
    return trim(($pet['name'] ?? '') . (($pet['type'] ?? '') !== '' ? ' (' . $pet['type'] . ')' : '')) ?: '—';
}

/**
 * The report for one day as an email: subject, HTML and plain text.
 */
function build_daily_report(string $date, array $sender, int $version): array
{
    $day = parse_studio_date($date);
    $rows = closing_rows($date);
    $payments = course_payments_on($date);
    $t = closing_totals($rows, $payments);
    $modes = closing_modes();
    $corrected = $version > 1;
    $dayLabel = $day->format('l, j F Y');
    $sentAt = (new DateTimeImmutable('now', studio_tz()))->format('j M Y, g:i A');
    $senderLabel = $sender['email'] . ' (' . role_label($sender['role']) . ')';
    $subject = ($corrected ? 'Corrected report: ' : '') . 'Pawpad daily report · ' . $day->format('D j M Y');

    $cell = 'padding:6px 8px;border:1px solid #ddd;text-align:left;vertical-align:top;';
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222;max-width:900px">';
    if ($corrected) {
        $html .= '<p style="background:#fff3cd;border:1px solid #e0b100;padding:8px 12px;font-weight:bold">Corrected report (version ' . $version
            . ') — this replaces the report sent earlier for this day.</p>';
    }
    $html .= '<h2 style="margin:0 0 4px">Pawpad daily closing — ' . html_text($dayLabel) . '</h2>'
        . '<p style="margin:0 0 16px;color:#555">Sent by ' . html_text($senderLabel) . ' on ' . html_text($sentAt) . ' (IST)</p>';

    $html .= '<h3 style="margin:16px 0 6px">Grooming</h3>';
    if (!$rows) {
        $html .= '<p>No grooming bookings on this day.</p>';
    } else {
        $html .= '<table style="border-collapse:collapse;width:100%"><tr style="background:#f3f0ea">';
        foreach (['Time', 'Ref', 'Customer', 'Pet', 'Service', 'Status', 'Amount', 'Payment mode', 'Note'] as $th) {
            $html .= '<th style="' . $cell . '">' . $th . '</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $b) {
            $c = $b['closing'];
            $status = $c['status'] !== '' ? CLOSING_STATUSES[$c['status']] : 'NOT SET';
            $mode = $c['mode'] !== '' ? $modes[$c['mode']] : '—';
            $note = trim(($c['reference'] !== '' ? 'Ref: ' . $c['reference'] . ' ' : '') . $c['note']);
            $html .= '<tr>'
                . '<td style="' . $cell . '">' . html_text($b['time']) . '</td>'
                . '<td style="' . $cell . '">' . html_text($b['ref']) . ($b['source'] === 'walkin' ? '<br><small>walk-in / phone</small>' : '') . '</td>'
                . '<td style="' . $cell . '">' . html_text($b['customer']['name']) . ($b['customer']['phone'] !== '' ? '<br><small>' . html_text($b['customer']['phone']) . '</small>' : '') . '</td>'
                . '<td style="' . $cell . '">' . html_text(booking_pet_label($b)) . '</td>'
                . '<td style="' . $cell . '">' . html_text($b['serviceTitle']) . '</td>'
                . '<td style="' . $cell . ($c['status'] === '' ? 'color:#b00;font-weight:bold;' : '') . '">' . html_text($status) . '</td>'
                . '<td style="' . $cell . 'text-align:right">' . ($c['amount'] !== null ? html_text(format_rupees($c['amount'])) : '—') . '</td>'
                . '<td style="' . $cell . '">' . html_text($mode) . '</td>'
                . '<td style="' . $cell . '">' . html_text($note) . '</td>'
                . '</tr>';
        }
        $html .= '</table>';
    }

    $html .= '<h3 style="margin:16px 0 6px">Totals</h3><table style="border-collapse:collapse">'
        . '<tr><td style="' . $cell . '">Completed</td><td style="' . $cell . '">' . $t['counts']['completed'] . '</td></tr>'
        . '<tr><td style="' . $cell . '">No-shows</td><td style="' . $cell . '">' . $t['counts']['no_show'] . '</td></tr>'
        . '<tr><td style="' . $cell . '">Cancelled</td><td style="' . $cell . '">' . $t['counts']['cancelled'] . '</td></tr>'
        . ($t['counts']['none'] > 0 ? '<tr><td style="' . $cell . 'color:#b00">No status set</td><td style="' . $cell . 'color:#b00">' . $t['counts']['none'] . '</td></tr>' : '');
    foreach (PAYMENT_MODES as $key => $label) {
        $html .= '<tr><td style="' . $cell . '">Grooming by ' . html_text($label) . '</td><td style="' . $cell . 'text-align:right">' . html_text(format_rupees($t['perMode'][$key])) . '</td></tr>';
    }
    $html .= '<tr><td style="' . $cell . 'font-weight:bold">Grooming total collected</td><td style="' . $cell . 'text-align:right;font-weight:bold">' . html_text(format_rupees($t['collected'])) . '</td></tr>'
        . '<tr><td style="' . $cell . '">Course payments</td><td style="' . $cell . 'text-align:right">' . html_text(format_rupees($t['courseTotal'])) . '</td></tr>'
        . '<tr><td style="' . $cell . 'font-weight:bold">Total received today</td><td style="' . $cell . 'text-align:right;font-weight:bold">' . html_text(format_rupees($t['grandTotal'])) . '</td></tr>'
        . '</table>';

    $html .= '<h3 style="margin:16px 0 6px">Not paid</h3>';
    if (!$t['notPaid']) {
        $html .= '<p>None — every completed grooming was paid.</p>';
    } else {
        $html .= '<ul>';
        foreach ($t['notPaid'] as $b) {
            $html .= '<li>' . html_text($b['time'] . ' · ' . $b['customer']['name'] . ' · ' . booking_pet_label($b) . ' · ' . $b['serviceTitle']
                . ($b['closing']['amount'] !== null ? ' · ' . format_rupees($b['closing']['amount']) : '')
                . ($b['closing']['mode'] === '' ? ' (payment mode not set)' : '')) . '</li>';
        }
        $html .= '</ul>';
    }

    $html .= '<h3 style="margin:16px 0 6px">Course payments</h3>';
    if (!$payments) {
        $html .= '<p>No course payments recorded on this day.</p>';
    } else {
        $html .= '<table style="border-collapse:collapse;width:100%"><tr style="background:#f3f0ea">';
        foreach (['Application', 'Candidate', 'Course', 'Amount', 'Mode', 'Reference', 'Recorded by'] as $th) {
            $html .= '<th style="' . $cell . '">' . $th . '</th>';
        }
        $html .= '</tr>';
        foreach ($payments as $p) {
            $html .= '<tr><td style="' . $cell . '">' . html_text($p['applicationId']) . '</td><td style="' . $cell . '">' . html_text($p['candidate'] ?: '(application deleted)')
                . '</td><td style="' . $cell . '">' . html_text($p['course']) . '</td><td style="' . $cell . 'text-align:right">' . html_text(format_rupees($p['amount']))
                . '</td><td style="' . $cell . '">' . html_text($p['modeLabel']) . '</td><td style="' . $cell . '">' . html_text($p['reference'])
                . '</td><td style="' . $cell . '">' . html_text($p['recordedBy']) . '</td></tr>';
        }
        $html .= '</table>';
    }
    // Admissions
    $adm = course_report_sections($date);
    $nextLabel = parse_studio_date($adm['next'])->format('l, j F');
    $sections = [
        ['Applications waiting for Admin approval', $adm['awaiting'], 'None.', function (array $a): string {
            return $a['applicant_name'] . ' · ' . $a['course_name'] . ' · interview ' . friendly_interview($a['interview_date']) . ' (' . $a['id'] . ')';
        }],
        ['Interviews on ' . $nextLabel, $adm['tomorrow'], 'No interviews.', function (array $a): string {
            return friendly_interview($a['interview_date']) . ' · ' . $a['applicant_name'] . ' · ' . $a['course_name'];
        }],
        ['Enrolled today', $adm['enrolled'], 'Nobody enrolled today.', function (array $a): string {
            return $a['applicant_name'] . ' · ' . $a['course_name'] . ' · paid ' . format_rupees((float) $a['paid_total']) . ($a['paid_modes'] !== '' ? ' (' . $a['paid_modes'] . ')' : '');
        }],
    ];
    foreach ($sections as [$title, $items, $empty, $line]) {
        $html .= '<h3 style="margin:16px 0 6px">' . html_text($title) . '</h3>';
        if (!$items) {
            $html .= '<p>' . html_text($empty) . '</p>';
        } else {
            $html .= '<ul>';
            foreach ($items as $item) {
                $html .= '<li>' . html_text($line($item)) . '</li>';
            }
            $html .= '</ul>';
        }
    }
    $html .= '<p style="color:#777;font-size:12px;margin-top:20px">Sent from the Pawpad admin panel. Owners and Administrators can see every report under “Daily Reports”.</p></div>';

    // Plain-text version for mail apps that don't show HTML.
    $lines = [];
    if ($corrected) {
        $lines[] = 'CORRECTED REPORT (version ' . $version . ') - this replaces the report sent earlier for this day.';
        $lines[] = '';
    }
    $lines[] = 'Pawpad daily closing - ' . $dayLabel;
    $lines[] = 'Sent by ' . $senderLabel . ' on ' . $sentAt . ' (IST)';
    $lines[] = '';
    $lines[] = 'GROOMING';
    if (!$rows) {
        $lines[] = 'No grooming bookings on this day.';
    }
    foreach ($rows as $b) {
        $c = $b['closing'];
        $lines[] = $b['time'] . ' | ' . $b['ref'] . ' | ' . $b['customer']['name'] . ' | ' . booking_pet_label($b) . ' | ' . $b['serviceTitle']
            . ' | ' . ($c['status'] !== '' ? CLOSING_STATUSES[$c['status']] : 'NOT SET')
            . ' | ' . ($c['amount'] !== null ? format_rupees($c['amount']) : '-')
            . ' | ' . ($c['mode'] !== '' ? $modes[$c['mode']] : '-')
            . ($c['reference'] !== '' ? ' | Ref: ' . $c['reference'] : '') . ($c['note'] !== '' ? ' | ' . $c['note'] : '');
    }
    $lines[] = '';
    $lines[] = 'TOTALS';
    $lines[] = 'Completed: ' . $t['counts']['completed'] . ' · No-shows: ' . $t['counts']['no_show'] . ' · Cancelled: ' . $t['counts']['cancelled']
        . ($t['counts']['none'] > 0 ? ' · No status set: ' . $t['counts']['none'] : '');
    foreach (PAYMENT_MODES as $key => $label) {
        $lines[] = 'Grooming by ' . $label . ': ' . format_rupees($t['perMode'][$key]);
    }
    $lines[] = 'Grooming total collected: ' . format_rupees($t['collected']);
    $lines[] = 'Course payments: ' . format_rupees($t['courseTotal']);
    $lines[] = 'Total received today: ' . format_rupees($t['grandTotal']);
    $lines[] = '';
    $lines[] = 'NOT PAID';
    if (!$t['notPaid']) {
        $lines[] = 'None.';
    }
    foreach ($t['notPaid'] as $b) {
        $lines[] = '- ' . $b['time'] . ' · ' . $b['customer']['name'] . ' · ' . booking_pet_label($b) . ' · ' . $b['serviceTitle'];
    }
    $lines[] = '';
    $lines[] = 'COURSE PAYMENTS';
    if (!$payments) {
        $lines[] = 'None.';
    }
    foreach ($payments as $p) {
        $lines[] = '- ' . $p['applicationId'] . ' · ' . ($p['candidate'] ?: '(application deleted)') . ' · ' . format_rupees($p['amount']) . ' · ' . $p['modeLabel']
            . ($p['reference'] !== '' ? ' · Ref: ' . $p['reference'] : '');
    }
    foreach ($sections as [$title, $items, $empty, $line]) {
        $lines[] = '';
        $lines[] = strtoupper($title);
        if (!$items) {
            $lines[] = $empty;
        }
        foreach ($items as $item) {
            $lines[] = '- ' . $line($item);
        }
    }

    return [
        'subject' => $subject,
        'html' => $html,
        'text' => implode("\n", $lines) . "\n",
        'missing' => array_map(function (array $b): array {
            return ['id' => $b['id'], 'time' => $b['time'], 'ref' => $b['ref'], 'customer' => $b['customer']['name'], 'pet' => booking_pet_label($b), 'service' => $b['serviceTitle']];
        }, $t['missing']),
    ];
}

function next_report_version(string $date): int
{
    $stmt = db()->prepare('SELECT COALESCE(MAX(version), 0) FROM daily_reports WHERE report_date = ?');
    $stmt->execute([$date]);
    return (int) $stmt->fetchColumn() + 1;
}

function preview_report(array $admin, array $input): array
{
    $date = closing_date($input)->format('Y-m-d');
    $version = next_report_version($date);
    return build_daily_report($date, $admin, $version) + [
        'date' => $date,
        'version' => $version,
        'corrected' => $version > 1,
        'recipients' => report_recipients(),
    ];
}

/**
 * Emails the report from info@ to every Owner and Administrator and saves it.
 * Stops with the list of bookings that have no status, unless "force" is set.
 */
function send_report(array $admin, array $input): array
{
    $date = closing_date($input)->format('Y-m-d');
    $version = next_report_version($date);
    $report = build_daily_report($date, $admin, $version);
    if ($report['missing'] && empty($input['force'])) {
        send_json([
            'ok' => false,
            'error' => count($report['missing']) . ' booking' . (count($report['missing']) > 1 ? 's have' : ' has') . ' no status yet.',
            'missing' => $report['missing'],
        ], 409);
    }
    $recipients = report_recipients();
    if (!$recipients) {
        json_error('There is no Owner or Administrator email to send the report to.');
    }
    $mail = send_html_mail('info', $recipients, $report['subject'], $report['html'], $report['text']);
    if (!$mail['sent']) {
        json_error('The report could not be emailed: ' . $mail['error'], 502);
    }
    db()->prepare('INSERT INTO daily_reports (report_date, version, sent_at, sent_by, recipients, subject, html, text_body) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$date, $version, now_utc(), $admin['email'], json_encode($recipients), $report['subject'], $report['html'], $report['text']]);
    return [
        'report' => daily_report_meta(db()->query('SELECT * FROM daily_reports WHERE id = ' . (int) db()->lastInsertId())->fetch()),
        'reports' => daily_report_versions($date),
    ];
}

/** Owner / Administrator: every report that was sent, newest first. */
function list_daily_reports(): array
{
    $rows = db()->query('SELECT id, report_date, version, sent_at, sent_by, recipients, subject FROM daily_reports ORDER BY report_date DESC, version DESC LIMIT 500')->fetchAll();
    return ['reports' => array_map('daily_report_meta', $rows)];
}

function get_daily_report(array $input): array
{
    $stmt = db()->prepare('SELECT * FROM daily_reports WHERE id = ?');
    $stmt->execute([(int) ($input['id'] ?? 0)]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('Report not found.', 404);
    }
    return ['report' => daily_report_meta($row) + ['html' => $row['html'], 'text' => $row['text_body']]];
}

/**
 * "Cancelled" chosen in Today's Closing: the booking is cancelled like in Upcoming Grooming
 * (calendar event removed, no longer in Upcoming Grooming, unpaid payment link cancelled),
 * without emailing the customer.
 */
function cancel_booking_from_closing(array $admin, array $row): void
{
    db()->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = ?, cancelled_by = ?, admin_log = ? WHERE id = ?")
        ->execute([now_utc(), $admin['email'], booking_log_entry($row, $admin, 'Cancelled in Today\'s Closing.'), $row['id']]);
    $removed = caldav_remove_events('pawpad-booking-' . $row['id'] . '-', (string) $row['calendar_href'], parse_studio_date($row['slot_date']));
    db()->prepare('UPDATE bookings SET calendar_status = ? WHERE id = ?')->execute([$removed ? 'removed' : 'remove_failed', $row['id']]);
    forget_calendar_cache();
    settle_deposit_on_cancel($row, 'keep');
}

/** "Cancelled" changed back in Today's Closing: the booking is on again (and back in the calendar). */
function restore_cancelled_booking(array $admin, array $row): void
{
    db()->prepare("UPDATE bookings SET status = 'booked', cancelled_at = NULL, cancelled_by = '', admin_log = ? WHERE id = ?")
        ->execute([booking_log_entry($row, $admin, 'Cancellation undone in Today\'s Closing.'), $row['id']]);
    if (parse_studio_date($row['slot_date']) >= studio_today()) {
        $pet = json_decode((string) $row['pet'], true) ?: [];
        $href = add_booking_event(['id' => (int) $row['id'], 'ref' => $row['ref'], 'date' => $row['slot_date'], 'time' => $row['slot_time'], 'pet' => $pet, 'serviceTitle' => $row['service_title']],
            (string) $row['customer_name'], (string) $row['customer_phone'], $row['customer_email'] ?: '(walk-in / phone)', (string) $row['notes']);
        db()->prepare('UPDATE bookings SET calendar_href = ?, calendar_status = ? WHERE id = ?')->execute([$href, $href !== '' ? 'synced' : 'failed', $row['id']]);
        forget_calendar_cache();
    }
}

