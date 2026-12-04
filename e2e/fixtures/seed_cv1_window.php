<?php
/**
 * Local-only fixture for RSSD-29293 (CV1 booking window stops at Dec 31 of the current year).
 *
 * Run inside the web container, never through the web server:
 *   docker exec redcap_2023_1_web php /var/www/html/modules-local/trackcovid_shared_scheduler_v9.9.9/e2e/fixtures/seed_cv1_window.php <mode>
 *
 * Modes:
 *   seed            add 7 test slots (Jan-Mar 2027) to the slots repo and one test participant with no CV1 data
 *   workaround-on   fill offset_date_field on the participant's CV1 event and raise the CV1 window-size
 *   workaround-off  undo workaround-on (window-size back to the value saved by workaround-on)
 *   end-date-on     set the CV1 instance's booking-end-date to 2027-02-28
 *   end-date-off    clear it
 *   clean           delete the test slots and the test participant
 *
 * Touches only the records it creates (IDs start with E2E). It never reads other records.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('NOAUTH', true);
require_once '/var/www/html/redcap_connect.php';

use ExternalModules\ExternalModules;

const PID = 233;            // local dev project using this scheduler (5 instances, CV1 = event 855)
const SLOTS_PID = 234;      // its local slots repository
const SLOTS_EVENT = 866;
const SCREENING_EVENT = 854;
const CV1_EVENT = 855;
const PREFIX = 'trackcovid_shared_scheduler';
const RECORD = 'E2E-CV1-001';
// Jan/Feb slots are inside the 2027-02-28 hard stop; the 02-28 and March ones test the edge and the cut-off.
// 2026-11-30 is a slot on/before an end date that has already passed (end-date-on 2026-12-01), for the
// "closed but crafted POST" check.
const SLOTS = ['2026-11-30 10:00:00', '2027-01-12 10:00:00', '2027-01-26 10:00:00', '2027-02-16 10:00:00', '2027-02-25 10:00:00',
    '2027-02-28 15:00:00', '2027-03-02 10:00:00', '2027-03-09 10:00:00'];
const END_DATE = '2027-02-28';
const WORKAROUND_WINDOW_DAYS = '90';
const BACKUP_FILE = '/tmp/rssd29293_window_size_backup.json';

function slotId($start)
{
    return 'E2E_' . date('ymd-Hi', strtotime($start));
}

function setWindowSize($value)
{
    $module = ExternalModules::getModuleInstance(PREFIX);
    $module->disableUserBasedSettingPermissions();   // CLI has no REDCap user
    $module->setProjectSetting('window-size', $value, PID);
}

function check($result, $what)
{
    if (!empty($result['errors'])) {
        fwrite(STDERR, "$what failed: " . print_r($result['errors'], true));
        exit(1);
    }
    echo "$what: ok (" . implode(',', array_keys((array)$result['ids'])) . ")\n";
}

$mode = $argv[1] ?? '';

switch ($mode) {
    case 'seed':
        $slots = [];
        foreach (SLOTS as $start) {
            $id = slotId($start);
            $slots[$id][SLOTS_EVENT] = [
                'record_id' => $id,
                'start' => $start,
                'end' => date('Y-m-d H:i:s', strtotime($start) + 30 * 60),
                'location' => '4',
                'number_of_participants' => '1',
                'slot_status' => '1',
                'slot_complete' => '2',
            ];
        }
        check(REDCap::saveData(SLOTS_PID, 'array', $slots), 'slots');
        $participant = [RECORD => [SCREENING_EVENT => [
            'record_id' => RECORD,
            'email_1' => 'e2e-cv1@example.org',
        ]]];
        check(REDCap::saveData(PID, 'array', $participant), 'participant');
        break;

    case 'workaround-on':
        $current = ExternalModules::getProjectSetting(PREFIX, PID, 'window-size');
        if (!file_exists(BACKUP_FILE)) {
            file_put_contents(BACKUP_FILE, json_encode($current));
        }
        $new = $current;
        $new[0] = WORKAROUND_WINDOW_DAYS;   // instance 0 = Study Entry (CV1), reservation event 855
        setWindowSize($new);
        echo 'window-size: ' . json_encode($current) . ' -> ' . json_encode($new) . "\n";
        $data = [RECORD => [CV1_EVENT => ['offset_date_field' => date('Y-m-d')]]];
        check(REDCap::saveData(PID, 'array', $data, 'overwrite'), 'offset_date_field=' . date('Y-m-d'));
        break;

    case 'workaround-off':
        if (file_exists(BACKUP_FILE)) {
            $backup = json_decode(file_get_contents(BACKUP_FILE), true);
            setWindowSize($backup);
            unlink(BACKUP_FILE);
            echo 'window-size restored: ' . json_encode($backup) . "\n";
        }
        $data = [RECORD => [CV1_EVENT => ['offset_date_field' => '']]];
        check(REDCap::saveData(PID, 'array', $data, 'overwrite'), 'offset_date_field cleared');
        break;

    case 'end-date-on':      // CV1 "latest bookable date" = 2027-02-28
    case 'end-date-off':     // blank again
        $module = ExternalModules::getModuleInstance(PREFIX);
        $module->disableUserBasedSettingPermissions();
        $current = $module->getProjectSetting('booking-end-date', PID) ?: array_fill(0, 5, null);
        $current[0] = $mode === 'end-date-on' ? ($argv[2] ?? END_DATE) : null;   // optional date argument
        $module->setProjectSetting('booking-end-date', $current, PID);
        echo 'booking-end-date: ' . json_encode($current) . "\n";
        break;

    case 'clean':
        foreach (SLOTS as $start) {
            REDCap::deleteRecord(SLOTS_PID, slotId($start));
            echo 'deleted slot ' . slotId($start) . "\n";
        }
        REDCap::deleteRecord(PID, RECORD);
        echo 'deleted participant ' . RECORD . "\n";
        break;

    default:
        fwrite(STDERR, "usage: php seed_cv1_window.php seed|workaround-on|workaround-off|clean\n");
        exit(2);
}
