<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Page to revoke and disable an email code.
 *
 * @package     factor_email
 * @author      Peter Burnett <peterburnett@catalyst-au.net>
 * @copyright   Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
// Ignore coding standards for login check, this page does not require login.
// @codingStandardsIgnoreStart
require_once(__DIR__ . '/../../../../../config.php');
require_once($CFG->dirroot . '/user/lib.php');
$instanceid = required_param('instance', PARAM_INT);
$pass = optional_param('pass', '0', PARAM_INT);
$secret = required_param('secret', PARAM_INT);
// @codingStandardsIgnoreEnd

$context = context_system::instance();
$PAGE->set_context($context);
$url = new moodle_url('/admin/tool/mfa/factor/email/email.php',
    ['instance' => $instanceid, 'pass' => $pass, 'secret' => $secret]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('secure');
$PAGE->set_title(get_string('unauthemail', 'factor_email'));
$PAGE->set_cacheable(false);
$instance = $DB->get_record('tool_mfa', ['id' => $instanceid]);
$factor = \tool_mfa\plugininfo\factor::get_factor('email');

// Codes are only valid for the configured duration, matching the check made on the sign-in page.
$expired = empty($instance) || ((int)$instance->timecreated + (int)get_config('factor_email', 'duration')) <= time();

// Only a pending, unrevoked email code may be used on this page. The base email record has no secret,
// and records belonging to other factors (e.g. SMS codes) must never be accepted here.
$ispendingcode = !empty($instance) &&
    $instance->factor === 'email' &&
    empty($instance->revoked) &&
    !empty($instance->secret);

// If pass is set, require login to force $SESSION and user, and pass for that session.
if (!empty($instance) && $pass != 0 && $secret != 0) {
    require_login();
    if ((int)$instance->userid !== (int)$USER->id) {
        throw new moodle_exception('error:parameters', 'factor_email');
    }
    // Load the lock state from the DB, rather than relying on what is already in this session,
    // so a fresh session cannot be used to get past the lockout.
    $factor->load_locked_state();
    if ($factor->get_state() === \tool_mfa\plugininfo\factor::STATE_LOCKED) {
        // Redirect through to auth, this will bounce them to the next factor.
        redirect(new moodle_url('/admin/tool/mfa/auth.php'));
    }
    // Only pending email codes may be used, and an expired code can no longer be used to pass;
    // a new one must be requested from the sign-in page.
    if (!$ispendingcode || $expired) {
        throw new moodle_exception('error:parameters', 'factor_email');
    }
    // Check the code with the same measures on the page entry.
    if (!hash_equals((string)$instance->secret, (string)$secret)) {
        \tool_mfa\manager::sleep_timer();
        $factor->increment_lock_counter();
        throw new moodle_exception('error:parameters', 'factor_email');
    }
    $factor = \tool_mfa\plugininfo\factor::get_factor('email');
    $factor->set_state(\tool_mfa\plugininfo\factor::STATE_PASS);
    // If wantsurl is already set in session, go to it.
    if (!empty($SESSION->wantsurl)) {
        redirect($SESSION->wantsurl);
    } else {
        redirect(new moodle_url('/'));
    }
}

$form = new \factor_email\form\email($url);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/'));
} else if ($fromform = $form->get_data()) {
    $validcode = false;
    // Expired codes are rejected before an attempt is counted, as there is nothing left to guess.
    if ($ispendingcode && !$expired) {
        // This page is unauthenticated, so the six-digit code must not be open to unlimited guesses.
        // Reserve an attempt against the user's email factor lock counter before comparing the code.
        // This is the same counter the sign-in path uses, so guesses made here and on the login page
        // share a single budget, and exhausting it here also locks the factor for sign-in.
        // The increment is done atomically in SQL and checked afterwards, so concurrent requests
        // cannot all slip in under the threshold.
        $DB->execute(
            "UPDATE {tool_mfa} SET lockcounter = lockcounter + 1 WHERE userid = ? AND factor = ? AND revoked = ?",
            [$instance->userid, 'email', 0]
        );
        $attempts = (int)$DB->get_field_sql(
            "SELECT MAX(lockcounter) FROM {tool_mfa} WHERE userid = ? AND factor = ?",
            [$instance->userid, 'email']
        );
        $lockthreshold = (int)get_config('tool_mfa', 'lockout');
        if ($lockthreshold <= 0) {
            $lockthreshold = 10;
        }

        // Once the threshold is reached, refuse even a correct code; otherwise the brute force could continue.
        // The factor is locked at this point, so the code can no longer be used to sign in either.
        if ($attempts <= $lockthreshold && hash_equals((string)$instance->secret, (string)$secret)) {
            $validcode = true;
        }
    }

    $user = null;
    if ($validcode) {
        // Make sure the user still exists before changing anything, so the revocation is not left half done.
        $user = $DB->get_record('user', ['id' => $instance->userid, 'deleted' => 0]);
    }

    if (empty($user)) {
        $message = get_string('error:badcode', 'factor_email');
    } else {
        // Stop attacker from using email factor at all, by revoking all email until admin fixes.
        $DB->set_field('tool_mfa', 'revoked', 1, ['userid' => $user->id, 'factor' => 'email']);

        // Remotely logout all sessions for user.
        \core\session\manager::kill_user_sessions($instance->userid);

        // Log event.
        $ip = $instance->createdfromip;
        $useragent = $instance->label;
        $event = \factor_email\event\unauth_email::unauth_email_event($user, $ip, $useragent);
        $event->trigger();

        // Suspend user account, using the core API so the expected events are triggered.
        if (get_config('factor_email', 'suspend')) {
            user_suspend_user($user->id);
        }

        $message = get_string('email:revokesuccess', 'factor_email', fullname($user));
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('unauthemail', 'factor_email'));
if (!empty($message)) {
    echo $message;
} else {
    $form->display();
}
echo $OUTPUT->footer();
