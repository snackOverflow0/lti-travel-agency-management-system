<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Validate, Events};
final class ContactController {
    const TYPES = ['client', 'lead', 'traveler', 'supplier_contact'];
    const LEAD = ['active', 'inactive']; // 1.11.17: lead status is Active or Inactive
    const LEAD_OLD = ['new', 'contacted', 'qualified', 'quoted', 'won', 'lost']; // still accepted on save until the owner approves the conversion
    /** 'active' once the 1.11.17 database update has added it, otherwise the old 'new' (so lead capture never fails before the update). */
    public static function leadActive(): string { static $v = null; if ($v !== null) return $v;
        try { $t = Db::one("SELECT COLUMN_TYPE t FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='contacts' AND column_name='lead_status'"); $v = !$t || strpos((string)$t['t'], "'active'") !== false ? 'active' : 'new'; } catch (\Throwable $e) { $v = 'active'; }
        return $v; }
    /** Row-level scope: contacts.view_all sees everything; others only contacts assigned to or created by them. */
    public static function scope(array $u): array {
        if (in_array('contacts.view_all', $u['permissions'], true)) return ['1=1', []];
        if (!Db::hasColumn('contacts', 'agency_managed') || !Db::hasTable('contact_collaborators')) return ['(c.assigned_to = ? OR c.created_by = ?)', [(int)$u['id'], (int)$u['id']]]; // before update 016
        return ['(c.agency_managed = 1 OR c.assigned_to = ? OR c.created_by = ? OR EXISTS (SELECT 1 FROM contact_collaborators cc WHERE cc.contact_id = c.id AND cc.user_id = ?))', [(int)$u['id'], (int)$u['id'], (int)$u['id']]];
    }
    public static function out(array $r): array {
        return ['id' => (int)$r['id'], 'portalAccount' => !empty($r['portal_user_id']), 'agencyManaged' => (int)($r['agency_managed'] ?? 1) === 1, 'firstName' => $r['first_name'], 'lastName' => $r['last_name'], 'email' => $r['email'], 'phone' => $r['phone'],
            'type' => $r['contact_type'], 'leadStatus' => $r['lead_status'], 'source' => $r['source'], 'birthday' => $r['birthday'], 'anniversary' => $r['anniversary'],
            'passportExpiry' => $r['passport_expiry'], 'passportCountry' => $r['passport_country'] ?? null, 'emergency' => !empty($r['emergency_json']) ? (json_decode((string)$r['emergency_json'], true) ?: null) : null, 'notes' => $r['notes'], 'assignedTo' => $r['assigned_to'] === null ? null : (int)$r['assigned_to'],
            'assignedName' => $r['assigned_name'] ?? null, 'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'], 'version' => (int)$r['version'],
            'title' => $r['title'] ?? null, 'middleName' => $r['middle_name'] ?? null, 'gender' => $r['gender'] ?? null, 'addressLine' => $r['address_line'] ?? null, 'city' => $r['city'] ?? null, 'state' => $r['state'] ?? null, 'postalCode' => $r['postal_code'] ?? null, 'country' => $r['country'] ?? null,
            'address' => trim(implode(', ', array_filter([$r['address_line'] ?? null, $r['city'] ?? null, trim(($r['state'] ?? '') . ' ' . ($r['postal_code'] ?? '')), $r['country'] ?? null]))) ?: null,
            'referredByContactId' => isset($r['referred_by_contact_id']) ? (int)$r['referred_by_contact_id'] ?: null : null, 'referredByUserId' => isset($r['referred_by_user_id']) ? (int)$r['referred_by_user_id'] ?: null : null];
    }
    public static function find(array $u, int $id): array {
        [$w, $p] = self::scope($u);
        $r = Db::one("SELECT c.*, a.full_name assigned_name FROM contacts c LEFT JOIN users a ON a.id=c.assigned_to WHERE c.id=? AND c.deleted_at IS NULL AND $w", array_merge([$id], $p));
        if (!$r) throw new HttpError(404, 'Contact not found');   // identical response for missing and out-of-scope records
        return $r;
    }
    /** 1.11.17: proposed Active / Inactive for every contact (dry run), or apply the approved list.
     *  Active: Won, a client, a booked guest, or anyone on a current or future trip, or with activity in the last 90 days.
     *  Inactive: Lost, or no trip ahead and no activity in the last 90 days. */
    public static function leadConversion(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $apply = !empty($d['apply']);
        $today = \LTI\Workflow::agencyToday(); $since = date('Y-m-d', strtotime($today . ' -90 days')); $rows = [];
        $tt = Db::hasTable('trip_travelers'); $em = Db::hasTable('emails'); $tk = Db::hasTable('tasks'); $bt = Db::hasTable('booking_travelers');
        foreach (Db::all('SELECT id, first_name, last_name, email, contact_type, lead_status, created_at, updated_at FROM contacts WHERE deleted_at IS NULL ORDER BY last_name, first_name, id') as $c) { $id = (int)$c['id'];
            $trip = Db::one("SELECT t.name, t.start_date, t.end_date FROM trips t WHERE t.deleted_at IS NULL AND t.status NOT IN ('Cancelled','Canceled') AND COALESCE(t.end_date, t.start_date) >= ? AND (t.primary_contact_id=?" . ($tt ? ' OR EXISTS (SELECT 1 FROM trip_travelers x WHERE x.trip_id=t.id AND x.contact_id=?)' : '') . ') ORDER BY t.start_date LIMIT 1', $tt ? [$today, $id, $id] : [$today, $id]);
            $booked = $bt && (bool)Db::one("SELECT 1 FROM booking_travelers x JOIN bookings b ON b.id=x.booking_id WHERE x.contact_id=? AND b.status<>'cancelled' AND COALESCE(b.end_date, b.travel_date) >= ? LIMIT 1", [$id, $today]);
            $act = substr((string)$c['created_at'], 0, 10) >= $since || ($em && (bool)Db::one('SELECT 1 FROM emails WHERE contact_id=? AND created_at>=? LIMIT 1', [$id, $since])) || ($tk && (bool)Db::one('SELECT 1 FROM tasks WHERE contact_id=? AND created_at>=? LIMIT 1', [$id, $since]))
                || (bool)Db::one('SELECT 1 FROM trips WHERE deleted_at IS NULL AND primary_contact_id=? AND created_at>=? LIMIT 1', [$id, $since]);
            $ls = (string)$c['lead_status'];
            if ($trip) { $new = 'active'; $why = 'Trip ahead: ' . $trip['name'] . ($trip['start_date'] ? ' (' . $trip['start_date'] . ')' : ''); }
            elseif ($booked) { $new = 'active'; $why = 'On a booking that has not ended'; }
            elseif ($ls === 'won') { $new = 'active'; $why = 'Lead status Won'; }
            elseif ($c['contact_type'] === 'client' && $ls !== 'lost') { $new = 'active'; $why = 'Contact type Client'; }
            elseif ($ls === 'lost') { $new = 'inactive'; $why = 'Lead status Lost'; }
            elseif ($act) { $new = 'active'; $why = 'Activity in the last 90 days'; }
            else { $new = 'inactive'; $why = 'No trip ahead and no activity in the last 90 days'; }
            $rows[] = ['id' => $id, 'name' => trim($c['first_name'] . ' ' . $c['last_name']), 'email' => $c['email'], 'type' => $c['contact_type'], 'from' => $ls ?: null, 'to' => $new, 'why' => $why]; }
        $done = 0; if ($apply) { $only = isset($d['ids']) && is_array($d['ids']) ? array_map('intval', $d['ids']) : null;
            Db::tx(function () use ($rows, $only, $u, &$done) { foreach ($rows as $r) { if ($only !== null && !in_array($r['id'], $only, true)) continue; if ($r['from'] === $r['to']) continue;
                Db::exec('UPDATE contacts SET lead_status=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$r['to'], $r['id']]); $done++; }
                Audit::log((int)$u['id'], 'contacts.lead_status_converted', 'contact', null, ['changed' => $done]); }); }
        return ['items' => $rows, 'active' => count(array_filter($rows, function ($r) { return $r['to'] === 'active'; })), 'inactive' => count(array_filter($rows, function ($r) { return $r['to'] === 'inactive'; })), 'applied' => $apply, 'changed' => $done]; }
    public static function list(): array {
        $u = Auth::require('contacts.view');
        [$w, $p] = self::scope($u);
        $q = trim((string)($_GET['q'] ?? '')); $type = (string)($_GET['type'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = min(100, max(1, (int)($_GET['perPage'] ?? 25)));
        $where = ['c.deleted_at IS NULL', $w];
        $sc = (string)($_GET['scope'] ?? 'all'); if ($sc === 'mine') { $where[] = 'c.assigned_to=?'; $p[] = (int)$u['id']; } elseif ($sc === 'shared') { $where[] = '(c.assigned_to IS NULL OR c.assigned_to<>?)'; $p[] = (int)$u['id']; }
        if ($q !== '') { $where[] = "(c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ? OR CONCAT(c.first_name,' ',COALESCE(c.last_name,'')) LIKE ?)"; $like = '%' . addcslashes($q, '%_\\') . '%'; array_push($p, $like, $like, $like, $like, $like); }
        if ($type !== '') { Validate::enum(['t' => $type], 't', self::TYPES); $where[] = 'c.contact_type = ?'; $p[] = $type; }
        $ls = (string)($_GET['leadStatus'] ?? ''); if (in_array($ls, self::LEAD, true)) { $where[] = 'c.lead_status = ?'; $p[] = $ls; } // 1.11.17
        $sqlW = implode(' AND ', $where);
        $total = (int)Db::one("SELECT COUNT(*) n FROM contacts c WHERE $sqlW", $p)['n'];
        $rows = Db::all("SELECT c.*, a.full_name assigned_name FROM contacts c LEFT JOIN users a ON a.id=c.assigned_to WHERE $sqlW ORDER BY c.last_name, c.first_name, c.id LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        return ['items' => array_map([self::class, 'out'], $rows), 'total' => $total, 'page' => $page, 'perPage' => $per];
    }
    public static function get(array $pa): array { $u = Auth::require('contacts.view'); return ['contact' => self::out(self::find($u, (int)$pa['id']))]; }
    private static function fields(array $d): array {
        $f = ['first_name' => Validate::str($d, 'firstName', 100, true), 'last_name' => Validate::str($d, 'lastName', 100),
            'email' => Validate::email($d, 'email'), 'phone' => Validate::str($d, 'phone', 40),
            'contact_type' => Validate::enum($d, 'type', self::TYPES, 'client'), 'lead_status' => Validate::enum($d, 'leadStatus', array_merge(self::LEAD, self::LEAD_OLD)),
            'source' => Validate::str($d, 'source', 100), 'birthday' => Validate::date($d, 'birthday'), 'anniversary' => Validate::date($d, 'anniversary'),
            'passport_expiry' => Validate::date($d, 'passportExpiry'), 'notes' => Validate::str($d, 'notes', 5000)];
        if ($f['phone'] !== null && !preg_match('/^[0-9+().\-\s]{5,40}$/', $f['phone'])) throw new HttpError(422, Validate::MSG, ['phone' => 'Use digits, spaces and + ( ) - only']);
        // home address (only when the form sends it, so older screens never blank it)
        if (Db::hasColumn('contacts', 'address_line')) foreach (['addressLine' => ['address_line', 190], 'city' => ['city', 100], 'state' => ['state', 60], 'postalCode' => ['postal_code', 20], 'title' => ['title', 20], 'middleName' => ['middle_name', 100], 'gender' => ['gender', 20]] as $k => [$col, $max]) if (array_key_exists($k, $d)) $f[$col] = Validate::str($d, $k, $max);
        if (array_key_exists('country', $d) && Db::hasColumn('contacts', 'country')) { $cc = strtoupper(trim((string)$d['country'])); $f['country'] = $cc === '' ? null : (preg_match('/^[A-Z]{2}$/', $cc) ? $cc : mb_substr($cc, 0, 2)); }
        return $f;
    }
    private static function assignee(array $u, array $d): ?int {
        if (!array_key_exists('assignedTo', $d) || $d['assignedTo'] === null || $d['assignedTo'] === '') return null;
        $id = (int)$d['assignedTo'];
        if (!Db::one('SELECT id FROM users WHERE id=? AND is_active=1', [$id])) throw new HttpError(422, Validate::MSG, ['assignedTo' => 'Unknown staff member']);
        if ($id !== (int)$u['id'] && !Auth::can('contacts.assign')) throw new HttpError(403, 'Your role cannot assign contacts to other staff');
        return $id;
    }
    public static function create(): array {
        $u = Auth::require('contacts.create'); $d = Http::body(); $f = self::fields($d);
        $assigned = self::assignee($u, $d) ?? (int)$u['id'];
        if ($f['email'] && empty($d['allowDuplicate']) && Db::one('SELECT id FROM contacts WHERE email=? AND deleted_at IS NULL', [$f['email']]))
            throw new HttpError(409, 'A contact with this email already exists', ['email' => 'Duplicate email']);
        /* 1.11.58: a clash with a unique key (a leftover from a removed contact, the same source key…) is a clear 409, never "Request failed (500)";
           the extras after the save (activity, phone index, referral) can't undo the save: each is logged and skipped if it fails */
        try { $id = Db::tx(function () use ($f, $u, $assigned, $d) {
            $cols = array_keys($f);
            $id = Db::insert('INSERT INTO contacts (' . implode(',', $cols) . ', assigned_to, created_by, created_at, updated_at, version) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)', array_merge(array_values($f), [$assigned, (int)$u['id']]));
            if (Db::hasColumn('contacts', 'agency_managed')) Db::exec('UPDATE contacts SET agency_managed=? WHERE id=?', [array_key_exists('agencyManaged', $d) ? (empty($d['agencyManaged']) ? 0 : 1) : TripController::shareDefault(), $id]);
            return $id; }); }
        catch (\PDOException $e) { if ((string)$e->getCode() === '23000') { error_log('[LTI contact.create] ' . $e->getMessage()); throw new HttpError(409, 'This contact could not be saved because it clashes with an existing record (' . (preg_match("/for key '([^']+)'/", $e->getMessage(), $km) ? $km[1] : 'a unique field') . '). Search for the contact first, or change the name or email.'); } throw $e; }
        foreach ([function () use ($u, $id, $f) { Audit::log((int)$u['id'], 'contact.created', 'contact', $id, ['name' => trim($f['first_name'] . ' ' . ($f['last_name'] ?? ''))]); },
                  function () use ($u, $id) { Events::emit('contact.created', 'contact', $id, (int)$u['id'], 'Contact created'); },
                  function () use ($id, $f) { \LTI\Phone::syncContactField($id, $f['phone']); },
                  function () use ($id, $d, $u) { ReferralController::autoSet($id, $d['referredByContactId'] ?? null, $d['referredByUserId'] ?? null, (int)$u['id']); }] as $step)
            try { $step(); } catch (\Throwable $e) { error_log('[LTI contact.create extra] contact ' . $id . ': ' . $e->getMessage()); }
        return ['contact' => self::out(self::find($u, $id))];
    }
    public static function update(array $pa): array {
        $u = Auth::require('contacts.edit'); $cur = self::find($u, (int)$pa['id']); $d = Http::body(); $f = self::fields($d);
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This contact was changed by someone else. Reload and try again.');
        $assigned = array_key_exists('assignedTo', $d) ? self::assignee($u, $d) : ($cur['assigned_to'] === null ? null : (int)$cur['assigned_to']);
        $sets = implode(',', array_map(function ($c) { return "$c=?"; }, array_keys($f)));
        Db::exec("UPDATE contacts SET $sets, assigned_to=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", array_merge(array_values($f), [$assigned, (int)$cur['id']]));
        $changed = array_keys(array_filter($f, function ($v, $k) use ($cur) { return (string)$v !== (string)$cur[$k]; }, ARRAY_FILTER_USE_BOTH));
        if (array_key_exists('agencyManaged', Http::body()) && Db::hasColumn('contacts', 'agency_managed')) Db::exec('UPDATE contacts SET agency_managed=? WHERE id=?', [empty(Http::body()['agencyManaged']) ? 0 : 1, $cur['id']]); Audit::log((int)$u['id'], 'contact.updated', 'contact', $cur['id'], ['fields' => $changed]);
        if (in_array('phone', $changed, true)) \LTI\Phone::syncContactField((int)$cur['id'], $f['phone']);
        if (in_array('email', $changed, true) && filter_var((string)($f['email'] ?? ''), FILTER_VALIDATE_EMAIL)) try { \LTI\AutomationSchedule::refillRecipients((int)$cur['id'], (int)$u['id']); } catch (\Throwable $e) { error_log('[LTI refill] ' . $e->getMessage()); } // 1.11.45
        if ($changed) Events::emit('contact.updated', 'contact', (int)$cur['id'], (int)$u['id'], 'Contact updated: ' . implode(', ', $changed), ['fields' => $changed]);
        return ['contact' => self::out(self::find($u, (int)$cur['id']))];
    }
    public static function delete(array $pa): array {
        $u = Auth::require('contacts.delete'); $cur = self::find($u, (int)$pa['id']);
        Db::exec('UPDATE contacts SET deleted_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$cur['id']]);
        Audit::log((int)$u['id'], 'contact.deleted', 'contact', $cur['id']);
        return ['ok' => true];
    }
    public static function staffOptions(): array { Auth::require('contacts.view'); return ['items' => array_map(function ($r) { return ['id' => (int)$r['id'], 'fullName' => $r['full_name']]; }, Db::all('SELECT id, full_name FROM users WHERE is_active=1 AND role_id <> (SELECT id FROM roles WHERE code=\'traveler\') ORDER BY full_name'))]; }
}
