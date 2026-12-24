<?php

namespace Stanford\GiftcardReward;

use Exception;
use ExternalModules\ExternalModules;

require_once "emLoggerTrait.php";
require_once "src/InsertInstrumentHelper.php";
require_once "src/RewardInstance.php";
require_once "src/VerifyLibraryClass.php";

/**
 * Class GiftcardReward
 * @package Stanford\GiftcardReward
 *
 * This Gift Card Reward EM will automate the dispersement of gift cards based on logic specified in the configuration file.
 *
 * This module requires 2 projects to work in tandem.  The first project will be the gift card project specific to the study.
 * This project will store specific information needed for the study but it must also contain two fields required by this
 * module.  The additional required fields are: 1) a text field which stores the gift card library record id,
 * and 2) a field to store the status of the gift card (possible options are Reserved, Claimed, etc.).
 *
 * Th
 *
 */
class GiftcardReward extends \ExternalModules\AbstractExternalModule
{

    use emLoggerTrait;

    /**
     * @var \Stanford\GiftcardReward\VerifyLibraryClass;
     */
    private $verifyLibraryClass;

    /**
     * @var \Stanford\GiftcardReward\RewardInstance[];
     */
    private $rewardInstance;

    /**
     * @var \GuzzleHttp\Client
     */
    private $guzzleClient;
//    public function __construct() {
//        parent::__construct();
//    }

    /******************************************************************************************************************/
    /* HOOK METHODS                                                                                                   */
    /******************************************************************************************************************/
    /**
     * When the External Module configuration is saved, check to make sure each configuration is valid
     *
     * @param $project_id - this project ID
     */
    public function redcap_module_save_configuration($project_id)
    {

        // Get GiftCard Repo Info
        $gcr_pid = $this->getProjectSetting('gcr-pid');
        $gcr_event_id = $this->getProjectSetting('gcr-event-id');

        // First check the Gift Card Library to see if it is valid
        try {
            $gclib = $this->getVerifyLibraryClass($gcr_pid, $gcr_event_id, $this);
            [$validLib, $messageLib] = $gclib->verifyLibraryConfig();
            if (!$validLib) {
                $this->emError($messageLib);
                \REDCap::logEvent($messageLib);
            }
        } catch (Exception $ex) {
            $this->emError("Exception catch verifying Gift Card Library " . $ex->getMessage());
            \REDCap::logEvent("Exception catch verifying Gift Card Library", $ex->getMessage());
        }

        // Retrieve Gift Card configurations
        $instances = $this->getSubSettings('rewards');

        // Next check the Gift Card Project to see if it is valid
        [$validConfig, $mesageConfig] = $this->verifyEMConfigs($project_id, $gcr_pid, $gcr_event_id, $instances);
        if (!$validConfig) {
            $this->emError($mesageConfig);
            \REDCap::logEvent($mesageConfig);
        }
    }

    /**
     * When a record is saved, look at each Gift Card Configuration and make sure:
     *      1) Verify the configuration is valid
     *      2) If valid, check if the record meets the reward criteria
     *      3) If criteria is met
     *          a) Send out email to tell recipient that they have a gift card award
     *          b) Update the gift card library to reserve the gift card
     *          c) Update the current project to save the gift card rewards record and status
     *
     * @param $project_id
     * @param null $record
     * @param $instrument
     * @param $event_id
     * @param null $group_id
     * @param null $survey_hash
     * @param null $response_id
     * @param $repeat_instance
     */
    public function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {

        // Return the Reward configurations
        $gc_pid = $this->getProjectSetting("gcr-pid");
        $gc_event_id = $this->getProjectSetting("gcr-event-id");
        $alert_email = $this->getProjectSetting("alert-email");
        $cc_email = $this->getProjectSetting("cc-email");
        $configs = $this->getSubSettings("rewards");

        foreach ($configs as $index => $config_info) {

            // Check to see if this config should only be processed during batch processing.
            // If so, skip processing now.
            $batch_processing = $config_info['batch-processing'];
            if (empty($batch_processing)) {

                // Create a reward instance so we can process this record
                try {
                    $reward = $this->getRewardInstance($index, $this, $project_id, $gc_pid, $gc_event_id, $alert_email, $cc_email, $config_info);
                } catch (Exception $ex) {
                    $this->emDebug("Cannot create instance of class RewardInstance. Exception message: " . $ex->getMessage());
                    return;
                }

                // Once the reward instance is created, check to see if this record should receive an award.  If so, send it.
                [$status, $message] = $reward->verifyConfig();
                if ($status) {
                    //$this->emDebug("Looking at config " . $config_info["reward-title"] . " for record $record");

                    $eligible = $reward->checkRewardStatus($record);
                    if ($eligible) {
                        $message = "[PID:" . $project_id . "] - record $record is eligible for " . $config_info["reward-title"] . " reward.";
                        $this->emDebug($message);
                        [$rewardSent, $message] = $reward->processReward($record);

                        if ($rewardSent) {
                            $message = "Finished processing reward for [$project_id] record $record for " . $config_info["reward-title"] . " reward.";
                            $this->emLog($message);
                        } else {
                            $message .= "<br>ERROR: Reward for [PID:$project_id] record $record for " . $config_info["reward-title"] . " reward was not processed.";
                            $this->emError($message);
                            \REDCap::logEvent($message);
                        }
                    }
                } else {
                    $message = "[PID:" . $project_id . "] Reward configuration " . $config_info["reward-title"] . " is invalid so cannot evaluate for records!";
                    $this->emError($message);
                    \REDCap::logEvent($message);
                }
            }
        }
    }

    /******************************************************************************************************************/
    /* METHODS                                                                                                       */
    /******************************************************************************************************************/

    /**
     * This function takes the settings for each Gift Card configuration and rearranges them into arrays of subsettings
     * instead of arrays of key/value pairs. This is called from javascript so each configuration
     * can be verified in real-time.
     *
     * @param $key - JSON key where the subsettings are stored
     * @param $settings - retrieved list of subsettings from the html modal
     * @return array - the array of subsettings for each configuration
     */
    public function parseSubsettingsFromSettings($key, $settings)
    {
        $config = $this->getSettingConfig($key);
        if ($config['type'] !== "sub_settings") return false;

        // Get the keys that are part of this subsetting
        $keys = [];
        foreach ($config['sub_settings'] as $subSetting) {
            $keys[] = $subSetting['key'];
        }

        // Loop through the keys to pull values from $settings
        $subSettings = [];
        foreach ($keys as $key) {
            $values = $settings[$key];
            foreach ($values as $i => $value) {
                $subSettings[$i][$key] = $value;
            }
        }
        return $subSettings;
    }

    /**
     * This function will loop over all configs specified in the External Module Setup. Each config
     * will be checked for validity and the user will be warned it is not valid. If there no records
     * in the project yet, the logic when to send a reward cannot be tested.
     *
     * @param $gcr_pid - gift card library project id as specified in the config
     * @param $gcr_event_id = gift card reward library project event id where the rewards will be kept
     * @param $instances = array of configurations setup for gift card dispersement
     * @param null $alert_email = Email which will be alerted when the number of gift cards is low
     * @param null $cc_email = Email address to cc if setup in the configuration
     * @return array with overall status and an array of errors
     */
    public function verifyEMConfigs($project_id, $gcr_pid, $gcr_event_id, $instances, $alert_email = null, $cc_email = null)
    {

        $errors = array();
        $overallStatus = true;
        if (is_null($alert_email)) $alert_email = $this->getProjectSetting("alert-email");
        if (is_null($cc_email)) $cc_email = $this->getProjectSetting("cc-email");

        foreach ($instances as $index => $instance) {

            // Create a new reward instance and verify the config
            try {
                $reward = $this->getRewardInstance($index, $this, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance);

                [$result, $message] = $reward->verifyConfig();
                if ($result === false) {
                    $overallStatus = $result;
                    $this->emError("Errors with instance " . ($index + 1), $message);
                    \REDCap::logEvent("Errors with instance " . ($index + 1), $message);
                    $errors[] = '<b>Gift Card config ' . ($index + 1) . ' has error message:</b> ' . $message;
                }
            } catch (Exception $ex) {
                $this->emError("Cannot instantiate the Reward Instance with error: " . json_encode($ex));
                \REDCap::logEvent("Cannot instantiate the Reward Instance with error: ", json_encode($ex));
            }
        }

        return array($overallStatus, $errors);
    }

    /**
     * Retrieve any info we need about the Gift Card Library here.  Right now, if an event id is not
     * specified in the config file, retrieve it.
     *
     * @return BOOL (true if event id is valid otherwise false)
     */
    public function checkGiftCardLibEventId($proj, $event_id)
    {

        // Make sure we have an event_id in the gift card rewards project
        if (!isset($event_id) && ($proj->numEvents === 1)) {

            // If this project has only 1 event id and it wasn't specified, then set it.
            $lib_event_id = array_keys($proj->eventInfo)[0];

        } else if (!isset($event_id)) {

            // library event id is not set and cannot be determined
            $this->emError("Gift Card Library has more than 1 event - select one through the External Module Configuration");
            \REDCap::logEvent("Gift Card Library has more than 1 event - select one through the External Module Configuration");
            $lib_event_id = null;

        } else {
            $lib_event_id = $event_id;
        }

        return $lib_event_id;
    }

    /**
     * This is just a central repository for the gift card library required fields
     *
     * @return array - required fields in the gift card library project
     */
    public function getGiftCardLibraryFields()
    {

        // These are required fields for the gift card library project.  If any of these fields are not
        // present, we cannot continue.  We will give the option to upload a form with these fields.
        $gcr_required_fields = array('reward_id', 'egift_number', 'url', 'amount', 'status',
            'reward_hash', 'reward_name', 'reward_pid', 'reward_record',
            'reserved_ts', 'claimed_ts');

        return $gcr_required_fields;
    }


    /******************************************************************************************************************/
    /* CRON METHODS                                                                                                   */
    /******************************************************************************************************************/
    /**
     * Native REDCap crons run in-process via giftCardDisplaySummaryCron() and giftCardLogicCheck().
     * Direct HTTP access to src/ProcessCron.php and src/DailySummary.php is session-only (super user POST + CSRF) or CLI.
     * On framework v12, ExternalModules::checkCSRFToken() validates redcap_external_module_csrf_token on authenticated POSTs;
     * for defense-in-depth under REDCap 17.6+ (where System::checkCsrfToken() unsets $_POST['redcap_csrf_token'] and pushes
     * a new token onto $_SESSION['redcap_csrf_token']), check gcr_csrf_token / X-CSRF-Token against $_SESSION['gcr_csrf_token']
     * or any token in $_SESSION['redcap_csrf_token'].
     */
    public function isAuthorizedCronRequest(): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        if (!defined('NOAUTH') && $this->isSuperUser() && (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')) {
            $provided = $_POST['gcr_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
            $sessionToken = $_SESSION['gcr_csrf_token'] ?? '';
            $redcapTokens = $_SESSION['redcap_csrf_token'] ?? null;
            if (is_string($provided) && $provided !== '') {
                if (is_string($sessionToken) && $sessionToken !== '' && hash_equals($sessionToken, $provided)) {
                    return true;
                }
                if (is_array($redcapTokens)) {
                    foreach ($redcapTokens as $rcToken) {
                        if (is_string($rcToken) && $rcToken !== '' && hash_equals($rcToken, $provided)) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    public function runDailySummaryForProject($pid): void
    {
        $pid = (int)$pid;
        if ($pid <= 0) {
            return;
        }

        $gcr_pid = $this->getProjectSetting("gcr-pid", $pid);
        if (empty($gcr_pid)) {
            return;
        }
        $gcr_event_id = $this->getProjectSetting("gcr-event-id", $pid);
        $alert_email = $this->getProjectSetting("alert-email", $pid);
        $configs = $this->getSubSettings("rewards", $pid);
        if (empty($configs)) {
            return;
        }

        try {
            $gcr_proj = new \Project($gcr_pid);
            $gcr_proj->setRepeatingFormsEvents();
            $gcr_event_id = $this->checkGiftCardLibEventId($gcr_proj, $gcr_event_id);

            $gclib = new VerifyLibraryClass($gcr_pid, $gcr_event_id, $this);
            [$valid, $message] = $gclib->verifyLibraryConfig();

            if (!$valid) {
                $this->emError($message);
                \REDCap::logEvent($message, "", "", null, null, $pid);
                return;
            }
        } catch (Exception $ex) {
            $this->emError("Exception verifying Gift Card Library (pid=" . $gcr_pid . ") for project $pid - cannot create Daily Summary", $ex->getMessage());
            \REDCap::logEvent("Exception verifying Gift Card Library (pid=" . $gcr_pid . ") for project $pid - cannot create Daily Summary", $ex->getMessage(), "", null, null, $pid);
            return;
        }

        $body = '';
        $yesterday = date('Y-m-d', strtotime("-1 days"));
        foreach ($configs as $configNum => $config) {
            if (empty($config['optout-daily-summary'])) {
                $stats = $this->retrieveSummaryData($config, $gcr_pid, $gcr_event_id);
                if (empty($stats)) {
                    $this->emError("Skipping Daily Summary for project $pid, configuration " . ($configNum + 1) . " due to invalid or missing summary data.");
                    continue;
                }
                $titleEsc = htmlspecialchars((string)$config['reward-title'], ENT_QUOTES, 'UTF-8');
                $body .= "<br>";
                $body .= "<h4>" . $this->tt("display_title", $pid, $titleEsc) . "</h4>";
                $body .= "<ul>";
                $body .= "<li>" . $this->tt("sent_yesterday", $yesterday, $stats['sent_yesterday']) . "</li>";
                $body .= "<li>" . $this->tt("claimed_yesterday", $yesterday, $stats['claimed_yesterday']) . "</li>";
                $body .= "<li>" . $this->tt("not_claimed_gt_7days", $stats['sent_gt7days_ago']) . "</li>";
                $body .= "<li>" . $this->tt("not_claimed_le_7days", $stats['sent_lt7days_ago']) . "</li>";
                $body .= "<li>" . $this->tt("not_available", $stats['not_ready']) . "</li>";
                $body .= "<li>" . $this->tt("total_awarded", $stats['num_awarded']) . "</li>";
                $body .= "<li>" . $this->tt("total_claimed", $stats['num_claimed']) . "</li>";
                $body .= "<li>" . $this->tt("total_available", $stats['num_available']) . "</li>";
                if (!empty($stats['brand'])) {
                    $body .= "<ul>";
                    foreach ($stats['brand'] as $brand => $count) {
                        $body .= "<li>" . $this->tt("total_available_per_brand", htmlspecialchars((string)$brand, ENT_QUOTES, 'UTF-8'), $count) . "</li>";
                    }
                    $body .= "</ul>";
                }
                $body .= "</ul><br>";
            } else {
                $this->emLog("Skipping Daily Summary for project $pid, configuration " . ($configNum + 1));
            }
        }

        if ($body !== '' && !empty($alert_email)) {
            \REDCap::email($alert_email, $alert_email, "Gift Card Daily Summary for project $pid", $body);
        }
    }

    public function runProcessCronForProject($pid): void
    {
        $pid = (int)$pid;
        if ($pid <= 0) {
            return;
        }

        $gc_pid = $this->getProjectSetting("gcr-pid", $pid);
        if (empty($gc_pid)) {
            return;
        }
        $gc_event_id = $this->getProjectSetting("gcr-event-id", $pid);
        $alert_email = $this->getProjectSetting("alert-email", $pid);
        $cc_email = $this->getProjectSetting("cc-email", $pid);
        $configs = $this->getSubSettings("rewards", $pid);
        if (empty($configs)) {
            return;
        }

        $prevProj = $GLOBALS['Proj'] ?? null;
        try {
            $GLOBALS['Proj'] = new \Project($pid);

            foreach ($configs as $config_num => $config_info) {
                $use_cron = $config_info["enable-cron"];
                $batch_processing = $config_info["batch-processing"];
                if ($use_cron && empty($batch_processing)) {
                    $this->emDebug("Running through LogicChecker for project $pid and config " . ($config_num + 1) . " with title " . $config_info["reward-title"]);
                    try {
                        $reward = new RewardInstance($this, $pid, $gc_pid, $gc_event_id, $alert_email, $cc_email, $config_info);
                        $status = $reward->verifyConfig();
                        if (!$status) {
                            $message = "[Processing cron PID:" . $pid . "] Reward configuration " . $config_info["reward-title"] . " is invalid so cannot evaluate record logic!";
                            $this->emError($message);
                            \REDCap::logEvent($message, "", "", null, null, $pid);
                            continue;
                        }
                    } catch (Exception $ex) {
                        $this->emError("Cannot create instance of class RewardInstance. Exception message: " . $ex->getMessage());
                        \REDCap::logEvent("Cannot create instance of class RewardInstance. Exception message: ", $ex->getMessage(), "", null, null, $pid);
                        continue;
                    }

                    $fkField = $config_info['reward-fk-field'] ?? '';
                    if (!is_string($fkField) || !preg_match('/^[a-zA-Z0-9_]+$/', $fkField)) {
                        $this->emError("[Processing cron PID:$pid] Invalid reward-fk-field in config " . ($config_num + 1));
                        continue;
                    }
                    $config_event_id = $config_info['reward-fk-event-id'];
                    $filter = "[" . $fkField . "] = ''";
                    $proj_data = \REDCap::getData($pid, 'array', null, null, $config_event_id, null, null, null, null, $filter);

                    foreach ($proj_data as $record_id => $record_data) {
                        $eligible = $reward->checkRewardStatus($record_id);
                        if ($eligible) {
                            $message = "[PID:" . $pid . "] - record $record_id is eligible for " . $config_info["reward-title"] . " reward.";
                            $this->emDebug($message);
                            [$rewardSent, $message] = $reward->processReward($record_id);

                            if ($rewardSent) {
                                $message = "Finished processing reward for [$pid] record $record_id for " . $config_info["reward-title"] . " reward.";
                                $this->emDebug($message);
                            } else {
                                $message .= "<br>ERROR: Reward for [PID:$pid] record $record_id for " . $config_info["reward-title"] . " reward was not processed.";
                                $this->emError($message);
                                \REDCap::logEvent($message, "", "", null, null, $pid);
                            }
                        }
                    }
                } else {
                    $this->emDebug("Project id $pid is not using cron or is using batch processing for config " . ($config_num + 1));
                }
            }
        } finally {
            $GLOBALS['Proj'] = $prevProj;
        }
    }

    /**
     * This function will be called by the Cron on a daily basis. It processes DailySummary in-process for each enabled project.
     */
    public function giftCardDisplaySummaryCron()
    {
        $enabled = ExternalModules::getEnabledProjects($this->PREFIX);

        while ($row = $enabled->fetch_assoc()) {
            $proj_id = (int)$row['project_id'];
            $this->emDebug("Running Daily Summary in-process for project $proj_id");
            try {
                $this->runDailySummaryForProject($proj_id);
            } catch (\Throwable $ex) {
                // One project's problem must not stop the job for the others.
                $this->emError("Daily Summary failed for project $proj_id: " . $ex->getMessage());
                \REDCap::logEvent("Gift card Daily Summary failed", $ex->getMessage(), "", null, null, $proj_id);
                continue;
            }
            $this->emDebug("Completed Daily Summary for project $proj_id");
        }
    }

    /**
     * This function will be called by the Cron on a daily basis at 9am. It processes ProcessCron in-process for each enabled project.
     */
    public function giftCardLogicCheck()
    {
        $this->emDebug("Starting Gift Card Logic Cron");

        $enabled = ExternalModules::getEnabledProjects($this->PREFIX);

        while ($row = $enabled->fetch_assoc()) {
            $proj_id = (int)$row['project_id'];
            $this->emDebug("Running ProcessCron in-process for project $proj_id");
            try {
                $this->runProcessCronForProject($proj_id);
            } catch (\Throwable $ex) {
                // One project's problem must not stop the job for the others.
                $this->emError("ProcessCron failed for project $proj_id: " . $ex->getMessage());
                \REDCap::logEvent("Gift card ProcessCron failed", $ex->getMessage(), "", null, null, $proj_id);
                continue;
            }
            $this->emDebug("Completed ProcessCron for project $proj_id");
        }
    }

    public function getVerifyLibraryClass($gcr_pid, $gcr_event_id, $module): VerifyLibraryClass
    {
        if (!$this->verifyLibraryClass) {
            $this->setVerifyLibraryClass($gcr_pid, $gcr_event_id, $module);
        }
        return $this->verifyLibraryClass;
    }

    public function setVerifyLibraryClass($gcr_pid, $gcr_event_id, $module): void
    {
        $this->verifyLibraryClass = new VerifyLibraryClass($gcr_pid, $gcr_event_id, $module);
    }

    public function getRewardInstance($index, $module, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance): RewardInstance
    {
        if (is_null($index) or !$this->rewardInstance[$index]) {
            $this->setRewardInstance($index, $module, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance);
        }
        // if no index provided then RewardInstance was added to the end of the method. otherwise return index object.
        if (is_null($index)) {
            return end($this->rewardInstance);
        } else {
            return $this->rewardInstance[$index];
        }
    }

    public function setRewardInstance($index, $module, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance): void
    {
        if (is_null($index)) {
            $this->rewardInstance[] = new RewardInstance($module, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance);
        } else {
            $this->rewardInstance[$index] = new RewardInstance($module, $project_id, $gcr_pid, $gcr_event_id, $alert_email, $cc_email, $instance);
        }
    }

    public function getGuzzleClient(): \GuzzleHttp\Client
    {
        if (!$this->guzzleClient) {
            $this->setGuzzleClient(new \GuzzleHttp\Client());
        }
        return $this->guzzleClient;
    }

    public function setGuzzleClient(\GuzzleHttp\Client $guzzleClient): void
    {
        $this->guzzleClient = $guzzleClient;
    }


    /**
     * This function is called from the nightly cron for each gift card configuration that has not opted-out of receiving it.
     * The gift card library will be checked for the following:
     *          1) how many gift card rewards were sent in email yesterday
     *          2) How many gift card rewards were viewed(claimed) yesterday
     *          3) How many gift cards were sent > 7 days ago and have not been viewed
     *          4) How many gift cards were sent < 7 days ago and have not been viewed
     *          5) How many gift cards are still Ready to be awarded
     *          6) How many gift cards in total have been awarded
     *
     * @return array
     */
    public function retrieveSummaryData($config, $gcr_pid, $gcr_event_id)
    {

        $rewards_sent_yesterday = 0;
        $rewards_claimed_yesterday = 0;
        $num_gc_sent_more_than_7days_ago = 0;
        $num_gc_send_less_than_7days_ago = 0;
        $num_gc_notready = 0;
        $num_gc_available = 0;
        $num_gc_awarded = 0;
        $num_gc_claimed = 0;
        $today = strtotime(date('Y-m-d'));

        // Make sure we only retrieve the records that pertain to this configuration (based on gift card amount) and title
        $rewardAmount = (string)($config['reward-amount'] ?? '');
        if ($rewardAmount !== '' && !preg_match('/^[0-9]+(?:\.[0-9]+)?$/', $rewardAmount)) {
            $this->emError("Invalid reward-amount format for DailySummary [pid:$gcr_pid]");
            return array();
        }
        $filter = "[amount] = '" . $rewardAmount . "'";

        $data = \REDCap::getData($gcr_pid, 'array', null, null, $gcr_event_id, null, null, null, null, $filter);
        $brand_type = array();
        if (!empty($data)) {
            foreach ($data as $record_id => $event_info) {
                foreach ($event_info as $event_id => $record) {

                    $status = $record['status'];
                    if ($record['reward_name'] == $config['reward-title']) {
                        // Convert timestamps so we can do date math
                        $datetime_sent = strtotime(date($record['reserved_ts']));
                        $date_sent = strtotime(date("Y-m-d", $datetime_sent));

                        if ($record['claimed_ts'] !== '') {
                            $datetime_claimed = strtotime(date($record['claimed_ts']));
                            $date_claimed = strtotime(date("Y-m-d", $datetime_claimed));
                        } else {
                            $date_claimed = '';
                        }

                        $num_days_sent = intval(($today - $date_sent) / 86400);
                        if ($date_claimed != '') {
                            $num_days_claimed = intval(($today - $date_claimed) / 86400);
                        } else {
                            $num_days_claimed = 0;
                        }

                        // Num of gift cards sent yesterday
                        if (($num_days_sent == 1) && (!empty($record['reserved_ts']))) {
                            $rewards_sent_yesterday++;
                        }

                        // Num of gift cards claimed yesterday
                        if (($num_days_claimed == 1) && ($status == 3)) {
                            $rewards_claimed_yesterday++;
                        }

                        // Num of gift cards sent > 7 days ago and have not been viewed
                        if (($num_days_sent > 7) && ($status == 2)) {
                            $num_gc_sent_more_than_7days_ago++;
                        }

                        // Num of gift cards sent < 7 days ago and have not been viewed
                        if (($num_days_sent <= 7) && ($status == 2)) {
                            $num_gc_send_less_than_7days_ago++;
                        }

                        // Num of gift cards in total have been awarded
                        if (($status == 2) || ($status == 3)) {
                            $num_gc_awarded++;
                        }

                        // Num of gift cards in total have been claimed
                        if ($status == 3) {
                            $num_gc_claimed++;
                        }
                    }

                    // Num of gift cards with NOT Ready status (value of 0)
                    if ($status == 0) {
                        $num_gc_notready++;
                    }

                    // Num of gift cards with Ready status (value of 1 means Ready)
                    if ($status == 1) {
                        $brand = $record['brand'];
                        $num_gc_available++;
                        if (empty($brand_type[$brand])) {
                            $brand_type[$brand] = 1;
                        } else {
                            $brand_type[$brand]++;
                        }
                    }
                }
            }

        } else {
            $this->emError("No data was found for DailySummary from gc library [pid:$gcr_pid/event id:$gcr_event_id]");
            \REDCap::logEvent("No data was found for DailySummary from gc library [pid:$gcr_pid/event id:$gcr_event_id]");
        }

        $results = array(
            "sent_yesterday" => $rewards_sent_yesterday,
            "claimed_yesterday" => $rewards_claimed_yesterday,
            "sent_gt7days_ago" => $num_gc_sent_more_than_7days_ago,
            "sent_lt7days_ago" => $num_gc_send_less_than_7days_ago,
            "not_ready" => $num_gc_notready,
            "num_available" => $num_gc_available,
            "num_awarded" => $num_gc_awarded,
            "num_claimed" => $num_gc_claimed,
            "brand" => $brand_type
        );

        return $results;
    }

}