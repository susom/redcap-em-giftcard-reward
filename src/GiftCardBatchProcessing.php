<?php
namespace Stanford\GiftcardReward;
/** @var \Stanford\GiftcardReward\GiftcardReward $module */

require_once $module->getModulePath() .  "src/BatchProcessingInstance.php";

use \Exception;
use \REDCap;

// The project menu shows this page to people with Project Design rights. The page itself asks for the same.
$rights = $module->isSuperUser() ? array('design' => 1) : $module->framework->getRights(USERID);
if (empty($rights['design'])) {
    http_response_code(403);
    exit('Access Denied');
}

$pid    = (int) $module->getProjectId();
$action = (isset($_POST['action']) && is_string($_POST['action'])) ? $_POST['action'] : null;

// The form carries this page's own token, which works the same on every REDCap version
if (empty($_SESSION['gcr_batch_token'])) {
    $_SESSION['gcr_batch_token'] = bin2hex(random_bytes(32));
}
$batchToken = $_SESSION['gcr_batch_token'];
if ($action === 'process'
    && !(isset($_POST['batch_token']) && is_string($_POST['batch_token']) && hash_equals($batchToken, $_POST['batch_token']))) {
    $action = null;
}

$stylesheet = $module->getUrl('config/batch.css', true, true);

// Retrieve all the gift card configurations for this project
$configs = $module->getSubSettings("rewards");

if ($action == "process") {

    // Retrieve the reward library that holds the gift cards
    $gcr_pid = $module->getProjectSetting("gcr-pid");
    $gcr_event_id = $module->getProjectSetting("gcr-event-id");
    $alert_email = $module->getProjectSetting("alert-email");
    $cc_email = $module->getProjectSetting("cc-email");

    // Process the selected records of each configuration. The form sends them as batch_records[configuration number][]
    $selected = (isset($_POST['batch_records']) && is_array($_POST['batch_records'])) ? $_POST['batch_records'] : array();
    foreach ($selected as $select_index => $records) {

        if (!isset($configs[$select_index]) || !is_array($records)) {
            continue;
        }
        $selected_config = $configs[$select_index];
        if (empty($selected_config['batch-processing']) || !empty($selected_config['dont-send-email'])) {
            continue;
        }

        // Process this config for the selected records to send out the gift cards
        try {
            $batch_message = '';
            $GCInstance = $module->getRewardInstance($select_index, $module, $pid, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $selected_config);
            $GCInstance->verifyConfig();

            foreach (array_filter($records, 'is_string') as $record) {

                // Make sure this record still needs to be processed and if so, process it
                $status = $GCInstance->checkRewardStatus($record);
                if ($status) {
                    list($rewardSent, $message) = $GCInstance->processReward($record);
                    if (empty($message)) {
                        $batch_message .= '<br>Sucessfully sent reward to record ' . $record;
                    } else {
                        $batch_message .= '<br>' . $message;
                    }
                } else {
                    $module->emDebug("Record $record is not due for reward " . $selected_config['reward-title']);
                }
            }

            // Tell the user that the gift cards were successfully processed
            $module->emDebug("Result of batch processing: " . $batch_message);

        } catch (Exception $ex) {
            $module->emError("Exception when sending batch GC for project $pid" . $ex->getMessage());
            \REDCap::logEvent("Exception when sending batch GC for project $pid", $ex->getMessage());
        }

    }

}


$finalHtml = '';
foreach ($configs as $configNum => $config) {

    // Loop over each config and see if the config is using the batch processing feature
    $configHtml = '';
    if (!empty($config['batch-processing']) and (empty($config['dont-send-email']))) {

        // Look for records that are ready for gift cards using the logic in the configuration
        $batchProc = new BatchProcessingInstance($pid, $config, $configNum);
        $configHtml = $batchProc->returnConfigHtml();
    }
    $finalHtml .= $configHtml;
}

require_once $module->getModulePath() . "config/batch.php";
