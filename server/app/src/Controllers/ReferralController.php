<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, Events, Http, HttpError};

/** Referrals: who referred a contact, the reward owed to the referrer (e.g. $200 money back) and whether it was paid. */
final class ReferralController {
    private static function name(array $r): string { return trim($r['first_name'] . ' ' . ($r['last_name'] ?? '')); }
    /** Default reward for a new referral (Agency setting referral_default_reward, else $200). */
    public static function defaultReward(): int { $r = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='referral_default_reward'"); $v = $r && is_numeric($r['v']) ? (float)$r['v'] : 200.0; return (int)round($v * 100); }
    /** Who referred: a client contact or a staff member, with the details needed to thank or pay them. */
    private static function referrer(array $c): ?array {
        if (!empty($c['referred_by_contact_id'])) { $r = Db::one('SELECT * FROM contacts WHERE id=? AND deleted_at IS NULL', [(int)$c['referred_by_contact_id']]); if (!$r) return null;
            $addr = trim(implode(', ', array_filter([$r['address_line'] ?? null, $r['city'] ?? null, trim(($r['state'] ?? '') . ' ' . ($r['postal_code'] ?? '')), $r['country'] ?? null])));
            return ['kind' => 'contact', 'id' => (int)$r['id'], 'name' => self::name($r), 'phone' => $r['phone'] ?? null, 'email' => $r['email'] ?? null, 'address' => $addr ?: null, 'birthday' => $r['birthday'] ?? null, 'leadStatus' => $r['lead_status'] ?? null]; }
        if (!empty($c['referred_by_user_id'])) { $r = Db::one('SELECT id, full_name, email' . (Db::hasColumn('users', 'phone') ? ', phone' : '') . ' FROM users WHERE id=?', [(int)$c['referred_by_user_id']]); if (!$r) return null;
            // a staff member who is also a client contact (same email, or same name): show that contact's phone, address and birthday too
            $k = Db::one('SELECT * FROM contacts WHERE deleted_at IS NULL AND (LOWER(email)=LOWER(?) OR LOWER(TRIM(CONCAT_WS(\' \', first_name, last_name)))=LOWER(TRIM(?))) ORDER BY (LOWER(email)=LOWER(?)) DESC, id LIMIT 1', [(string)$r['email'], (string)$r['full_name'], (string)$r['email']]);
            $addr = $k ? trim(implode(', ', array_filter([$k['address_line'] ?? null, $k['city'] ?? null, trim(($k['state'] ?? '') . ' ' . ($k['postal_code'] ?? '')), $k['country'] ?? null]))) : '';
            return ['kind' => 'staff', 'id' => (int)$r['id'], 'contactId' => $k ? (int)$k['id'] : null, 'name' => $r['full_name'], 'phone' => ($r['phone'] ?? null) ?: ($k['phone'] ?? null), 'email' => $r['email'] ?: ($k['email'] ?? null), 'address' => $addr ?: null, 'birthday' => $k['birthday'] ?? null, 'leadStatus' => $k['lead_status'] ?? null]; }
        return null; }
    /** Sets the referrer of a new or imported contact automatically (when not set yet), with the default reward, pending. */
    public static function autoSet(int $contactId, $byContact, $byUser, int $actor): void {
        $byContact = $byContact ? (int)$byContact : null; $byUser = $byUser ? (int)$byUser : null; if ((!$byContact && !$byUser) || $byContact === $contactId) return;
        $c = Db::one('SELECT * FROM contacts WHERE id=?', [$contactId]); if (!$c || !empty($c['referred_by_contact_id']) || !empty($c['referred_by_user_id'])) return;
        if ($byContact && !Db::one('SELECT id FROM contacts WHERE id=? AND deleted_at IS NULL', [$byContact])) return;
        if ($byUser && (!Db::hasColumn('contacts', 'referred_by_user_id') || !Db::one('SELECT id FROM users WHERE id=?', [$byUser]))) return;
        if ($byContact) Db::exec("UPDATE contacts SET referred_by_contact_id=?, referral_reward_cents=COALESCE(referral_reward_cents, ?), referral_status=COALESCE(referral_status, 'pending') WHERE id=?", [$byContact, self::defaultReward(), $contactId]);
        else Db::exec("UPDATE contacts SET referred_by_user_id=?, referral_status=COALESCE(referral_status, 'pending') WHERE id=?", [$byUser, $contactId]);
        $c2 = Db::one('SELECT * FROM contacts WHERE id=?', [$contactId]); $who = self::referrer($c2);
        Events::activity('contact', $contactId, 'contact.updated', $actor, 'Referred by ' . ($who['name'] ?? '')); if ($byContact) Events::activity('contact', $byContact, 'contact.updated', $actor, 'Referred ' . self::name($c2)); }
    public static function get(array $pa): array { $u = Auth::require('contacts.view'); $c = ContactController::find($u, (int)$pa['id']);
        $by = self::referrer($c);
        $list = Db::all('SELECT id, first_name, last_name, referral_reward_cents, referral_status, referral_paid_at, created_at FROM contacts WHERE referred_by_contact_id=? AND deleted_at IS NULL ORDER BY created_at DESC', [(int)$c['id']]);
        $owed = 0; $paid = 0; foreach ($list as $x) { $amt = (int)($x['referral_reward_cents'] ?? 0); if (($x['referral_status'] ?? 'pending') === 'paid') $paid += $amt; elseif (($x['referral_status'] ?? '') !== 'void') $owed += $amt; }
        return ['referredBy' => $by, 'defaultReward' => round(self::defaultReward() / 100, 2),
            'reward' => $c['referral_reward_cents'] !== null ? round(((int)$c['referral_reward_cents']) / 100, 2) : null, 'status' => $c['referral_status'] ?? null, 'paidAt' => $c['referral_paid_at'] ?? null,
            'referrals' => array_map(function ($x) { return ['id' => (int)$x['id'], 'name' => self::name($x), 'reward' => $x['referral_reward_cents'] !== null ? round(((int)$x['referral_reward_cents']) / 100, 2) : null, 'status' => $x['referral_status'] ?? 'pending', 'paidAt' => $x['referral_paid_at'], 'since' => substr((string)$x['created_at'], 0, 10)]; }, $list),
            'totals' => ['count' => count($list), 'owed' => round($owed / 100, 2), 'paid' => round($paid / 100, 2)]];
    }
    /** Set or clear who referred this contact, the reward and its status (pending / paid / void). */
    public static function update(array $pa): array { $u = Auth::require('contacts.edit'); $c = ContactController::find($u, (int)$pa['id']); $d = Http::body(); $err = []; $set = []; $args = [];
        if (array_key_exists('referredByContactId', $d)) { $rid = $d['referredByContactId'] === null || $d['referredByContactId'] === '' ? null : (int)$d['referredByContactId'];
            if ($rid !== null) { if ($rid === (int)$c['id']) $err['referredByContactId'] = 'A contact cannot refer themselves';
                else { try { ContactController::find($u, $rid); } catch (HttpError $e) { $err['referredByContactId'] = 'Choose an existing contact'; } } }
            $set[] = 'referred_by_contact_id=?'; $args[] = $rid; }
        if (array_key_exists('referredByUserId', $d) && Db::hasColumn('contacts', 'referred_by_user_id')) { $sid = $d['referredByUserId'] ? (int)$d['referredByUserId'] : null;
            if ($sid !== null && !Db::one('SELECT id FROM users WHERE id=?', [$sid])) $err['referredByUserId'] = 'Choose a staff member'; $set[] = 'referred_by_user_id=?'; $args[] = $sid;
            if ($sid !== null && !array_key_exists('referredByContactId', $d)) { $set[] = 'referred_by_contact_id=NULL'; } }
        if (array_key_exists('referredByContactId', $d) && !empty($d['referredByContactId']) && Db::hasColumn('contacts', 'referred_by_user_id') && !array_key_exists('referredByUserId', $d)) $set[] = 'referred_by_user_id=NULL';
        if (array_key_exists('referredByContactId', $d) && !empty($d['referredByContactId']) && $c['referral_reward_cents'] === null && !array_key_exists('reward', $d)) { $set[] = 'referral_reward_cents=?'; $args[] = self::defaultReward(); }
        if (array_key_exists('reward', $d)) { $v = $d['reward']; if ($v === null || $v === '') { $set[] = 'referral_reward_cents=NULL'; } elseif (!is_numeric($v) || (float)$v < 0 || (float)$v > 100000) $err['reward'] = 'Enter an amount between 0 and 100,000'; else { $set[] = 'referral_reward_cents=?'; $args[] = (int)round(((float)$v) * 100); } }
        if (array_key_exists('status', $d)) { $st = (string)$d['status']; if (!in_array($st, ['pending', 'paid', 'void'], true)) $err['status'] = 'Choose pending, paid or void';
            else { $set[] = 'referral_status=?'; $args[] = $st; $set[] = $st === 'paid' ? 'referral_paid_at=COALESCE(referral_paid_at, UTC_TIMESTAMP())' : 'referral_paid_at=NULL'; } }
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        if ($set) { if ((!empty($d['referredByContactId']) || !empty($d['referredByUserId'])) && empty($c['referral_status']) && !array_key_exists('status', $d)) $set[] = "referral_status='pending'";
            $args[] = (int)$c['id']; Db::exec('UPDATE contacts SET ' . implode(',', $set) . ', updated_at=UTC_TIMESTAMP() WHERE id=?', $args);
            $by = !empty($d['referredByContactId']) ? Db::one('SELECT first_name, last_name FROM contacts WHERE id=?', [(int)$d['referredByContactId']]) : null;
            Events::activity('contact', (int)$c['id'], 'contact.updated', (int)$u['id'], $by ? 'Referred by ' . self::name($by) : 'Referral details updated');
            if ($by) Events::activity('contact', (int)$d['referredByContactId'], 'contact.updated', (int)$u['id'], 'Referred ' . self::name($c)); }
        return self::get($pa);
    }
    /** All referrals in the agency, newest first (for the Contacts › Referrals list). */
    public static function list(): array { Auth::require('contacts.view'); $staff = Db::hasColumn('contacts', 'referred_by_user_id');
        $rows = Db::all("SELECT k.* FROM contacts k WHERE k.deleted_at IS NULL AND (k.referred_by_contact_id IS NOT NULL" . ($staff ? ' OR k.referred_by_user_id IS NOT NULL' : '') . ") ORDER BY k.created_at DESC LIMIT 500");
        return ['items' => array_map(function ($x) { return ['id' => (int)$x['id'], 'name' => trim($x['first_name'] . ' ' . $x['last_name']), 'referredBy' => self::referrer($x), 'reward' => $x['referral_reward_cents'] !== null ? round(((int)$x['referral_reward_cents']) / 100, 2) : null, 'status' => $x['referral_status'] ?? 'pending', 'paidAt' => $x['referral_paid_at'], 'since' => substr((string)$x['created_at'], 0, 10)]; }, $rows)];
    }
}
