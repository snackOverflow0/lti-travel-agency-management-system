<?php
declare(strict_types=1);
namespace LTI;
/** Built-in scheduler for hosts without cron. A signed-in staff member's browser sends POST /api/scheduler/tick in the
 *  background about once a minute; this runs due jobs (automations, emails, reminders) through the same Worker::tick as cron.
 *  It never runs inside a normal page request, so it cannot slow pages down. A single conditional UPDATE ensures that only
 *  one request per minute does the work. Disable with 'web_cron' => false in config.php (for example when a cron job exists). */
final class WebCron {
    public static function tick(): array {
        $cfg = $GLOBALS['LTI_CFG'] ?? []; if (array_key_exists('web_cron', $cfg) && !$cfg['web_cron']) return ['ran' => false, 'reason' => 'disabled in config']; // a cron job runs the scheduler
        $u = Auth::require(); if (($u['role'] ?? '') === 'traveler') throw new HttpError(403, 'Staff only');
        $now = time();
        // The marker row comes from migration 013; create it if that update was never applied, otherwise the scheduler would never run.
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('webcron_last','0',UTC_TIMESTAMP())");
        $won = Db::exec("UPDATE app_settings SET setting_value=?, updated_at=UTC_TIMESTAMP() WHERE setting_key='webcron_last' AND CAST(setting_value AS UNSIGNED) < ?", [(string)$now, $now - 55]);
        if ($won !== 1) return ['ran' => false, 'reason' => 'ran less than a minute ago'];
        ignore_user_abort(true); @set_time_limit(60);
        try { return ['ran' => true, 'result' => Worker::tick('http', 25, 20)]; }
        catch (\Throwable $e) { error_log('[LTI scheduler] ' . $e->getMessage()); return ['ran' => false, 'reason' => 'error, see the server log']; }
    }
}
