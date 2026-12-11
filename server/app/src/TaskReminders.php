<?php
declare(strict_types=1);
namespace LTI;

/** Task reminders in the bell: 24 hours before a task is due, and once when it becomes overdue. Also files old automation tasks that name a staff member (e.g. "Hannah V") under that person, once. */
final class TaskReminders {
    public static function run(): array { $out = ['dueSoon' => 0, 'overdue' => 0, 'reassigned' => 0];
        if (!Db::hasTable('tasks')) return $out;
        $today = Workflow::agencyToday(); $tomorrow = (new \DateTime($today))->modify('+1 day')->format('Y-m-d');
        foreach (Db::all("SELECT id, title, due_date, assigned_to FROM tasks WHERE assigned_to IS NOT NULL AND completed_at IS NULL AND status IN ('todo','in_progress','blocked') AND due_date IN (?, ?) LIMIT 500", [$today, $tomorrow]) as $t) {
            Events::notify((int)$t['assigned_to'], 'task_due', ($t['due_date'] === $today ? 'Due today: ' : 'Due tomorrow: ') . mb_substr((string)$t['title'], 0, 200), 'task', (int)$t['id'], 'reminder', 'task-due:' . $t['id'] . ':' . $t['due_date']); $out['dueSoon']++; }
        foreach (Db::all("SELECT id, title, due_date, assigned_to FROM tasks WHERE assigned_to IS NOT NULL AND completed_at IS NULL AND status IN ('todo','in_progress','blocked') AND due_date < ? AND due_date >= ? LIMIT 500", [$today, (new \DateTime($today))->modify('-30 days')->format('Y-m-d')]) as $t) {
            Events::notify((int)$t['assigned_to'], 'task_due', 'Overdue: ' . mb_substr((string)$t['title'], 0, 200) . ' (was due ' . $t['due_date'] . ')', 'task', (int)$t['id'], 'reminder', 'task-over:' . $t['id'] . ':' . $t['due_date']); $out['overdue']++; }
        // Run again whenever the staff list changes (e.g. a "Hannah V" account is added later).
        $sig = 'named_tasks_' . substr(md5(implode(',', array_column(Db::all('SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.is_staff=1 ORDER BY u.id'), 'full_name'))), 0, 10);
        if (!Db::one("SELECT 1 FROM app_settings WHERE setting_key=?", [$sig])) {
            foreach (Db::all("SELECT id, title, description, assigned_to FROM tasks WHERE completed_at IS NULL AND status IN ('todo','in_progress','blocked') AND (source LIKE 'Automation:%' OR source LIKE 'Workflow:%') LIMIT 2000") as $t) {
                $who = Workflow::named((string)$t['title'] . ' ' . (string)$t['description']);
                if ($who && $who !== (int)$t['assigned_to']) { Db::exec('UPDATE tasks SET assigned_to=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$who, $t['id']]); $out['reassigned']++; } }
            Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP())", [$sig, (string)$out['reassigned']]); }
        return $out;
    }
}
