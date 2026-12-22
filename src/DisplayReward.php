<?php
namespace Stanford\GiftcardReward;
/** @var \Stanford\GiftcardReward\GiftcardReward $module */

use Piping;
use REDCap;
use Project;
use Exception;

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

function gcrEsc($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function gcrSafeCssColor($value, $default) {
    $value = trim((string)$value);
    if ($value !== '' && (preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) || preg_match('/^[a-zA-Z]{1,32}$/', $value))) {
        return $value;
    }
    return $default;
}

function gcrSafeUrl($value) {
    $value = trim((string)$value);
    if ($value !== '' && preg_match('#^(https?://|/(?!/))[^\s"\'()<>\\\\;]+$#i', $value)) {
        return $value;
    }
    return '';
}

function gcrCssStringUrl($value) {
    $url = gcrSafeUrl($value);
    if ($url === '') {
        return 'none';
    }
    $escaped = str_replace(
        array('\\', "'", "\n", "\r", "\f", '<', '>'),
        array('\\\\', "\\'", '', '', '', '\\3c ', '\\3e '),
        $url
    );
    return "url('" . $escaped . "')";
}

/**
 * Keep the text formatting that REDCap's rich text editor writes (colors, sizes, alignment), and nothing that loads or positions content.
 */
function gcrSafeStyle($style) {
    $allowed = array(
        'color', 'background-color', 'font-size', 'font-weight', 'font-style', 'font-family', 'text-align', 'text-decoration',
        'line-height', 'width', 'height', 'max-width', 'margin', 'margin-left', 'margin-right', 'margin-top', 'margin-bottom',
        'padding', 'padding-left', 'border', 'border-collapse', 'border-width', 'border-style', 'border-color', 'vertical-align'
    );
    $safe = array();
    foreach (explode(';', (string)$style) as $rule) {
        $parts = array_map('trim', explode(':', $rule, 2));
        if (count($parts) === 2 && in_array(strtolower($parts[0]), $allowed, true)
            && preg_match('/^(?:[a-z0-9#%.,\s\'"!-]|rgba?\([0-9.,%\s]+\)|hsla?\([0-9.,%\s]+\))+$/iD', $parts[1])) {
            $safe[] = strtolower($parts[0]) . ': ' . $parts[1];
        }
    }
    return implode('; ', $safe);
}

function gcrReplacePipedValuesEscaped($template, $recordId, $eventId) {
    return preg_replace_callback(
        // fields ([name], [name:value], [box(1)]) and Smart Variables ([record-name], [survey-link:form]), alone or in pairs
        '/(?:\[[a-zA-Z0-9_-]+(?:\([a-zA-Z0-9_-]+\))?(?::[^\[\]]+)?\])+/',
        function ($matches) use ($recordId, $eventId) {
            $val = Piping::replaceVariablesInLabel($matches[0], $recordId, $eventId, array(), false, null, false, false);
            // A link variable gives a complete <a> tag; the text goes through gcrSanitizeRichText() afterwards.
            return preg_match('/\[[a-z-]+-link(?::|\])/', $matches[0]) ? $val : gcrEsc($val);
        },
        (string)$template
    );
}

function gcrSanitizeRichText($html) {
    $html = (string)$html;
    if (trim($html) === '') {
        return '';
    }
    $allowedTags = array(
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'a',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'hr', 'img'
    );
    $dropContentTags = array('script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'textarea', 'title');
    $allowedAttrs = array(
        'a' => array('href', 'title', 'target', 'rel'),
        'img' => array('src', 'alt', 'width', 'height'),
        'td' => array('colspan', 'rowspan'),
        'th' => array('colspan', 'rowspan'),
    );

    $doc = new \DOMDocument('1.0', 'UTF-8');
    $prevUseErrors = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="gcr-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    $xpath = new \DOMXPath($doc);
    $nodes = $xpath->query('//*[@id="gcr-root"]');
    $root = ($nodes && $nodes->length > 0) ? $nodes->item(0) : null;
    if (!$root) {
        return gcrEsc($html);
    }

    $sanitizeNode = function (\DOMNode $node) use (&$sanitizeNode, $root, $allowedTags, $dropContentTags, $allowedAttrs) {
        if ($node->nodeType === XML_ELEMENT_NODE) {
            $tag = strtolower($node->nodeName);
            if (!$node->isSameNode($root)) {
                if (in_array($tag, $dropContentTags, true)) {
                    $node->parentNode->removeChild($node);
                    return;
                }
                if (!in_array($tag, $allowedTags, true)) {
                    // Unwrap disallowed tag: keep sanitized children.
                    while ($node->firstChild) {
                        $child = $node->firstChild;
                        $node->parentNode->insertBefore($child, $node);
                        $sanitizeNode($child);
                    }
                    $node->parentNode->removeChild($node);
                    return;
                }
                // Strip disallowed attributes.
                $attrsToRemove = array();
                foreach ($node->attributes as $attr) {
                    $attrName = strtolower($attr->nodeName);
                    if ($attrName !== 'style' && !in_array($attrName, $allowedAttrs[$tag] ?? array(), true)) {
                        $attrsToRemove[] = $attr->nodeName;
                    }
                }
                foreach ($attrsToRemove as $attrName) {
                    $node->removeAttribute($attrName);
                }
                if ($node->hasAttribute('style')) {
                    $style = gcrSafeStyle($node->getAttribute('style'));
                    $style === '' ? $node->removeAttribute('style') : $node->setAttribute('style', $style);
                }
                if ($tag === 'img' && gcrSafeUrl($node->getAttribute('src')) === '') {
                    $node->parentNode->removeChild($node);
                    return;
                }
                if ($tag === 'a') {
                    if ($node->hasAttribute('href')) {
                        $href = trim($node->getAttribute('href'));
                        if (!preg_match('#^(https?://|/(?!/)|mailto:)[^\s"\'()<>\\\\;]+$#i', $href)) {
                            $node->removeAttribute('href');
                        }
                    }
                    if ($node->hasAttribute('target')) {
                        if ($node->getAttribute('target') === '_blank') {
                            $node->setAttribute('rel', 'noopener noreferrer');
                        } else {
                            $node->removeAttribute('target');
                        }
                    }
                }
            }
        } elseif ($node->nodeType === XML_COMMENT_NODE) {
            $node->parentNode->removeChild($node);
            return;
        }

        // Recurse over a static snapshot of children because nodes may be removed/unwrapped.
        $children = array();
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            $sanitizeNode($child);
        }
    };

    $sanitizeNode($root);
    $output = '';
    foreach ($root->childNodes as $child) {
        $output .= $doc->saveHTML($child);
    }
    return $output;
}

function gcrResolveEmailEventId($proj, $emailField, $fkEventId) {
    if (empty($emailField) || empty($proj) || empty($proj->metadata[$emailField]['form_name'])) {
        return null;
    }
    $emailForm = $proj->metadata[$emailField]['form_name'];
    $eventsToCheck = array();
    if (!empty($proj->numArms) && $proj->numArms > 1 && !empty($proj->events)) {
        foreach ($proj->events as $arm => $info) {
            $eventsInArm = array_keys($info['events'] ?? array());
            if (in_array($fkEventId, $eventsInArm)) {
                $eventsToCheck = $eventsInArm;
                break;
            }
        }
    } elseif (!empty($proj->eventsForms)) {
        $eventsToCheck = array_keys($proj->eventsForms);
    }
    foreach ($eventsToCheck as $eventId) {
        $formList = $proj->eventsForms[$eventId] ?? array();
        if (in_array($emailForm, $formList, true)) {
            return $eventId;
        }
    }
    return null;
}

function gcrGetActionToken($pid, $gcToken, $action) {
    if (empty($_SESSION['gcr_action_csrf']) || !is_string($_SESSION['gcr_action_csrf'])) {
        $_SESSION['gcr_action_csrf'] = bin2hex(random_bytes(32));
    }
    return hash_hmac('sha256', ((int)$pid) . '|' . ((string)$gcToken) . '|' . ((string)$action), $_SESSION['gcr_action_csrf']);
}

function gcrVerifyActionToken($pid, $gcToken, $action, $provided) {
    if (empty($_SESSION['gcr_action_csrf']) || !is_string($_SESSION['gcr_action_csrf']) || !is_string($provided) || $provided === '') {
        return false;
    }
    $expected = hash_hmac('sha256', ((int)$pid) . '|' . ((string)$gcToken) . '|' . ((string)$action), $_SESSION['gcr_action_csrf']);
    return hash_equals($expected, $provided);
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isPost = ($requestMethod === 'POST');
$rawToken = $isPost ? ($_POST['reward_token'] ?? $_GET['reward_token'] ?? null) : ($_GET['reward_token'] ?? null);
$gcToken = (is_string($rawToken) && preg_match('/^[a-zA-Z0-9]{1,64}$/D', $rawToken)) ? $rawToken : null;
$rawPid = $isPost ? ($_POST['pid'] ?? $_GET['pid'] ?? null) : ($_GET['pid'] ?? null);
$pid = (is_string($rawPid) || is_int($rawPid)) && ctype_digit((string)$rawPid) && (int)$rawPid > 0 ? (int)$rawPid : null;
$action = ($isPost && isset($_POST['action']) && is_string($_POST['action'])) ? $_POST['action'] : null;
$csrfToken = ($isPost && isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) ? $_POST['csrf_token'] : '';
$claimed = "Claimed";

$module->emDebug("DisplayReward request pid: " . ($pid ?? 'null') . ", method: " . $requestMethod . ", action: " . ($action ?? 'view'));

/*
 * This page is called from a link sent to the gift card recipients in email. The status in the gift card library
 * designated this reward as reserved until the recipient explicitly clicks "Claim Reward" (POST + CSRF token).
 * The gift card library project record status is then changed from Reserved to Claimed and a timestamp is saved.
 *
 * The information needed to redeem a gift card is displayed to the recipient and can be re-emailed (POST + CSRF +
 * throttled) strictly to the email address stored on the project record.
 */

$gcConfig = array();
$gclRecordId = '';
$gclRecord = array();
$gclPid = '';
$gclEventId = '';
$ccEmailAddr = '';
$projRecordId = '';
$rewardEmailAddr = '';
$setupComplete = false;
$dont_send_email = 0;
$logo = '';
$headerFooterColor = '';
$backgroundImage = '';
$tableButton = '';
$isClaimed = false;
$claimError = '';

function loadDisplayStyling($pid) {
    global $module, $gcConfig, $dont_send_email, $logo, $headerFooterColor, $tableButton, $backgroundImage;

    $DEFAULTHEADERCOLOR = '#FFFFFF';
    $DEFAULTTABLECOLOR = '#DAD7CB';

    $dont_send_email = !empty($gcConfig['dont-send-email']) ? 1 : 0;
    $hf_color = $module->getProjectSetting('gcr-display-header-footer-color', $pid);
    $tbl_color = $module->getProjectSetting('gcr-display-table-color', $pid);
    $headerFooterColor = gcrSafeCssColor($hf_color, $DEFAULTHEADERCOLOR);
    $tableButton = gcrSafeCssColor($tbl_color, $DEFAULTTABLECOLOR);
    $logo = gcrSafeUrl($module->getProjectSetting('gcr-display-logo', $pid));
    $backgroundImage = gcrSafeUrl($module->getProjectSetting('gcr-display-background-image', $pid));
}

if ($action === "sendEmail") {

    if (!$isPost || empty($pid) || empty($gcToken) || !gcrVerifyActionToken($pid, $gcToken, 'sendEmail', $csrfToken)) {
        http_response_code(403);
        print '0';
        return;
    }

    $tokenHash = hash('sha256', $gcToken);
    if ($module->throttle("message = ? AND token_hash = ?", array('gcr_send_email', $tokenHash), 300, 3)) {
        http_response_code(429);
        print 'throttled';
        return;
    }

    $status = sendRewardEmail($pid, $gcToken);
    if (!$status) {
        $module->emError("Error encountered when trying to send reward email for request pid $pid.");
        \REDCap::logEvent("Error encountered when trying to send reward email for request pid $pid.");
    }

    print $status ? '1' : '0';
    return;

} elseif ($action === "claim") {

    if (!$isPost || empty($pid) || empty($gcToken) || !gcrVerifyActionToken($pid, $gcToken, 'claim', $csrfToken)) {
        http_response_code(403);
        $claimError = 'Invalid or expired claim request. Please reload the page and try again.';
        if (!empty($pid) && !empty($gcToken)) {
            // Load record without mutating status so retry Claim form renders a valid CSRF token.
            findGiftCardData($pid, $gcToken);
        }
    } else {
        $status = displayGCAndUpdateProjects($pid, $gcToken);
        if (!$status) {
            $module->emError("Error encountered when processing reward claim for request pid $pid.");
            \REDCap::logEvent("Error encountered when processing reward claim for request pid $pid.");
            $claimError = 'Problem claiming your reward. Please contact your Project Administrators.';
        } else {
            $isClaimed = true;
        }
    }
    loadDisplayStyling($pid);

} else {

    // GET view: look up record without mutating status (protects against email link scanners and CSRF).
    if (!empty($pid) && !empty($gcToken)) {
        findGiftCardData($pid, $gcToken);
        if ($setupComplete === true && isset($gclRecord[$gclRecordId][$gclEventId]['status']) && (int)$gclRecord[$gclRecordId][$gclEventId]['status'] === 3) {
            $isClaimed = true;
        }
    } else {
        $module->emError("Invalid or missing reward parameters for pid " . ($pid ?? 'null') . ".");
    }
    loadDisplayStyling($pid);
}


/**
 * @return string - message with reward values for recipient
 */
function giftCardDisplay() {
    global $setupComplete, $pid, $gcToken;

    $rewardInfo = null;

    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
    }

    if ($setupComplete === true) {
        $rewardInfo = getGiftCardSummary();
    } else {
        $rewardInfo = null;
    }

    return $rewardInfo;
}

/**
 * @return string - subject value set in project setup with all piping converted to record values
 */
function getGiftCardSubject($escapeHtml = true) {
    global $subject, $setupComplete, $pid, $gcToken, $gcConfig, $projRecordId, $projEventId;

    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
    }

    if ($setupComplete === true) {
        if (empty($gcConfig) || empty($gcConfig['reward-email-subject'])) {
            $rawSubject = "Here is your reward";
            $subject = $escapeHtml ? "<h4>" . gcrEsc($rawSubject) . "</h4>" : $rawSubject;
        } else {
            $emailSubject = $gcConfig['reward-email-subject'];
            $piped = Piping::replaceVariablesInLabel($emailSubject, $projRecordId, $projEventId, array(), false, null, false, false);
            $subject = $escapeHtml ? gcrEsc($piped) : (string)$piped;
        }
    } else {
        $rawSubject = "Problem locating your reward. Please contact your Project Administrators";
        $subject = $escapeHtml ? "<h4>" . gcrEsc($rawSubject) . "</h4>" : $rawSubject;
    }

    return $subject;
}


/**
 * @return string - header value set in project setup with all piping converted to record values
 */
function getGiftCardHeader() {
    global $rewardHeader, $setupComplete, $pid, $gcToken, $gcConfig, $projRecordId, $projEventId;

    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
    }

    if ($setupComplete === true) {
        if (empty($gcConfig) || empty($gcConfig['reward-email-header'])) {
            $rewardHeader = gcrEsc("Thank you for participating!");
        } else {
            $header = $gcConfig['reward-email-header'];
            $piped = gcrReplacePipedValuesEscaped($header, $projRecordId, $projEventId);
            $rewardHeader = gcrSanitizeRichText($piped);
        }
    } else {
        $rewardHeader = null;
    }
    return $rewardHeader;
}

/**
 * @return string|null
 */
function getEmailAddress() {
    global $setupComplete, $pid, $gcToken, $rewardEmailAddr;

    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
    }

    if ($setupComplete === false) {
        return null;
    } else {
        return $rewardEmailAddr;
    }
}

/**
 * This function will put together the message of the reward to be sent in email and displayed on the webpage.
 *
 * @return string - reward message
 */
function getGiftCardSummary() {

    global $module, $gclRecord, $gclRecordId, $gclEventId;

    if (empty($gclRecord)) {
        return "Empty token - cannot process reward";
    }

    $record = $gclRecord[$gclRecordId][$gclEventId];

    $rewardName = gcrEsc($record['reward_name'] ?? '');
    $reward = gcrEsc($record["egift_number"] ?? '');
    $code = gcrEsc($record['challenge_code'] ?? '');
    $brand = gcrEsc($record['brand'] ?? '');
    $amount = gcrEsc($record['amount'] ?? '');
    $module->emDebug("Preparing gift card summary for amount: " . $amount);

    $message = $module->tt("gift_card", $amount, $brand, $rewardName) . "<br><br>";
    $message .= $module->tt("redeem_code", $reward) . "<br>";
    if ($code !== '') {
        $message .= $module->tt("challenge_code", $code) . "<br>";
    }
    return $message;
}

/**
 * Updates the gift card library and gift card project to mark the reward as claimed.
 *
 * @param $pid
 * @param $gcToken
 * @return bool - true if successful, otherwise false
 */
function displayGCAndUpdateProjects($pid, $gcToken) {
    global $module, $setupComplete, $gcConfig, $gclEventId, $gclPid, $gclRecordId,
           $projRecordId, $claimed;

    $status = true;
    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
        if ($setupComplete === false) {
            return false;
        }
    }

    // Save, in the gift card library, the fact that we have shown them their reward
    $saveData['status'] = 3;  // GC Claimed
    $saveData['claimed_ts'] = date("Y-m-d H:i:s");
    $saveReward[$gclRecordId][$gclEventId] = $saveData;
    $returnStatus = REDCap::saveData($gclPid, 'array', $saveReward);
    if (empty($returnStatus['ids']) || !empty($returnStatus['errors'])) {
        $module->emError("Problem saving Gift Card library status for record $gclRecordId in project $gclPid and status $claimed");
        \REDCap::logEvent("Problem saving Gift Card library status for record $gclRecordId in project $gclPid and status $claimed");
        $status = false;
    } else {
        $module->emDebug("Successfully updated gift card library pid $gclPid record $gclRecordId with status $claimed");
    }

    loadDisplayStyling($pid);

    // Update the project record to tell them they have viewed their reward
    $projEventId = $gcConfig['reward-fk-event-id'];
    $projStatusField = $gcConfig['reward-status'];
    $projData[$projRecordId][$projEventId][$projStatusField] = $claimed;
    $returnStatus = REDCap::saveData($pid, 'array', $projData);
    if (empty($returnStatus['ids']) || !empty($returnStatus['errors'])) {
        $module->emError("Problem saving Gift Card project status for record $projRecordId in project $pid and status $claimed");
        \REDCap::logEvent("Problem saving Gift Card project status for record $projRecordId in project $pid and status $claimed");
        $status = false;
    } else {
        $module->emDebug("Successfully update gift card project pid $pid record $projRecordId with status $claimed");
    }

    return $status;
}


/**
 * Sets up processing of the reward token.
 *
 * @param $pid
 * @param $gcToken
 */
function findGiftCardData($pid, $gcToken) {

    global $module, $gcConfig, $gclRecord, $setupComplete, $gclPid, $gclEventId, $gclRecordId, $projRecordId, $ccEmailAddr, $rewardEmailAddr;

    $setupComplete = true;

    if (empty($pid) || empty($module->getProjectSetting('gcr-pid', $pid)) || !is_string($gcToken) || !preg_match('/^[a-zA-Z0-9]{1,64}$/D', $gcToken)) {
        $module->emError("ERROR: Empty or invalid gift card token or project ID.");
        \REDCap::logEvent("ERROR: Empty or invalid gift card token or project ID.");
        $setupComplete = false;
    } else {

        $gclPid = $module->getProjectSetting('gcr-pid', $pid);
        $gclEventId = $module->getProjectSetting('gcr-event-id', $pid);
        $ccEmailAddr = $module->getProjectSetting('cc-email', $pid);

        $gclRecord = findGiftCardLibraryRecord($pid, $gclPid, $gcToken);
        if (empty($gclRecord)) {
            $module->emError("Gift card token was not found in GC Library project $gclPid");
            \REDCap::logEvent("Gift card token was not found in GC Library project $gclPid");
            $setupComplete = false;
        } else {

            $rewardName = $gclRecord[$gclRecordId][$gclEventId]['reward_name'];
            $projRecordId = $gclRecord[$gclRecordId][$gclEventId]['reward_record'];
            $module->emDebug("Found reward record for reward name: " . $rewardName . ", project record id: " . $projRecordId);
            $gcConfig = getGiftCardConfig($rewardName, $pid);
            if (empty($gcConfig)) {
                $module->emError("Cannot find Gift Card Configuration titled " . json_encode($rewardName));
                \REDCap::logEvent("Cannot find Gift Card Configuration titled " . json_encode($rewardName));
                $setupComplete = false;
            } else {
                $rewardEmailAddr = getProjectEmail($pid, $projRecordId);
            }
        }
    }
}


/**
 * Uses the validated token to find the gift card record associated with the reward.
 *
 * @param $pid
 * @param $gcrPid
 * @param $gcToken
 * @return array - gift card library record
 */
function findGiftCardLibraryRecord($pid, $gcrPid, $gcToken) {

    global $module, $gclRecordId, $gclEventId;

    if (!is_string($gcToken) || !preg_match('/^[a-zA-Z0-9]{1,64}$/D', $gcToken) || !ctype_digit((string)$pid) || (int)$pid <= 0) {
        $module->emError("Rejected invalid reward token or pid format.");
        return array();
    }

    $filter = "[reward_hash]='" . $gcToken . "' and [reward_pid]='" . (int)$pid . "'";
    $gclData = REDCap::getData($gcrPid, 'array', null, null, $gclEventId, null, null, null, null, $filter);

    // The filter only narrows the search. Use a card only when its own token and project are exactly the requested ones.
    foreach ($gclData ?: array() as $recordId => $events) {
        $eventId = empty($gclEventId) ? array_keys($events)[0] : $gclEventId;
        $card = $events[$eventId] ?? array();
        if (hash_equals((string)($card['reward_hash'] ?? ''), $gcToken) && (int)($card['reward_pid'] ?? 0) === (int)$pid) {
            $gclRecordId = $recordId;
            $gclEventId = $eventId;
            return array($recordId => $events);
        }
    }

    $module->emError("Could not find matching gift card record in project $gcrPid");
    \REDCap::logEvent("Could not find matching gift card record in project $gcrPid");

    return array();
}


/**
 * @param $template
 * @return string
 */
function getOverrideGiftCard($template) {
    global $gclRecord, $gclRecordId, $gclEventId;
    $record = $gclRecord[$gclRecordId][$gclEventId];

    $s = [
        '{{HEADER}}' => getGiftCardHeader(),
        '{{SUBJECT}}' => getGiftCardSubject(),
        '{{REWARD_NAME}}' => gcrEsc($record['reward_name'] ?? ''),
        '{{REWARD_CODE}}' => gcrEsc($record['egift_number'] ?? ''),
        '{{CHALLENGE_CODE}}' => gcrEsc($record['challenge_code'] ?? ''),
        '{{BRAND}}' => gcrEsc($record['brand'] ?? ''),
        '{{AMOUNT}}' => gcrEsc($record['amount'] ?? '')
    ];
    return str_replace(array_keys($s), array_values($s), (string)$template);
}


/**
 * Uses the gift card reward name to find the configuration associated with this reward.
 *
 * @param $rewardName
 * @param $pid
 * @return array|null - gift card configuration
 */
function getGiftCardConfig($rewardName, $pid = null) {

    global $module;

    $instances = $module->getSubSettings('rewards', $pid);
    $gcInstance = null;
    foreach ($instances as $instanceNum => $instanceInfo) {
        $title = $instanceInfo["reward-title"];
        if ($rewardName == $title) {
            $gcInstance = $instanceInfo;
            break;
        }
    }

    return $gcInstance;
}


/**
 * Retrieves the gift card project record email based on the record number
 * saved in the gift card library project.
 *
 * @param $pid
 * @param $record_id
 * @return string|null
 */
function getProjectEmail($pid, $record_id) {

    global $module, $gcConfig, $Proj;

    $fieldWithEmail = $gcConfig['reward-email'] ?? null;
    $fkEventId = $gcConfig['reward-fk-event-id'] ?? null;
    $proj = (!empty($Proj) && isset($Proj->project_id) && (int)$Proj->project_id === (int)$pid) ? $Proj : new Project($pid);
    $email_eventID = gcrResolveEmailEventId($proj, $fieldWithEmail, $fkEventId);

    if (empty($email_eventID)) {
        $module->emError("Cannot find the event ID where the Email address resides: " . $fieldWithEmail);
        \REDCap::logEvent("Cannot find the event ID where the Email address resides: " . $fieldWithEmail);
        return null;
    } else {
        $emailData = REDCap::getData($pid, 'array', array($record_id), array($fieldWithEmail), array($email_eventID));
        $rewardEmailAddr = $emailData[$record_id][$email_eventID][$fieldWithEmail] ?? null;
        return $rewardEmailAddr;
    }
}


/**
 * @return string
 */
function setToken() {
    global $gcToken;

    return gcrEsc($gcToken);
}

/**
 * Resends the reward email strictly to the email address stored on the project record.
 * Never accepts or saves an arbitrary user-supplied email address.
 *
 * @return bool
 */
function sendRewardEmail($pid, $gcToken) {

    global $module, $setupComplete, $gcConfig, $ccEmailAddr, $rewardEmailAddr;

    if ($setupComplete === false) {
        findGiftCardData($pid, $gcToken);
    }

    if ($setupComplete === false) {
        $module->emError("Cannot send reward email for pid $pid because token lookup failed.");
        \REDCap::logEvent("Cannot send reward email for pid $pid because token lookup failed.");
        return false;
    }

    $storedEmail = filter_var($rewardEmailAddr, FILTER_VALIDATE_EMAIL);
    if (!$storedEmail) {
        $module->emError("Cannot send reward email for pid $pid because no valid stored email address exists on record.");
        return false;
    }

    $fromEmail = $gcConfig["reward-email-from"];
    $ccRewardEmail = $gcConfig["cc-reward-email"];
    $ccRewardEmailAddr = ($ccRewardEmail == 'true') ? $ccEmailAddr : null;

    $subject = getGiftCardSubject(false);
    $body = getGiftCardHeader() . "<br>" . giftCardDisplay();

    if (!empty($gcConfig['reward-display-override'])) {
        $override_template = $gcConfig['reward-display-override-template'];
        $body = getGiftCardHeader() . "<br>" . getOverrideGiftCard($override_template);
    }

    $module->log('gcr_send_email', array('token_hash' => hash('sha256', $gcToken)));
    $status = REDCap::email($storedEmail, $fromEmail, $subject, $body, $ccRewardEmailAddr);
    if ($status) {
        saveRewardEmailAddress($storedEmail);
    }
    $module->emDebug("Rewards email send attempt for pid $pid completed with status: " . ($status ? 'true' : 'false'));

    return $status;
}

/**
 * Keep the address the codes went to in the library, when it has the optional field reward_email_addr.
 */
function saveRewardEmailAddress($emailAddress) {
    global $module, $gclPid, $gclEventId, $gclRecordId;

    try {
        $library = new Project($gclPid, true);
        if (empty($library->metadata['reward_email_addr'])) {
            return;
        }
        $eventId = empty($gclEventId) ? array_keys($library->eventInfo)[0] : $gclEventId;
        $data = array($gclRecordId => array($eventId => array('reward_email_addr' => $emailAddress)));
        $result = REDCap::saveData($gclPid, 'array', $data);
        if (empty($result['ids']) || !empty($result['errors'])) {
            throw new Exception(json_encode($result['errors'] ?? array()));
        }
    } catch (\Throwable $ex) {
        $module->emError("Could not save reward_email_addr for record $gclRecordId in project $gclPid: " . $ex->getMessage());
        \REDCap::logEvent("Could not save the email address the reward was sent to", "Gift Card Library project $gclPid, record $gclRecordId");
    }
}

$claimCsrfToken = ($setupComplete && !empty($pid) && !empty($gcToken)) ? gcrGetActionToken($pid, $gcToken, 'claim') : '';
$sendEmailCsrfToken = ($setupComplete && !empty($pid) && !empty($gcToken)) ? gcrGetActionToken($pid, $gcToken, 'sendEmail') : '';
$cssBg = gcrCssStringUrl($backgroundImage);
?>

<!DOCTYPE html>
<html lang="en">
    <head>
        <title>Gift Card Reward Display</title>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=yes">
        <link rel="stylesheet" href="<?php echo gcrEsc($module->getUrl("./css/DisplayReward.css", true, true)); ?>" />
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
        <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

        <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
        <style>
            html {background-color: <?php echo gcrEsc($headerFooterColor); ?>}
            .logo {background-color: <?php echo gcrEsc($headerFooterColor); ?>}
            body {background-image: <?php echo $cssBg; ?>}
            .p-2 {background-color: <?php echo gcrEsc($tableButton); ?>}
            .header{background-color: blue}
        </style>
    </head>
    <body>
        <?php if ($logo !== '') : ?>
        <div class="logo">
            <img id='logo' src="<?php echo gcrEsc($logo); ?>" alt="Logo">
        </div>
        <?php endif; ?>

        <div class="container">

            <div class="row mt-5">
                <div class="d-none d-md-block col-md-3">
                </div>

                <div class="col-12 col-md-6 pt-5">

                    <div class="border border-2">
                    <div class="col-12 text-light bg-dark p-3">
                        <?php echo getGiftCardSubject(); ?>
                    </div>
                    <?php if ($claimError !== '') : ?>
                    <div class="col-12 p-2 alert alert-danger mb-0">
                        <?php echo gcrEsc($claimError); ?>
                    </div>
                    <?php endif; ?>
                    <div class="col-12 p-2 border">
                        <?php echo getGiftCardHeader(); ?>
                    </div>
                    <div class="col-12 p-2">
                        <?php
                            global $gcConfig;
                            if ($setupComplete && $isClaimed) {
                                if (!empty($gcConfig['reward-display-override'])) {
                                    echo getOverrideGiftCard($gcConfig['reward-display-override-template']);
                                } else {
                                    echo giftCardDisplay();
                                }
                            } elseif ($setupComplete && !$isClaimed) {
                        ?>
                        <form method="post" style="margin: 10px 0;">
                            <input type="hidden" name="action" value="claim">
                            <input type="hidden" name="pid" value="<?php echo gcrEsc($pid); ?>">
                            <input type="hidden" name="reward_token" value="<?php echo setToken(); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo gcrEsc($claimCsrfToken); ?>">
                            <input type="hidden" name="redcap_csrf_token" value="<?php echo gcrEsc($module->getCSRFToken()); ?>">
                            <p><?php echo gcrEsc($module->tt("claim_prompt")); ?></p>
                            <button type="submit" class="btn btn-primary" style="padding: 10px 18px; min-height: 44px;"><?php echo gcrEsc($module->tt("claim_button")); ?></button>
                        </form>
                        <?php
                            }
                        ?>
                    </div>

                    <?php if ($setupComplete && $isClaimed && !$dont_send_email) : ?>
                    <div class="col-12 p-2 border">
                        <form style="margin-top: 10px; font-size: small;" onsubmit="return false;">
                            <input id="pid" type="hidden" value="<?php echo gcrEsc($pid); ?>">
                            <input id="token" type="hidden" value="<?php echo setToken(); ?>">
                            <input id="sendEmailCsrf" type="hidden" value="<?php echo gcrEsc($sendEmailCsrfToken); ?>">

                            <div><?php echo $module->tt("send_codes_in_email", "Send"); ?></div>
                            <label for="emailAddress"><b><?php echo $module->tt("email_addr"); ?></b></label>
                            <input id="emailAddress" type="email" autocomplete="email" readonly
                                   style="width: 100%; max-width: 250px; margin: 10px 0; box-sizing: border-box;"
                                   value="<?php echo gcrEsc(getEmailAddress()); ?>">
                            <input id="button" type="button" style="padding: 10px 18px; min-height: 44px;"
                                   value="<?php echo gcrEsc($module->tt("email_send_button")); ?>" onclick="sendReward()"><br>

                            <div id="sent" style="display:none;color:red">
                                ***   An email has been sent   ***
                            </div>
                            <div id="notsent" style="display:none;color:red">
                                ***   Email was not sent, please try again.  ***
                            </div>
                            <div id="throttled" style="display:none;color:red">
                                ***   Too many requests. Please wait a few minutes and try again.  ***
                            </div>
                        </form>
                    </div>
                    <?php endif; ?>
                    </div>
                </div>   <!-- end column  -->

                <div class="d-none d-md-block col-md-3">
                </div>

            </div>   <!-- end row -->
        </div>  <!-- end container -->
        <div class="loader"><!-- Place at bottom of page --></div>
    </body>
</html>


<script>

    function sendReward() {
        document.getElementById("sent").style.display = "none";
        document.getElementById("notsent").style.display = "none";
        document.getElementById("throttled").style.display = "none";

        var pid = document.getElementById("pid").value;
        var token = document.getElementById("token").value;
        var csrfToken = document.getElementById("sendEmailCsrf").value;

        GiftcardReward.send_email(pid, token, csrfToken);
    }

    var GiftcardReward = GiftcardReward || {};

    GiftcardReward.send_email = function(pid, token, csrfToken) {
        var $body = $("body");
        $.ajax({
            type: "POST",
            datatype: "html",
            data: {
                "action"        : "sendEmail",
                "pid"           : pid,
                "reward_token"  : token,
                "csrf_token"    : csrfToken,
                "redcap_csrf_token" : <?php echo json_encode($module->getCSRFToken()); ?>
            },
            success:function(status) {
                if (status === '1') {
                    document.getElementById("sent").style.display = "inline";
                } else {
                    document.getElementById("notsent").style.display = "inline";
                }
            },
            beforeSend:function () {
                $body.addClass("loading");
            }
        }).done(function () {
            $body.removeClass("loading");
        }).fail(function (jqXHR) {
            $body.removeClass("loading");
            if (jqXHR && jqXHR.status === 429) {
                document.getElementById("throttled").style.display = "inline";
            } else {
                document.getElementById("notsent").style.display = "inline";
            }
        });
    };


</script>
