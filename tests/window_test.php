<?php
/**
 * Booking-window checks for getStartEndWindow() at fixed dates (RSSD-29293).
 *   docker exec redcap_2023_1_web php /var/www/html/modules-local/trackcovid_shared_scheduler_v9.9.9/tests/window_test.php
 * Pure computation: reads no records and writes nothing. CLI only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('NOAUTH', true);
require_once '/var/www/html/redcap_connect.php';

/** @var \Stanford\TrackCovidSharedAppointmentScheduler\TrackCovidSharedAppointmentScheduler $m */
$m = \ExternalModules\ExternalModules::getModuleInstance('trackcovid_shared_scheduler');

$at = fn($s) => strtotime($s);
$cv1 = ['window-size' => '30'];
$cv1End = ['window-size' => '30', 'booking-end-date' => '2027-02-28'];
$cv1End90 = ['window-size' => '90', 'booking-end-date' => '2027-02-28'];

// [label, baseline, offset, canceled, instance, now, childEligibility, expected start, expected end]
$cases = [
    ['no baseline, no end date: open to Dec 31', '', 0, false, $cv1, '2026-12-04 10:00:00', null,
        '2026-12-04 10:00:00', '2026-12-31 23:59:59'],
    ['no baseline, end date 2/28 replaces Dec 31', '', 0, false, $cv1End, '2026-12-04 10:00:00', null,
        '2026-12-04 10:00:00', '2027-02-28 23:59:59'],
    ['offset date + 90 days is cut at 2/28', '2026-12-03', 0, false, $cv1End90, '2026-12-04 10:00:00', null,
        '2026-12-04 10:00:00', '2027-02-28 23:59:59'],
    ['offset date + 30 days ends before 2/28: unchanged', '2026-12-03', 0, false, $cv1End, '2026-12-04 10:00:00', null,
        '2026-12-04 10:00:00', '2027-01-03 10:00:00'],
    ['offset date, no end date: unchanged', '2026-12-03', 0, false, ['window-size' => '90'], '2026-12-04 10:00:00', null,
        '2026-12-04 10:00:00', '2027-03-04 10:00:00'],
    ['Dec 30 + 2 days lead stays empty (as before)', '', 0, false, $cv1, '2026-12-30 12:00:00', '1',
        '2027-01-01 12:00:00', '2026-12-31 23:59:59'],
    ['Dec 30 + 2 days lead, end date set: open to 2/28', '', 0, false, $cv1End, '2026-12-30 12:00:00', '1',
        '2027-01-01 12:00:00', '2027-02-28 23:59:59'],
    ['Dec 31 itself still has a window', '', 0, false, $cv1, '2026-12-31 08:00:00', null,
        '2026-12-31 08:00:00', '2026-12-31 23:59:59'],
    // offsets are added in seconds (existing behaviour), so crossing into daylight time shifts the start by an hour
    ['VV2 (180 d) before CV1 booked, in Dec: empty (as before)', '', 180, false, $cv1, '2026-12-04 10:00:00', null,
        '2027-06-02 11:00:00', '2026-12-31 23:59:59'],
    ['VV2 (180 d) before CV1 booked, in Jan: to Dec 31 (as before)', '', 180, false, $cv1, '2027-01-05 10:00:00', null,
        '2027-07-04 11:00:00', '2027-12-31 23:59:59'],
    ['CV3 (365 d) before CV1 booked: empty (as before)', '', 365, false, $cv1, '2027-01-05 10:00:00', null,
        '2028-01-05 10:00:00', '2027-12-31 23:59:59'],
    ['end date on VV2 before CV1 booked stays empty', '', 180, false, $cv1End, '2026-12-04 10:00:00', null,
        '2027-06-02 11:00:00', '2026-12-31 23:59:59'],
    ['after the end date the window is empty', '', 0, false, $cv1End, '2027-03-05 10:00:00', null,
        '2027-03-05 10:00:00', '2027-02-28 23:59:59'],
    ['invalid end date is ignored', '', 0, false, ['window-size' => '30', 'booking-end-date' => '02/28/2027'],
        '2026-12-04 10:00:00', null, '2026-12-04 10:00:00', '2026-12-31 23:59:59'],
];

$fail = 0;
foreach ($cases as [$label, $baseline, $offset, $canceled, $instance, $now, $elig, $wantStart, $wantEnd]) {
    $m->setChildEligibility($elig);
    [$start, $end] = $m->getStartEndWindow($baseline, $offset, $canceled, $instance, $at($now));
    $ok = $at($start) === $at($wantStart) && $at($end) === $at($wantEnd);
    $fail += $ok ? 0 : 1;
    printf("%s  %-50s %s -> %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $start, $end,
        $ok ? '' : "   (want $wantStart -> $wantEnd)");
}

// getInstanceBookingEndDate edge values
$checks = [
    ['blank', [], null],
    ['valid', ['booking-end-date' => '2027-02-28'], $at('2027-02-28 23:59:59')],
    ['impossible date', ['booking-end-date' => '2027-02-30'], null],
    ['whitespace', ['booking-end-date' => ' 2027-02-28 '], $at('2027-02-28 23:59:59')],
];
foreach ($checks as [$label, $instance, $want]) {
    $got = $m->getInstanceBookingEndDate($instance);
    $ok = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  end date: %-41s %s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($got, true));
}

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
