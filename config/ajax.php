<?php
namespace Stanford\GiftcardReward;
/** @var \Stanford\GiftcardReward\GiftcardReward $module */

use \Exception;
use \REDCap;

if (defined('NOAUTH') || !defined('USERID') || !USERID) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(array('result' => false, 'message' => array('Access Denied')));
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json');
    echo json_encode(array('result' => false, 'message' => array('Method Not Allowed')));
    exit();
}

$projectId = $module->getProjectId();
$isSuperUser = $module->isSuperUser();
if (!$isSuperUser) {
    if (empty($projectId)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(array('result' => false, 'message' => array('Access Denied')));
        exit();
    }
    $rights = $module->framework->getRights(USERID);
    if (empty($rights['design'])) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(array('result' => false, 'message' => array('Access Denied: design rights required')));
        exit();
    }
}

// HANDLE BUTTON ACTION
if (!empty($_POST['action']) && is_string($_POST['action'])) {

    $action = $_POST['action'];
    $result = false;
    $resultLib = null;
    $resultProj = null;
    $messageLib = null;
    $messageProj = null;
    $message = $delay = $callback = null;

    switch ($action) {
        case "insert_form":
            $module->emLog('In insert_form');
            break;
        case "designate_event":
            $module->emLog('In designate_event');
            break;
        case "getStatus":

            $raw = isset($_POST['raw']) && is_array($_POST['raw']) ? $_POST['raw'] : array();
            $gcrPid = filter_var($raw['gcr-pid'] ?? null, FILTER_VALIDATE_INT);
            if (!$gcrPid || $gcrPid <= 0) {
                http_response_code(400);
                header('Content-Type: application/json');
                echo json_encode(array('result' => false, 'message' => array('Invalid Gift Card Library Project ID')));
                exit();
            }
            if (!$isSuperUser) {
                $qRights = $module->query(
                    "SELECT 1 FROM redcap_user_rights WHERE project_id = ? AND username = ? AND (expiration IS NULL OR expiration >= CURDATE()) LIMIT 1",
                    array((int)$gcrPid, USERID)
                );
                if (!$qRights || $qRights->num_rows === 0) {
                    http_response_code(403);
                    header('Content-Type: application/json');
                    echo json_encode(array('result' => false, 'message' => array('Access Denied: you do not have access to the specified Gift Card Library project')));
                    exit();
                }
            }
            $gcrEventID = (isset($raw['gcr-event-id']) && ctype_digit((string)$raw['gcr-event-id'])) ? (int)$raw['gcr-event-id'] : null;
            unset($raw['gcr-pid'], $raw['gcr-event-id']);
            $data = \ExternalModules\ExternalModules::formatRawSettings($module->PREFIX, $projectId, $raw);

            // At this point we have the settings in individual arrays for each value.  The equivalent to ->getProjectSettings();

            // For this module, we want the subsettings of 'instance' - the repeating block of config
            $instances = $module->parseSubsettingsFromSettings('rewards', $data);
            try {
                $gclib = $module->getVerifyLibraryClass($gcrPid, $gcrEventID, $module);
                [$resultLib, $messageLib] = $gclib->verifyLibraryConfig();

            } catch (Exception $ex) {
                $module->emError('Exception when verifying Gift Card library in verifyGiftCardRepo');
                \REDCap::logEvent('Exception when verifying Gift Card library in verifyGiftCardRepo');
                $resultLib = false;
                $messageLib = array('Error verifying Gift Card Library.');
            }
            [$resultProj, $messageProj] = $module->verifyEMConfigs($projectId, $gcrPid, $gcrEventID, $instances);

            $result = true;
            $message = array();
            if (($resultLib === false) || ($resultProj === false)) {
                $result = false;

                if ($messageLib === null) {
                    $message = $messageProj;
                } else if ($messageProj === null) {
                    $message = $messageLib;
                } else {
                    $message = array_merge($messageLib, $messageProj);
                }
            }

            break;

        case "checkForms":
            $module->emLog('In checkForms');

            break;
        case "test":
            $module->emLog('In test');
            break;

    }

    header('Content-Type: application/json');
    echo json_encode(
        array(
            'result' => $result,
            'message' => $message,
            'callback' => $callback,
            'delay' => $delay
        )
    );
    exit();

}
