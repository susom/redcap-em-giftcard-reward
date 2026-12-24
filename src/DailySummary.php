<?php
namespace Stanford\GiftcardReward;
/** @var \Stanford\GiftcardReward\GiftcardReward $module */

require_once $module->getModulePath() .  "src/VerifyLibraryClass.php";

use Exception;
use REDCap;
use Project;

if (!$module->isAuthorizedCronRequest()) {
    http_response_code(403);
    exit('Access Denied');
}

$pid = $module->getProjectId();
$module->runDailySummaryForProject($pid);
return;
